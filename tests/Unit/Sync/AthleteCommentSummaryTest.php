<?php

namespace Tests\Unit\Sync;

use App\Sync\AthleteCommentSummary;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #183 S1: a feedback row's thumbs and personalized swaps become the frozen `summary` shape:
 * `{ reactions: [{ name, reaction }], personalized: [{ from, to }] }`, or null when both lists are empty.
 */
class AthleteCommentSummaryTest extends TestCase
{
    #[Test]
    public function thumbs_come_in_ascending_numeric_slot_order_with_the_name_the_athlete_saw(): void
    {
        $summary = AthleteCommentSummary::fromFeedback([
            '10' => ['exerciseName' => 'Row', 'originalName' => null, 'reaction' => 'up'],
            '2' => ['exerciseName' => 'Box Squat', 'originalName' => 'Back Squat', 'reaction' => 'down'],
            '0' => ['exerciseName' => 'Burpees', 'originalName' => null, 'reaction' => 'down'],
        ], null);

        $this->assertSame([
            'reactions' => [
                ['name' => 'Burpees', 'reaction' => 'down'],
                ['name' => 'Box Squat', 'reaction' => 'down'],
                ['name' => 'Row', 'reaction' => 'up'],
            ],
            'personalized' => [],
        ], $summary);
    }

    #[Test]
    public function a_thumb_with_an_empty_name_or_an_unknown_reaction_is_left_out_and_names_are_trimmed(): void
    {
        $summary = AthleteCommentSummary::fromFeedback([
            '0' => ['exerciseName' => '  ', 'reaction' => 'up'],
            '1' => ['exerciseName' => 'Burpees', 'reaction' => 'meh'],
            '2' => ['exerciseName' => '  Pull-up ', 'reaction' => 'up'],
            '3' => ['reaction' => 'down'],
            '4' => 'not an entry',
        ], []);

        $this->assertSame([
            'reactions' => [['name' => 'Pull-up', 'reaction' => 'up']],
            'personalized' => [],
        ], $summary);
    }

    #[Test]
    public function swaps_are_listed_in_slot_order_only_where_the_original_is_non_empty_and_differs(): void
    {
        $summary = AthleteCommentSummary::fromFeedback(null, ['movements' => [
            ['slotIndex' => 3, 'name' => 'Ring Row', 'personalized' => true, 'originalName' => 'Pull-up'],
            ['slotIndex' => 0, 'name' => ' Box Squat ', 'personalized' => true, 'originalName' => ' Back Squat'],
            ['slotIndex' => 1, 'name' => 'Plank', 'personalized' => true, 'originalName' => null],
            ['slotIndex' => 2, 'name' => 'Lunge', 'personalized' => true, 'originalName' => ' Lunge '],
            ['slotIndex' => 4, 'name' => 'Dip', 'personalized' => true, 'originalName' => '  '],
            ['slotIndex' => 5, 'name' => 'Deadlift', 'personalized' => false, 'originalName' => 'Clean'],
            ['slotIndex' => 6, 'name' => 'Press', 'originalName' => 'Push Press'],
            ['slotIndex' => 7, 'name' => 'Curl', 'personalized' => 'true', 'originalName' => 'Hammer Curl'],
        ]]);

        $this->assertSame([
            'reactions' => [],
            'personalized' => [
                ['from' => 'Back Squat', 'to' => 'Box Squat'],
                ['from' => 'Pull-up', 'to' => 'Ring Row'],
            ],
        ], $summary);
    }

    #[Test]
    public function nothing_from_the_body_context_reaches_the_summary(): void
    {
        $summary = AthleteCommentSummary::fromFeedback(
            ['0' => ['exerciseName' => 'Box Squat', 'originalName' => 'Back Squat', 'reaction' => 'down',
                'region' => 'knee', 'reason' => 'pain']],
            ['movements' => [[
                'slotIndex' => 0, 'exerciseId' => 7, 'name' => 'Box Squat', 'reps' => 5, 'sets' => 3,
                'modifier' => 'light', 'personalized' => true, 'originalName' => 'Back Squat',
                'tag' => 'knee-friendly', 'ruleId' => 'r-12', 'triggerRegion' => 'knee', 'triggerStatus' => 'sore',
                'triggerIntensity' => 4, 'note' => 'Knee hurt',
            ]], 'bodyStatus' => ['knee' => 'sore']],
        );

        $this->assertSame([
            'reactions' => [['name' => 'Box Squat', 'reaction' => 'down']],
            'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
        ], $summary);
        $encoded = json_encode($summary);
        foreach (['knee', 'pain', 'sore', 'r-12', 'Knee hurt', 'light', 'trigger', 'tag', 'note'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded);
        }
    }

    #[Test]
    public function an_empty_summary_is_null(): void
    {
        $this->assertNull(AthleteCommentSummary::fromFeedback(null, null));
        $this->assertNull(AthleteCommentSummary::fromFeedback([], []));
        $this->assertNull(AthleteCommentSummary::fromFeedback(
            ['0' => ['exerciseName' => '', 'reaction' => 'up']],
            ['movements' => [['slotIndex' => 0, 'name' => 'Plank', 'personalized' => true, 'originalName' => null]]],
        ));
        $this->assertNull(AthleteCommentSummary::fromFeedback([], ['movements' => 'garbage']));
    }

    #[Test]
    public function both_keys_are_present_when_only_one_list_has_entries(): void
    {
        $swapsOnly = AthleteCommentSummary::fromFeedback([], ['movements' => [
            ['slotIndex' => 0, 'name' => 'Box Squat', 'personalized' => true, 'originalName' => 'Back Squat'],
        ]]);

        $this->assertSame(['reactions', 'personalized'], array_keys($swapsOnly));
        $this->assertSame([], $swapsOnly['reactions']);
    }

    #[Test]
    public function a_swapped_movement_with_a_thumb_appears_in_both_lists(): void
    {
        $summary = AthleteCommentSummary::fromFeedback(
            ['0' => ['exerciseName' => 'Box Squat', 'originalName' => 'Back Squat', 'reaction' => 'up']],
            ['movements' => [
                ['slotIndex' => 0, 'name' => 'Box Squat', 'personalized' => true, 'originalName' => 'Back Squat'],
            ]],
        );

        $this->assertSame([
            'reactions' => [['name' => 'Box Squat', 'reaction' => 'up']],
            'personalized' => [['from' => 'Back Squat', 'to' => 'Box Squat']],
        ], $summary);
    }
}
