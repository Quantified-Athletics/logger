<?php

namespace Tests\Feature\Sync;

use App\Mail\AthleteFeedbackEmail;
use App\Sync\FeedbackEmail\FeedbackEmailBuilder;
use App\Sync\FeedbackEmail\FeedbackEmailFacts;
use Illuminate\Mail\Mailables\Address;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #186 S4: the feedback Mailable renders what the pure builders return, in HTML and plain text. From is the app's
 * address as "{name} via Squirby" (never the athlete's), Reply-To is the user's email only when signed in, and the
 * sections come in E6's order in both parts, the raw JSON last after "Raw data".
 */
class AthleteFeedbackEmailRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mail.from.address' => 'hello@squirby.test',
            'mail.from.name' => 'Squirby',
        ]);
    }

    #[Test]
    public function it_comes_from_the_app_address_with_the_athlete_name_never_the_athlete_address(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->signedInFacts());

        $mail->assertFrom('hello@squirby.test', 'Alex Doe via Squirby');
        $this->assertFalse($mail->hasFrom('alex@example.com'));
    }

    #[Test]
    public function a_signed_in_athlete_gets_their_email_as_reply_to(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->signedInFacts());

        $mail->assertHasReplyTo('alex@example.com');
        $this->assertSame(['alex@example.com'], array_map(fn (Address $address): string => $address->address, $mail->envelope()->replyTo));
    }

    #[Test]
    public function an_anonymous_athlete_gets_no_reply_to_even_when_an_email_is_known(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->facts(['user_id' => null], userEmail: 'stray@example.com'));

        $mail->assertFrom('hello@squirby.test', 'Sam (not signed in) via Squirby');
        $this->assertSame([], $mail->envelope()->replyTo);
    }

    #[Test]
    public function the_subject_is_the_builders_subject(): void
    {
        $facts = $this->signedInFacts();
        $mail = AthleteFeedbackEmail::fromFacts($facts);

        $mail->assertHasSubject(FeedbackEmailBuilder::build($facts)->subject);
        $mail->assertHasSubject('Alex Doe · Peak Wed Dec 16: "Knee felt off on the squats"');
    }

    #[Test]
    public function the_html_part_shows_the_sections_in_order_with_the_raw_json_last(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->signedInFacts());

        $mail->assertSeeInOrderInHtml([
            'Knee felt off on the squats',
            'Liked',
            'Burpees',
            'Row',
            "Didn't like",
            'Goblet Squat',
            'Personalized today',
            'Back Squat → Goblet Squat (knee: sensitive, goal: Strength, intensity down)',
            'Program: Winter Block',
            'Week 2, Day 3',
            'Workout: Lower Body A',
            'Alex Doe',
            'alex@example.com',
            '3rd feedback from this athlete, last on Mon Dec 14, 2026',
            'Raw data',
            '"reported_name"',
        ], false);

        $html = $mail->render();
        $this->assertMatchesRegularExpression('#Raw data.*<pre[^>]*>.*</pre>\s*(</div>\s*)*</body>\s*</html>\s*$#s', $html);
        $this->assertSame(1, substr_count($html, '<pre'));
        $this->assertStringContainsString('<meta charset="utf-8">', $html);
    }

    #[Test]
    public function the_html_part_escapes_the_comment_and_the_raw_json(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->facts(['comment' => '<script>alert(1)</script>']));
        $html = $mail->render();

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    #[Test]
    public function the_text_part_shows_the_sections_in_order_with_the_raw_json_last(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->signedInFacts());

        $mail->assertSeeInOrderInText([
            '> Knee felt off on the squats',
            'Liked',
            '- Burpees',
            '- Row',
            "Didn't like",
            '- Goblet Squat',
            'Personalized today',
            '- Back Squat → Goblet Squat (knee: sensitive, goal: Strength, intensity down)',
            'Program: Winter Block',
            'Week 2, Day 3',
            'Workout: Lower Body A',
            'Alex Doe',
            'alex@example.com',
            '3rd feedback from this athlete, last on Mon Dec 14, 2026',
            'Raw data',
            '"reported_name": "Sam"',
        ], false);

        $text = $this->renderText($mail);
        $json = FeedbackEmailBuilder::build($this->signedInFacts())->sections;
        $rawJson = end($json)->lines[0];

        $this->assertStringEndsWith($rawJson, rtrim($text));
        $this->assertStringContainsString("Raw data\n\n".$rawJson, $text);
        $this->assertStringNotContainsString('&quot;', $text);
        $this->assertStringNotContainsString('&gt;', $text);
    }

    #[Test]
    public function the_text_part_has_no_html_and_no_runs_of_blank_lines(): void
    {
        $text = $this->renderText(AthleteFeedbackEmail::fromFacts($this->signedInFacts()));

        $this->assertStringNotContainsString('<', $text);
        $this->assertDoesNotMatchRegularExpression("/\n\s*\n\s*\n/", $text);
    }

    #[Test]
    public function a_feedback_with_only_a_thumb_leaves_out_the_quote_and_the_empty_lists(): void
    {
        $mail = AthleteFeedbackEmail::fromFacts($this->facts([
            'comment' => null,
            'reactions' => ['3' => ['exerciseName' => 'Row', 'reaction' => 'up']],
            'context' => null,
        ]));
        $html = $mail->render();
        $text = $this->renderText($mail);

        $this->assertStringNotContainsString('<blockquote', $html);
        $this->assertStringNotContainsString("Didn't like", $html);
        $this->assertStringNotContainsString('Personalized today', $html);
        $this->assertStringNotContainsString('> ', $text);
        $this->assertStringNotContainsString("Didn't like", $text);
        $mail->assertSeeInOrderInText(['Liked', '- Row', 'Sam (not signed in)', 'Device 3f2a9c1b', 'First feedback from this device', 'Raw data'], false);
    }

    private function renderText(AthleteFeedbackEmail $mail): string
    {
        return (fn (): string => $this->renderForAssertions()[1])->call($mail);
    }

    private function signedInFacts(): FeedbackEmailFacts
    {
        return $this->facts([
            'user_id' => 7,
            'comment' => 'Knee felt off on the squats',
            'reactions' => [
                '0' => ['exerciseName' => 'Burpees', 'reaction' => 'up'],
                '2' => ['exerciseName' => 'Goblet Squat', 'reaction' => 'down'],
                '4' => ['exerciseName' => 'Row', 'reaction' => 'up'],
            ],
            'context' => [
                'programDayName' => 'Lower Body A',
                'movements' => [
                    [
                        'slotIndex' => 2,
                        'name' => 'Goblet Squat',
                        'personalized' => true,
                        'originalName' => 'Back Squat',
                        'triggerRegion' => 'knee',
                        'triggerStatus' => 'sensitive',
                        'triggerDirection' => 'down',
                        'goalLabel' => 'Strength',
                    ],
                ],
            ],
        ], userName: 'Alex Doe', userEmail: 'alex@example.com', programName: 'Winter Block', historyCount: 3, lastOtherDate: '2026-12-14');
    }

    /**
     * @param  array<string, mixed>  $feedback
     */
    private function facts(
        array $feedback,
        ?string $userName = null,
        ?string $userEmail = null,
        ?string $programName = null,
        int $historyCount = 1,
        ?string $lastOtherDate = null,
    ): FeedbackEmailFacts {
        return new FeedbackEmailFacts(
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
            alreadyEmailed: false,
        );
    }
}
