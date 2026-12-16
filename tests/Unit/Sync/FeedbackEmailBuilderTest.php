<?php

namespace Tests\Unit\Sync;

use App\Sync\FeedbackEmail\FeedbackEmailBuilder;
use App\Sync\FeedbackEmail\FeedbackEmailContent;
use App\Sync\FeedbackEmail\FeedbackEmailFacts;
use App\Sync\FeedbackEmail\FeedbackEmailSection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * #186 S2: the feedback email's subject (E5) and sections (E6) come from pure builders, with no database or mail.
 */
class FeedbackEmailBuilderTest extends TestCase
{
    #[Test]
    public function every_thumb_up_puts_a_thumbs_up_in_front_of_the_subject(): void
    {
        $email = $this->build(['comment' => 'Great session', 'reactions' => [
            '0' => ['exerciseName' => 'Burpees', 'reaction' => 'up'],
            '3' => ['exerciseName' => 'Row', 'reaction' => 'up'],
        ]]);

        $this->assertSame('👍 Sam (not signed in) · Peak Wed Dec 16: "Great session"', $email->subject);
    }

    #[Test]
    public function every_thumb_down_puts_a_thumbs_down_in_front_of_the_subject(): void
    {
        $email = $this->build(['comment' => 'Too much', 'reactions' => [
            '1' => ['exerciseName' => 'Burpees', 'reaction' => 'down'],
        ]]);

        $this->assertSame('👎 Sam (not signed in) · Peak Wed Dec 16: "Too much"', $email->subject);
    }

    #[Test]
    public function mixed_thumbs_or_none_put_no_emoji_in_the_subject(): void
    {
        $mixed = $this->build(['comment' => 'Hmm', 'reactions' => [
            '0' => ['exerciseName' => 'Burpees', 'reaction' => 'up'],
            '1' => ['exerciseName' => 'Row', 'reaction' => 'down'],
        ]]);
        $none = $this->build(['comment' => 'Hmm', 'reactions' => null]);

        $this->assertSame('Sam (not signed in) · Peak Wed Dec 16: "Hmm"', $mixed->subject);
        $this->assertSame('Sam (not signed in) · Peak Wed Dec 16: "Hmm"', $none->subject);
    }

    #[Test]
    public function a_resend_for_a_row_already_emailed_starts_with_updated(): void
    {
        $email = $this->build(['comment' => 'Hmm'], alreadyEmailed: true);

        $this->assertSame('Updated: Sam (not signed in) · Peak Wed Dec 16: "Hmm"', $email->subject);
    }

    #[Test]
    public function the_subject_uses_the_one_name_rule(): void
    {
        $signedIn = $this->build(['comment' => 'Hmm', 'user_id' => 7], userName: 'Alex Doe', userEmail: 'alex@example.com');
        $anonymous = $this->build(['comment' => 'Hmm', 'reported_name' => null]);

        $this->assertSame('Alex Doe · Peak Wed Dec 16: "Hmm"', $signedIn->subject);
        $this->assertSame('Alex Doe', $signedIn->athleteName);
        $this->assertSame('Anonymous athlete · Peak Wed Dec 16: "Hmm"', $anonymous->subject);
    }

    #[Test]
    public function a_long_comment_is_cut_on_a_word_boundary_with_an_ellipsis(): void
    {
        $email = $this->build(['comment' => "  The squats felt heavy today and my\nknee was a bit sore by the end  "]);

        $this->assertSame('Sam (not signed in) · Peak Wed Dec 16: "The squats felt heavy today and my knee…"', $email->subject);
    }

    #[Test]
    public function a_comment_of_one_long_word_is_cut_hard(): void
    {
        $this->assertSame(str_repeat('a', 40).'…', FeedbackEmailBuilder::commentStart(str_repeat('a', 55)));
        $this->assertSame('Short and sweet', FeedbackEmailBuilder::commentStart(' Short and sweet '));
    }

    #[Test]
    public function no_comment_leaves_the_quoted_part_out_of_the_subject_and_the_quote_out_of_the_body(): void
    {
        $email = $this->build(['comment' => '   ', 'reactions' => ['0' => ['exerciseName' => 'Row', 'reaction' => 'up']]]);

        $this->assertSame('👍 Sam (not signed in) · Peak Wed Dec 16', $email->subject);
        $this->assertNull($this->section($email, 'comment'));
    }

    #[Test]
    public function the_comment_is_quoted_trimmed(): void
    {
        $email = $this->build(['comment' => "  Felt strong\ntoday  "]);

        $this->assertSame(["Felt strong\ntoday"], $this->section($email, 'comment')->lines);
    }

    #[Test]
    public function liked_and_didnt_like_list_the_seen_names_in_slot_order(): void
    {
        $email = $this->build(['reactions' => [
            '10' => ['exerciseName' => 'Row', 'originalName' => null, 'reaction' => 'up'],
            '2' => ['exerciseName' => 'Box Squat', 'originalName' => 'Back Squat', 'reaction' => 'down'],
            '0' => ['exerciseName' => 'Burpees', 'originalName' => null, 'reaction' => 'up'],
            '1' => ['exerciseName' => 'Plank', 'reaction' => 'down'],
        ]]);

        $liked = $this->section($email, 'liked');
        $disliked = $this->section($email, 'disliked');
        $this->assertSame('Liked', $liked->heading);
        $this->assertSame(['Burpees', 'Row'], $liked->lines);
        $this->assertSame("Didn't like", $disliked->heading);
        $this->assertSame(['Plank', 'Box Squat'], $disliked->lines);
    }

    #[Test]
    public function an_empty_thumb_list_is_left_out(): void
    {
        $email = $this->build(['reactions' => ['0' => ['exerciseName' => 'Row', 'reaction' => 'up']]]);

        $this->assertNotNull($this->section($email, 'liked'));
        $this->assertNull($this->section($email, 'disliked'));
    }

    #[Test]
    public function personalized_lists_swaps_with_reasons_and_leaves_accessories_and_dose_only_changes_out(): void
    {
        $email = $this->build(['context' => ['movements' => [
            ['slotIndex' => 3, 'name' => 'Ring Row', 'personalized' => true, 'originalName' => 'Pull-up',
                'goalLabel' => 'First pull-up'],
            ['slotIndex' => 0, 'name' => 'Box Squat', 'personalized' => true, 'originalName' => 'Back Squat',
                'triggerRegion' => 'knee', 'triggerStatus' => 'sensitive'],
            ['slotIndex' => 1, 'name' => 'Plank', 'personalized' => true, 'originalName' => null, 'goalLabel' => 'Core'],
            ['slotIndex' => 2, 'name' => 'Lunge', 'personalized' => true, 'originalName' => ' Lunge ',
                'triggerIntensity' => 'low', 'triggerDirection' => 'down'],
            ['slotIndex' => 4, 'name' => 'Push-up', 'personalized' => true, 'originalName' => 'Bench Press',
                'triggerRegion' => 'shoulder', 'triggerStatus' => null, 'goalLabel' => 'Strength', 'triggerDirection' => 'down'],
            ['slotIndex' => 5, 'name' => 'Deadlift', 'personalized' => false, 'originalName' => 'Clean'],
            ['slotIndex' => 6, 'name' => 'Air Bike', 'personalized' => true, 'originalName' => 'Row'],
        ]]]);

        $section = $this->section($email, 'personalized');
        $this->assertSame('Personalized today', $section->heading);
        $this->assertSame([
            'Back Squat → Box Squat (knee: sensitive)',
            'Pull-up → Ring Row (goal: First pull-up)',
            'Bench Press → Push-up (shoulder, goal: Strength, intensity down)',
            'Row → Air Bike',
        ], $section->lines);
    }

    #[Test]
    public function no_swap_leaves_personalized_out(): void
    {
        $email = $this->build(['context' => ['movements' => [
            ['slotIndex' => 0, 'name' => 'Plank', 'personalized' => true, 'originalName' => null],
        ]]]);

        $this->assertNull($this->section($email, 'personalized'));
    }

    #[Test]
    public function the_workout_names_the_program_week_day_and_title(): void
    {
        $email = $this->build(['workout_id' => 'w2d3', 'context' => ['programDayName' => ' Upper Push ']], programName: 'Winter Block');

        $this->assertSame(['Program: Winter Block', 'Week 2, Day 3', 'Workout: Upper Push'], $this->section($email, 'workout')->lines);
    }

    #[Test]
    public function unknown_workout_parts_are_left_out(): void
    {
        $partial = $this->build(['workout_id' => 'odd', 'context' => null], programName: 'Winter Block');
        $unknown = $this->build(['workout_id' => null, 'program_uuid' => null, 'context' => []]);

        $this->assertSame(['Program: Winter Block'], $this->section($partial, 'workout')->lines);
        $this->assertNull($this->section($unknown, 'workout'));
    }

    #[Test]
    public function who_shows_the_user_email_when_signed_in_and_a_short_device_id_otherwise(): void
    {
        $signedIn = $this->build(['user_id' => 7], userName: 'Alex Doe', userEmail: 'alex@example.com');
        $device = $this->build([]);

        $this->assertSame(['Alex Doe', 'alex@example.com'], $this->section($signedIn, 'who')->lines);
        $this->assertSame(['Sam (not signed in)', 'Device 3f2a9c1b'], $this->section($device, 'who')->lines);
    }

    #[Test]
    public function the_history_line_counts_by_athlete_when_signed_in_and_by_device_otherwise(): void
    {
        $this->assertSame('First feedback from this athlete', FeedbackEmailBuilder::historyLine(true, 1, null));
        $this->assertSame('First feedback from this device', FeedbackEmailBuilder::historyLine(false, 1, null));
        $this->assertSame('2nd feedback from this athlete, last on Mon Dec 14, 2026', FeedbackEmailBuilder::historyLine(true, 2, '2026-12-14'));
        $this->assertSame('3rd feedback from this device, last on Fri Nov 6, 2026', FeedbackEmailBuilder::historyLine(false, 3, '2026-11-06'));
        $this->assertSame('11th feedback from this device, last on Fri Nov 6, 2026', FeedbackEmailBuilder::historyLine(false, 11, '2026-11-06'));
        $this->assertSame('21st feedback from this athlete, last on Fri Nov 6, 2026', FeedbackEmailBuilder::historyLine(true, 21, '2026-11-06'));

        $email = $this->build([], historyCount: 4, lastOtherDate: '2026-12-10');
        $this->assertSame(['4th feedback from this device, last on Thu Dec 10, 2026'], $this->section($email, 'history')->lines);
    }

    #[Test]
    public function the_raw_data_is_the_whole_feedback_as_pretty_json(): void
    {
        $email = $this->build(['comment' => 'Hi', 'reactions' => ['0' => ['exerciseName' => 'Row', 'reaction' => 'up']]]);

        $raw = $this->section($email, 'raw');
        $this->assertSame('Raw data', $raw->heading);
        $decoded = json_decode($raw->lines[0], true);
        $this->assertSame(
            ['date', 'track', 'device_id', 'user_id', 'program_uuid', 'workout_id', 'workout_uuid', 'reported_name', 'comment', 'reactions', 'context'],
            array_keys($decoded),
        );
        $this->assertSame('2026-12-16', $decoded['date']);
        $this->assertStringContainsString("{\n    \"date\"", $raw->lines[0]);
        $this->assertStringStartsWith('{', json_encode(json_decode($raw->lines[0])->reactions));
    }

    #[Test]
    public function the_raw_json_is_html_escaped_in_the_html_part(): void
    {
        $email = $this->build(['comment' => '<script>alert("x")</script> & more']);

        $raw = $this->section($email, 'raw');
        $this->assertStringContainsString('<script>alert', $raw->lines[0]);
        $this->assertStringNotContainsString('<script>', $raw->html);
        $this->assertStringContainsString('&lt;script&gt;', $raw->html);
        $this->assertStringContainsString('&amp; more', $raw->html);
    }

    #[Test]
    public function the_sections_come_in_the_agreed_order(): void
    {
        $email = $this->build([
            'comment' => 'Hi',
            'user_id' => 7,
            'workout_id' => 'w1d1',
            'reactions' => [
                '0' => ['exerciseName' => 'Row', 'reaction' => 'up'],
                '1' => ['exerciseName' => 'Plank', 'reaction' => 'down'],
            ],
            'context' => ['programDayName' => 'Legs', 'movements' => [
                ['slotIndex' => 0, 'name' => 'Box Squat', 'personalized' => true, 'originalName' => 'Back Squat'],
            ]],
        ], userName: 'Alex', userEmail: 'alex@example.com', programName: 'Block');

        $this->assertSame(
            ['comment', 'liked', 'disliked', 'personalized', 'workout', 'who', 'history', 'raw'],
            array_map(fn (FeedbackEmailSection $section): string => $section->key, $email->sections),
        );
    }

    /**
     * @param  array<string, mixed>  $feedback
     */
    private function build(
        array $feedback,
        ?string $userName = null,
        ?string $userEmail = null,
        ?string $programName = null,
        int $historyCount = 1,
        ?string $lastOtherDate = null,
        bool $alreadyEmailed = false,
    ): FeedbackEmailContent {
        return FeedbackEmailBuilder::build(new FeedbackEmailFacts(
            feedback: array_merge([
                'date' => '2026-12-16',
                'track' => 'peak',
                'device_id' => '3f2a9c1b-7d4e-4c1a-9f00-0123456789ab',
                'user_id' => null,
                'program_uuid' => '11111111-2222-3333-4444-555555555555',
                'workout_id' => 'w2d3',
                'workout_uuid' => '66666666-7777-8888-9999-000000000000',
                'reported_name' => 'Sam',
                'comment' => null,
                'reactions' => null,
                'context' => null,
            ], $feedback),
            userName: $userName,
            userEmail: $userEmail,
            programName: $programName,
            historyCount: $historyCount,
            lastOtherDate: $lastOtherDate,
            alreadyEmailed: $alreadyEmailed,
        ));
    }

    private function section(FeedbackEmailContent $email, string $key): ?FeedbackEmailSection
    {
        foreach ($email->sections as $section) {
            if ($section->key === $key) {
                return $section;
            }
        }

        return null;
    }
}
