<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\Notification;
use App\Models\PersonalRecord;
use App\Models\PersonalRecordRead;
use App\Models\PRComment;
use App\Models\PRHighFive;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #116: a one-time command folds each group of live PR rows sharing a natural key into one row. The kept
 * row is the one with the most activity, then the lowest id; the others' high-fives, comments, read marks
 * and notifications move onto it, `previous_pr_id` pointing at them is repointed, and they are
 * soft-deleted. `--dry-run` lists every group and writes nothing. Since #120 a speed group is folded like any
 * other: the key holds the slot, so rows at one load over several distances are no group.
 */
class FoldDuplicatePrsTest extends TestCase
{
    use RefreshDatabase;
    use WithoutPrNaturalKeyIndex;

    private const COMMAND = 'prs:fold-duplicate-prs';

    private User $athlete;

    private User $friend;

    private User $coach;

    private Exercise $exercise;

    private LiftLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropPrNaturalKeyIndex();

        $this->athlete = User::factory()->create();
        $this->friend = User::factory()->create();
        $this->coach = User::factory()->create();
        $this->exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $this->log = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pr(array $overrides = []): PersonalRecord
    {
        return PersonalRecord::factory()->create(array_merge([
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->exercise->id,
            'lift_log_id' => $this->log->id,
            'pr_type' => 'one_rm',
            'rep_count' => null,
            'weight' => null,
            'pr_slot' => '',
            'value' => 120,
        ], $overrides));
    }

    private function highFive(User $user, PersonalRecord $pr): PRHighFive
    {
        return PRHighFive::create(['user_id' => $user->id, 'personal_record_id' => $pr->id]);
    }

    private function comment(User $user, PersonalRecord $pr): PRComment
    {
        return PRComment::create(['user_id' => $user->id, 'personal_record_id' => $pr->id, 'comment' => 'Strong!']);
    }

    private function read(User $user, PersonalRecord $pr): PersonalRecordRead
    {
        return PersonalRecordRead::create(['user_id' => $user->id, 'personal_record_id' => $pr->id, 'read_at' => now()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'prs' => PersonalRecord::withTrashed()->orderBy('id')->get(['id', 'previous_pr_id', 'deleted_at', 'updated_at'])->toArray(),
            'high_fives' => PRHighFive::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'comments' => PRComment::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'reads' => PersonalRecordRead::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'notifications' => Notification::query()->orderBy('id')->get(['id', 'data', 'updated_at'])->toArray(),
        ];
    }

    private function livePrsOnTheLog(): array
    {
        return PersonalRecord::query()->where('lift_log_id', $this->log->id)->orderBy('id')->pluck('id')->all();
    }

    #[Test]
    public function groups_of_two_and_three_copies_fold_into_one_row_with_all_their_activity(): void
    {
        $oneRm = [$this->pr(), $this->pr(), $this->pr()];
        $volume = [$this->pr(['pr_type' => 'volume', 'value' => 600]), $this->pr(['pr_type' => 'volume', 'value' => 600])];

        $highFiveOnSecond = $this->highFive($this->friend, $oneRm[1]);
        $commentOnThird = $this->comment($this->coach, $oneRm[2]);
        $readOnThird = $this->read($this->athlete, $oneRm[2]);
        $commentOnFirst = $this->comment($this->friend, $oneRm[0]);
        $highFiveOnSecondVolume = $this->highFive($this->coach, $volume[1]);
        $readOnSecondVolume = $this->read($this->friend, $volume[1]);
        $readOnFoldedVolume = $this->read($this->athlete, $volume[0]);

        $exitCode = Artisan::call(self::COMMAND);
        $output = Artisan::output();
        $this->assertSame(0, $exitCode, $output);

        $keptOneRm = $oneRm[2]->id;
        $keptVolume = $volume[1]->id;
        $this->assertSame([$keptOneRm, $keptVolume], $this->livePrsOnTheLog());
        $this->assertNotNull($oneRm[0]->fresh()->deleted_at);
        $this->assertNotNull($oneRm[1]->fresh()->deleted_at);
        $this->assertNotNull($volume[0]->fresh()->deleted_at);

        $this->assertSame($keptOneRm, $highFiveOnSecond->fresh()->personal_record_id);
        $this->assertSame($keptOneRm, $commentOnThird->fresh()->personal_record_id);
        $this->assertSame($keptOneRm, $readOnThird->fresh()->personal_record_id);
        $this->assertSame($keptOneRm, $commentOnFirst->fresh()->personal_record_id);
        $this->assertSame($keptVolume, $highFiveOnSecondVolume->fresh()->personal_record_id);
        $this->assertSame($keptVolume, $readOnSecondVolume->fresh()->personal_record_id);
        $this->assertSame($keptVolume, $readOnFoldedVolume->fresh()->personal_record_id);

        $notificationPrIds = Notification::query()->orderBy('id')->get()
            ->map(fn (Notification $notification): int => (int) $notification->data['personal_record_id'])
            ->all();
        $this->assertCount(4, $notificationPrIds);
        $this->assertEqualsCanonicalizing([$keptOneRm, $keptOneRm, $keptOneRm, $keptVolume], $notificationPrIds);

        $this->assertStringContainsString('Folded 2 group(s): 3 row(s) soft-deleted.', $output);
        $this->assertStringContainsString('Moved: 1 high-five(s), 1 comment(s), 1 read mark(s), 2 notification(s), 0 previous_pr_id', $output);
    }

    #[Test]
    public function the_row_with_activity_stays_even_when_it_is_not_the_lowest_id(): void
    {
        $first = $this->pr();
        $second = $this->pr();
        $this->comment($this->friend, $second);

        Artisan::call(self::COMMAND);

        $this->assertSame([$second->id], $this->livePrsOnTheLog());
        $this->assertNotNull($first->fresh()->deleted_at);
    }

    #[Test]
    public function without_activity_the_lowest_id_stays(): void
    {
        $first = $this->pr();
        $this->pr();

        Artisan::call(self::COMMAND);

        $this->assertSame([$first->id], $this->livePrsOnTheLog());
    }

    #[Test]
    public function a_same_user_high_five_or_read_on_two_copies_leaves_one_on_the_kept_row(): void
    {
        $first = $this->pr();
        $second = $this->pr();
        $this->highFive($this->friend, $first);
        $this->highFive($this->coach, $first);
        $this->read($this->coach, $first);
        $duplicateHighFive = $this->highFive($this->friend, $second);
        $duplicateRead = $this->read($this->coach, $second);

        $exitCode = Artisan::call(self::COMMAND);
        $this->assertSame(0, $exitCode, Artisan::output());

        $kept = $first->fresh();
        $this->assertNull($kept->deleted_at);
        $this->assertSame(1, $kept->highFives()->where('user_id', $this->friend->id)->count());
        $this->assertSame(2, $kept->highFives()->count());
        $this->assertSame(1, $kept->reads()->where('user_id', $this->coach->id)->count());
        $this->assertNotSame($kept->id, $duplicateHighFive->fresh()?->personal_record_id);
        $this->assertNotSame($kept->id, $duplicateRead->fresh()?->personal_record_id);
    }

    #[Test]
    public function previous_pr_id_pointing_at_a_folded_row_is_repointed_to_the_kept_row(): void
    {
        $first = $this->pr();
        $second = $this->pr();
        $this->comment($this->friend, $first);
        $laterLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
        $later = $this->pr(['lift_log_id' => $laterLog->id, 'value' => 130, 'previous_pr_id' => $second->id]);

        Artisan::call(self::COMMAND);

        $this->assertNotNull($second->fresh()->deleted_at);
        $this->assertSame($first->id, $later->fresh()->previous_pr_id);
    }

    #[Test]
    public function a_kept_row_chained_through_folded_copies_takes_over_their_earlier_link(): void
    {
        $earlierLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
        $earlier = $this->pr(['lift_log_id' => $earlierLog->id, 'value' => 110]);
        $first = $this->pr(['previous_pr_id' => $earlier->id]);
        $second = $this->pr(['previous_pr_id' => $first->id]);
        $third = $this->pr(['previous_pr_id' => $second->id]);
        $this->highFive($this->friend, $third);

        Artisan::call(self::COMMAND);
        $output = Artisan::output();

        $this->assertSame($earlier->id, $third->fresh()->previous_pr_id);
        $this->assertSame([$third->id], PersonalRecord::current()->pluck('id')->all(), 'A beaten PR became current again.');
        $this->assertStringContainsString('1 previous_pr_id repointed.', $output);
    }

    #[Test]
    public function a_taken_over_link_into_another_folded_group_lands_on_that_groups_kept_row(): void
    {
        $earlierLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
        $earlierKept = $this->pr(['lift_log_id' => $earlierLog->id, 'value' => 110]);
        $earlierFolded = $this->pr(['lift_log_id' => $earlierLog->id, 'value' => 110, 'previous_pr_id' => $earlierKept->id]);
        $this->comment($this->coach, $earlierKept);
        $first = $this->pr(['previous_pr_id' => $earlierFolded->id]);
        $second = $this->pr(['previous_pr_id' => $first->id]);
        $this->comment($this->friend, $second);

        Artisan::call(self::COMMAND);

        $this->assertSame($earlierKept->id, $second->fresh()->previous_pr_id);
        $this->assertNull($earlierKept->fresh()->previous_pr_id);
        $this->assertSame([$second->id], PersonalRecord::current()->pluck('id')->all());
    }

    #[Test]
    public function the_dry_run_lists_each_group_and_writes_nothing(): void
    {
        $first = $this->pr();
        $second = $this->pr();
        $third = $this->pr();
        $this->highFive($this->friend, $second);
        $this->comment($this->coach, $third);
        $this->read($this->athlete, $third);
        $laterLog = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $this->exercise->id]);
        $this->pr(['lift_log_id' => $laterLog->id, 'value' => 130, 'previous_pr_id' => $second->id]);
        $before = $this->snapshot();

        $exitCode = Artisan::call(self::COMMAND, ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertEquals($before, $this->snapshot(), 'The dry run wrote something.');
        $key = "{$this->athlete->id}|{$this->exercise->id}|{$this->log->id}|one_rm|";
        $this->assertStringContainsString("{$key}: keep PR {$third->id}, fold PR {$first->id}, {$second->id}", $output);
        $this->assertStringContainsString('1 high-five(s), 0 comment(s), 0 read mark(s), 1 notification(s), 1 previous_pr_id', $output);
        $this->assertStringContainsString('Would fold 1 group(s): 2 row(s) soft-deleted.', $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
    }

    #[Test]
    public function a_speed_group_is_folded_like_any_other_and_other_distances_are_left_alone(): void
    {
        $speed = ['pr_type' => 'speed', 'weight' => 220];
        $at40 = $this->pr($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 18]);
        $at40Copy = $this->pr($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 18]);
        $at80 = $this->pr($speed + ['pr_slot' => 'load=220;distance=80', 'value' => 45]);
        $this->highFive($this->friend, $at40Copy);

        Artisan::call(self::COMMAND);
        $output = Artisan::output();

        $key = "{$this->athlete->id}|{$this->exercise->id}|{$this->log->id}|speed|load=220;distance=40";
        $this->assertStringContainsString("{$key}: keep PR {$at40Copy->id}, fold PR {$at40->id}", $output);
        $this->assertStringNotContainsString('Skipped', $output);
        $this->assertStringNotContainsString('distance=80', $output);
        $this->assertSame([$at40Copy->id, $at80->id], $this->livePrsOnTheLog());
    }

    #[Test]
    public function the_check_command_finds_no_duplicates_afterwards(): void
    {
        $this->pr();
        $this->pr();
        $this->pr(['pr_type' => 'rep_specific', 'rep_count' => 5, 'weight' => 100]);
        $this->pr(['pr_type' => 'rep_specific', 'rep_count' => 5, 'weight' => 100]);
        $this->assertSame(1, Artisan::call('prs:check-natural-key-duplicates'));

        Artisan::call(self::COMMAND);

        $this->assertSame(0, Artisan::call('prs:check-natural-key-duplicates'), Artisan::output());
    }

    #[Test]
    public function a_second_run_folds_nothing(): void
    {
        $this->pr();
        $this->pr();
        Artisan::call(self::COMMAND);
        $after = $this->snapshot();

        Artisan::call(self::COMMAND);

        $this->assertStringContainsString('Folded 0 group(s): 0 row(s) soft-deleted.', Artisan::output());
        $this->assertEquals($after, $this->snapshot());
    }
}
