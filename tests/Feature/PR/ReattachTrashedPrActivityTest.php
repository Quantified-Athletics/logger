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
 * #111 S4: a one-time command moves high-fives, comments, read marks and notifications from trashed PR
 * rows to the live row with the same natural key. `--dry-run` lists what it would move and moves nothing.
 * Trashed PRs without a live twin keep their activity, and so does a high-five or read mark whose user
 * already has one on the live twin.
 */
class ReattachTrashedPrActivityTest extends TestCase
{
    use RefreshDatabase;
    use WithoutPrNaturalKeyIndex;

    private const COMMAND = 'prs:reattach-trashed-pr-activity';

    private User $athlete;

    private User $friend;

    private User $coach;

    private PersonalRecord $trashedTwin;

    private PersonalRecord $live;

    private PersonalRecord $orphan;

    private PRHighFive $movableHighFive;

    private PRHighFive $conflictingHighFive;

    private PRHighFive $orphanHighFive;

    private PRComment $comment;

    private PersonalRecordRead $movableRead;

    private PersonalRecordRead $conflictingRead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->athlete = User::factory()->create();
        $this->friend = User::factory()->create();
        $this->coach = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null, 'log_type' => 'barbell']);
        $log = LiftLog::factory()->create(['user_id' => $this->athlete->id, 'exercise_id' => $exercise->id]);

        $key = [
            'user_id' => $this->athlete->id,
            'exercise_id' => $exercise->id,
            'lift_log_id' => $log->id,
            'pr_type' => 'rep_specific',
            'rep_count' => 5,
        ];

        $this->trashedTwin = PersonalRecord::factory()->create($key + ['weight' => 100, 'value' => 100]);
        $this->movableHighFive = PRHighFive::create(['user_id' => $this->friend->id, 'personal_record_id' => $this->trashedTwin->id]);
        $this->conflictingHighFive = PRHighFive::create(['user_id' => $this->coach->id, 'personal_record_id' => $this->trashedTwin->id]);
        $this->comment = PRComment::create(['user_id' => $this->coach->id, 'personal_record_id' => $this->trashedTwin->id, 'comment' => 'Strong!']);
        $this->movableRead = PersonalRecordRead::create(['user_id' => $this->athlete->id, 'personal_record_id' => $this->trashedTwin->id, 'read_at' => now()]);
        $this->conflictingRead = PersonalRecordRead::create(['user_id' => $this->coach->id, 'personal_record_id' => $this->trashedTwin->id, 'read_at' => now()]);
        $this->trashedTwin->delete();

        $this->live = PersonalRecord::factory()->create($key + ['weight' => 105, 'value' => 105]);
        PRHighFive::create(['user_id' => $this->coach->id, 'personal_record_id' => $this->live->id]);
        PersonalRecordRead::create(['user_id' => $this->coach->id, 'personal_record_id' => $this->live->id, 'read_at' => now()]);

        $this->orphan = PersonalRecord::factory()->create([
            'user_id' => $this->athlete->id,
            'exercise_id' => $exercise->id,
            'lift_log_id' => $log->id,
            'pr_type' => 'one_rm',
            'rep_count' => null,
            'weight' => null,
        ]);
        $this->orphanHighFive = PRHighFive::create(['user_id' => $this->friend->id, 'personal_record_id' => $this->orphan->id]);
        $this->orphan->delete();
    }

    /**
     * @return array<int, int>
     */
    private function notificationPrIds(): array
    {
        return Notification::query()->orderBy('id')->get()
            ->map(fn (Notification $notification): int => (int) $notification->data['personal_record_id'])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(): array
    {
        return [
            'high_fives' => PRHighFive::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'comments' => PRComment::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'reads' => PersonalRecordRead::query()->orderBy('id')->pluck('personal_record_id', 'id')->all(),
            'notifications' => Notification::query()->orderBy('id')->get(['id', 'data', 'updated_at'])->toArray(),
        ];
    }

    #[Test]
    public function the_dry_run_lists_what_it_would_move_and_moves_nothing(): void
    {
        $before = $this->snapshot();

        $exitCode = Artisan::call(self::COMMAND, ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertEquals($before, $this->snapshot(), 'The dry run wrote something.');

        $from = $this->trashedTwin->id;
        $to = $this->live->id;
        $this->assertStringContainsString("high-five {$this->movableHighFive->id}: PR {$from} -> PR {$to}", $output);
        $this->assertStringContainsString("comment {$this->comment->id}: PR {$from} -> PR {$to}", $output);
        $this->assertStringContainsString("read mark {$this->movableRead->id}: PR {$from} -> PR {$to}", $output);
        $this->assertStringNotContainsString("high-five {$this->conflictingHighFive->id}:", $output);
        $this->assertStringNotContainsString("read mark {$this->conflictingRead->id}:", $output);
        $this->assertStringNotContainsString("high-five {$this->orphanHighFive->id}:", $output);
        $this->assertStringContainsString('Would move: 1 high-five(s), 1 comment(s), 1 read mark(s), 2 notification(s).', $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
    }

    #[Test]
    public function the_real_run_moves_activity_to_the_live_twin_and_reports_counts(): void
    {
        $exitCode = Artisan::call(self::COMMAND);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode, $output);
        $this->assertStringContainsString('Moved: 1 high-five(s), 1 comment(s), 1 read mark(s), 2 notification(s).', $output);

        $this->assertSame($this->live->id, $this->movableHighFive->fresh()->personal_record_id);
        $this->assertSame($this->live->id, $this->comment->fresh()->personal_record_id);
        $this->assertSame($this->live->id, $this->movableRead->fresh()->personal_record_id);

        $this->assertSame($this->trashedTwin->id, $this->conflictingHighFive->fresh()->personal_record_id, 'A high-five whose user already high-fived the live twin moves nowhere.');
        $this->assertSame($this->trashedTwin->id, $this->conflictingRead->fresh()->personal_record_id, 'A read mark whose user already read the live twin moves nowhere.');

        $movedNotifications = Notification::query()
            ->whereIn('notifiable_id', [$this->movableHighFive->id, $this->comment->id])
            ->get();
        $this->assertCount(2, $movedNotifications);
        foreach ($movedNotifications as $notification) {
            $this->assertSame($this->live->id, (int) $notification->data['personal_record_id']);
        }

        $leftBehind = Notification::query()
            ->where('notifiable_type', PRHighFive::class)
            ->where('notifiable_id', $this->conflictingHighFive->id)
            ->sole();
        $this->assertSame($this->trashedTwin->id, (int) $leftBehind->data['personal_record_id'], "A notification stays with its high-five when that high-five stays.");

        $this->assertTrue($this->live->fresh()->highFives()->where('user_id', $this->friend->id)->exists());
        $this->assertSame(1, $this->live->fresh()->comments()->count());
    }

    #[Test]
    public function a_trashed_pr_without_a_live_twin_keeps_its_activity(): void
    {
        Artisan::call(self::COMMAND);

        $this->assertSame($this->orphan->id, $this->orphanHighFive->fresh()->personal_record_id);
        $orphanNotification = Notification::query()
            ->where('notifiable_type', PRHighFive::class)
            ->where('notifiable_id', $this->orphanHighFive->id)
            ->sole();
        $this->assertSame($this->orphan->id, (int) $orphanNotification->data['personal_record_id']);
        $this->assertNotNull(PersonalRecord::withTrashed()->find($this->orphan->id)->deleted_at, 'The orphan PR stays trashed.');
    }

    #[Test]
    public function a_trashed_pr_with_several_live_twins_is_skipped_and_the_dry_run_lists_it(): void
    {
        $this->dropPrNaturalKeyIndex();
        $speed = [
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->live->exercise_id,
            'lift_log_id' => $this->live->lift_log_id,
            'pr_type' => 'speed',
            'rep_count' => null,
            'weight' => 220,
        ];
        $trashedSpeed = PersonalRecord::factory()->create($speed + ['value' => 20]);
        $speedHighFive = PRHighFive::create(['user_id' => $this->friend->id, 'personal_record_id' => $trashedSpeed->id]);
        $trashedSpeed->delete();
        $live40 = PersonalRecord::factory()->create($speed + ['value' => 18]);
        $live80 = PersonalRecord::factory()->create($speed + ['value' => 45]);

        Artisan::call(self::COMMAND, ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertStringNotContainsString("high-five {$speedHighFive->id}:", $output);
        $this->assertStringContainsString("Skipped PR {$trashedSpeed->id}: 2 live PRs share its key ({$live40->id}, {$live80->id})", $output);
        $this->assertStringContainsString('Skipped: 1 trashed PR(s) with more than one live twin.', $output);

        Artisan::call(self::COMMAND);

        $this->assertSame($trashedSpeed->id, $speedHighFive->fresh()->personal_record_id);
        $this->assertStringContainsString("Skipped PR {$trashedSpeed->id}:", Artisan::output());
    }

    #[Test]
    public function a_trashed_speed_pr_moves_to_the_live_row_at_its_own_distance(): void
    {
        $speed = [
            'user_id' => $this->athlete->id,
            'exercise_id' => $this->live->exercise_id,
            'lift_log_id' => $this->live->lift_log_id,
            'pr_type' => 'speed',
            'rep_count' => null,
            'weight' => 220,
        ];
        $trashed40 = PersonalRecord::factory()->create($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 20]);
        $highFive = PRHighFive::create(['user_id' => $this->friend->id, 'personal_record_id' => $trashed40->id]);
        $trashed40->delete();
        $live40 = PersonalRecord::factory()->create($speed + ['pr_slot' => 'load=220;distance=40', 'value' => 18]);
        PersonalRecord::factory()->create($speed + ['pr_slot' => 'load=220;distance=80', 'value' => 45]);

        Artisan::call(self::COMMAND);

        $this->assertSame($live40->id, $highFive->fresh()->personal_record_id);
        $this->assertStringNotContainsString("Skipped PR {$trashed40->id}:", Artisan::output());
    }

    #[Test]
    public function a_second_run_moves_nothing_more(): void
    {
        Artisan::call(self::COMMAND);
        $after = $this->snapshot();

        Artisan::call(self::COMMAND);
        $output = Artisan::output();

        $this->assertStringContainsString('Moved: 0 high-five(s), 0 comment(s), 0 read mark(s), 0 notification(s).', $output);
        $this->assertEquals($after, $this->snapshot());
        $this->assertCount(5, $this->notificationPrIds());
    }
}
