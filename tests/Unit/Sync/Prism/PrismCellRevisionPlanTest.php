<?php

namespace Tests\Unit\Sync\Prism;

use App\Sync\PrismCellFingerprint;
use App\Sync\PrismCellRevisionPlan;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #174 S3: what a pushed day records, decided without a database from the stored row, whether the day has a
 * revision yet, and the pushed entry. A baseline of the stored text comes first when the day has no revision
 * and its text is non-empty; a push with the same fingerprint that doesn't change whether the day is removed
 * records nothing.
 */
class PrismCellRevisionPlanTest extends TestCase
{
    private const STORED_UUID = '11111111-2222-4333-8444-555555555555';

    private const PUSHED_UUID = '0b6a7c2e-1f3d-4e5a-9b8c-7d6e5f4a3b2c';

    /**
     * @return array{text: string, workout_uuid: string|null, removed: bool}
     */
    private static function stored(string $text = '10 Back Squat', ?string $workoutUuid = self::STORED_UUID, bool $removed = false): array
    {
        return ['text' => $text, 'workout_uuid' => $workoutUuid, 'removed' => $removed];
    }

    /**
     * @return array{kind: string, text: string, workout_uuid: string|null, commit: array<string, string|null>|null}
     */
    private static function upsert(string $text, ?string $workoutUuid = null, ?array $commit = null): array
    {
        return ['kind' => 'upsert', 'text' => $text, 'workout_uuid' => $workoutUuid, 'commit' => $commit];
    }

    /**
     * @return array{kind: string, text: string, workout_uuid: null, commit: array<string, string|null>|null}
     */
    private static function removal(?array $commit = null): array
    {
        return ['kind' => 'removal', 'text' => '', 'workout_uuid' => null, 'commit' => $commit];
    }

    /**
     * @return array{id: string, at: string, source: string, base: string, expected: string|null}
     */
    private static function commit(?string $expected = null): array
    {
        return [
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'at' => '2026-12-12T18:04:11.532Z',
            'source' => 'editor',
            'base' => '42e9ddb9d4d19fa1',
            'expected' => $expected,
        ];
    }

    #[Test]
    public function the_first_change_of_an_existing_day_records_a_baseline_then_the_upsert(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), false, self::upsert('8 Back Squat', self::PUSHED_UUID, self::commit()));

        $this->assertCount(2, $revisions);
        [$baseline, $upsert] = $revisions;

        $this->assertSame('baseline', $baseline['kind']);
        $this->assertSame('10 Back Squat', $baseline['text']);
        $this->assertSame('42e9ddb9d4d19fa1', $baseline['fingerprint']);
        $this->assertNull($baseline['prior_fingerprint']);
        $this->assertSame(self::STORED_UUID, $baseline['workout_uuid']);
        foreach (['commit_id', 'committed_at', 'source', 'base', 'expected'] as $field) {
            $this->assertNull($baseline[$field], $field);
        }

        $this->assertSame('upsert', $upsert['kind']);
        $this->assertSame('8 Back Squat', $upsert['text']);
        $this->assertSame(PrismCellFingerprint::of('8 Back Squat'), $upsert['fingerprint']);
        $this->assertSame('42e9ddb9d4d19fa1', $upsert['prior_fingerprint']);
        $this->assertSame(self::PUSHED_UUID, $upsert['workout_uuid']);
        $this->assertSame('6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', $upsert['commit_id']);
        $this->assertSame('2026-12-12 18:04:11.532000', $upsert['committed_at']->format('Y-m-d H:i:s.u'));
        $this->assertSame('UTC', $upsert['committed_at']->getTimezone()->getName());
        $this->assertSame('editor', $upsert['source']);
        $this->assertSame('42e9ddb9d4d19fa1', $upsert['base']);
        $this->assertNull($upsert['expected']);
    }

    #[Test]
    public function a_day_that_already_has_a_revision_gets_no_second_baseline(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), true, self::upsert('8 Back Squat'));

        $this->assertSame(['upsert'], array_column($revisions, 'kind'));
    }

    #[Test]
    public function an_undo_or_redo_keeps_its_expected(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), true, self::upsert('8 Back Squat', null, self::commit('cbf29ce484222325')));

        $this->assertSame('cbf29ce484222325', $revisions[0]['expected']);
    }

    #[Test]
    public function an_unchanged_push_records_nothing_even_without_a_baseline(): void
    {
        $this->assertSame([], PrismCellRevisionPlan::revisionsFor(self::stored(), false, self::upsert('10 Back Squat')));
        $this->assertSame([], PrismCellRevisionPlan::revisionsFor(self::stored(), false, self::upsert("10 Back Squat\n \n", self::PUSHED_UUID, self::commit())));
    }

    #[Test]
    public function a_push_without_a_workout_uuid_records_the_stored_one(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), true, self::upsert('8 Back Squat'));

        $this->assertSame(self::STORED_UUID, $revisions[0]['workout_uuid']);
    }

    #[Test]
    public function a_day_that_never_existed_gets_no_baseline(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(null, false, self::upsert('8 Back Squat', self::PUSHED_UUID));

        $this->assertCount(1, $revisions);
        $this->assertSame('upsert', $revisions[0]['kind']);
        $this->assertNull($revisions[0]['prior_fingerprint']);
        $this->assertSame(self::PUSHED_UUID, $revisions[0]['workout_uuid']);
    }

    #[Test]
    public function an_empty_push_to_a_day_that_never_existed_records_nothing(): void
    {
        $this->assertSame([], PrismCellRevisionPlan::revisionsFor(null, false, self::upsert('')));
    }

    #[Test]
    public function a_removal_records_empty_text_with_the_prior_fingerprint(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), true, self::removal(self::commit()));

        $this->assertCount(1, $revisions);
        $removal = $revisions[0];
        $this->assertSame('removal', $removal['kind']);
        $this->assertSame('', $removal['text']);
        $this->assertSame('cbf29ce484222325', $removal['fingerprint']);
        $this->assertSame('42e9ddb9d4d19fa1', $removal['prior_fingerprint']);
        $this->assertSame(self::STORED_UUID, $removal['workout_uuid']);
        $this->assertSame('6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', $removal['commit_id']);
    }

    #[Test]
    public function the_first_removal_of_an_existing_day_keeps_its_text_as_a_baseline(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(), false, self::removal());

        $this->assertSame(['baseline', 'removal'], array_column($revisions, 'kind'));
        $this->assertSame('10 Back Squat', $revisions[0]['text']);
    }

    #[Test]
    public function removing_a_removed_day_records_nothing(): void
    {
        $this->assertSame([], PrismCellRevisionPlan::revisionsFor(self::stored('', null, true), false, self::removal()));
    }

    #[Test]
    public function removing_a_day_that_never_existed_records_the_removal(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(null, false, self::removal());

        $this->assertSame(['removal'], array_column($revisions, 'kind'));
        $this->assertNull($revisions[0]['prior_fingerprint']);
        $this->assertNull($revisions[0]['workout_uuid']);
    }

    #[Test]
    public function an_empty_push_to_a_removed_day_records_the_upsert_because_it_restores_the_day(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored('', null, true), false, self::upsert(''));

        $this->assertSame(['upsert'], array_column($revisions, 'kind'));
        $this->assertSame('cbf29ce484222325', $revisions[0]['prior_fingerprint']);
    }

    #[Test]
    public function an_existing_empty_day_gets_no_baseline(): void
    {
        $revisions = PrismCellRevisionPlan::revisionsFor(self::stored(''), false, self::upsert('8 Back Squat'));

        $this->assertSame(['upsert'], array_column($revisions, 'kind'));
    }

    #[Test]
    public function the_stored_day_after_an_upsert_keeps_the_stored_uuid_unless_one_is_pushed(): void
    {
        $this->assertSame(
            ['text' => '8 Back Squat', 'workout_uuid' => self::STORED_UUID, 'removed' => false],
            PrismCellRevisionPlan::storedAfter(self::stored(), self::upsert('8 Back Squat'))
        );
        $this->assertSame(
            ['text' => '8 Back Squat', 'workout_uuid' => self::PUSHED_UUID, 'removed' => false],
            PrismCellRevisionPlan::storedAfter(null, self::upsert('8 Back Squat', self::PUSHED_UUID))
        );
    }

    #[Test]
    public function the_stored_day_after_a_removal_is_blank_and_removed(): void
    {
        $this->assertSame(
            ['text' => '', 'workout_uuid' => null, 'removed' => true],
            PrismCellRevisionPlan::storedAfter(self::stored(), self::removal())
        );
    }
}
