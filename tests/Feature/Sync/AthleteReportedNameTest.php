<?php

namespace Tests\Feature\Sync;

use App\Models\User;
use App\Sync\Models\AthleteFeedback;
use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismProgramCell;
use App\Sync\Models\PrismProgramComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Helpers\GrantsPrismAccess;
use Tests\TestCase;

/**
 * #186 S1: the first name an athlete reports with their feedback (`athlete_name`) is stored on the feedback and
 * its athlete comment, never merged into a user's name, and Prism's feed names the comment by the one name rule.
 */
class AthleteReportedNameTest extends TestCase
{
    use RefreshDatabase, GrantsPrismAccess;

    private const DEVICE_ID = '6f1c2b8e-3d4a-4e5f-9a1b-2c3d4e5f6a7b';

    private const PROGRAM_UUID = 'b7e2c1d0-5a4f-4e3d-9c2b-1a0f9e8d7c6b';

    private const WORKOUT_UUID = '3c9d8e7f-6a5b-4c3d-8e2f-1a0b9c8d7e6f';

    protected function setUp(): void
    {
        parent::setUp();
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        PrismAthletePublication::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'track' => 'peak',
            'start_date' => '2026-12-07',
            'raw' => '{"metadata":{},"workouts":[]}',
            'published_at' => now(),
        ]);
        PrismProgramCell::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'cell_id' => 'w2d3',
            'workout_uuid' => self::WORKOUT_UUID,
            'text' => 'Back Squat 5x5',
        ]);
    }

    public function test_the_new_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('athlete_feedback', ['reported_name', 'emailed_at']));
        $this->assertTrue(Schema::hasColumn('prism_program_comments', 'reported_name'));
    }

    public function test_a_send_with_a_name_stores_it_trimmed_on_the_feedback_and_the_comment(): void
    {
        $this->send($this->payload(['athlete_name' => '  Sam  ']))->assertOk()->assertExactJson(['status' => 'saved']);

        $this->assertSame('Sam', AthleteFeedback::sole()->reported_name);
        $this->assertSame('Sam', PrismProgramComment::sole()->reported_name);
    }

    public function test_a_name_of_60_characters_is_accepted_and_61_is_refused(): void
    {
        $this->send($this->payload(['athlete_name' => str_repeat('é', 60)]))->assertOk();
        $this->assertSame(str_repeat('é', 60), AthleteFeedback::sole()->reported_name);

        $this->send($this->payload(['athlete_name' => str_repeat('a', 61)]))->assertStatus(422);
        $this->assertSame(str_repeat('é', 60), AthleteFeedback::sole()->reported_name);
    }

    public function test_a_name_that_is_not_a_string_is_refused(): void
    {
        $this->send($this->payload(['athlete_name' => ['Sam']]))->assertStatus(422);
        $this->assertSame(0, AthleteFeedback::count());
    }

    public function test_a_send_without_a_name_or_with_a_blank_one_stores_null(): void
    {
        $this->send($this->payload())->assertOk();
        $this->assertNull(AthleteFeedback::sole()->reported_name);

        $this->send($this->payload(['athlete_name' => '   ']))->assertOk();
        $this->assertNull(AthleteFeedback::sole()->reported_name);
        $this->assertNull(PrismProgramComment::sole()->reported_name);
    }

    public function test_a_re_send_replaces_the_name_with_what_it_carries(): void
    {
        $this->send($this->payload(['athlete_name' => 'Sam']))->assertOk();
        $this->send($this->payload())->assertOk();

        $this->assertNull(AthleteFeedback::sole()->reported_name);
        $this->assertNull(PrismProgramComment::sole()->reported_name);
    }

    public function test_the_feed_sends_a_signed_out_athletes_name_plain_and_marks_them_not_signed_in(): void
    {
        $this->send($this->payload(['athlete_name' => 'Sam']))->assertOk();

        $row = $this->feedRow();
        $this->assertSame('Sam', $row['author_name']);
        $this->assertFalse($row['author_signed_in']);
        $this->assertNull($row['author_email']);
    }

    public function test_the_feed_gives_null_for_an_anonymous_athlete_without_a_name(): void
    {
        $this->send($this->payload())->assertOk();

        $row = $this->feedRow();
        $this->assertNull($row['author_name']);
        $this->assertFalse($row['author_signed_in']);
    }

    public function test_a_signed_in_send_is_named_by_the_user_and_the_name_is_never_merged_into_the_account(): void
    {
        $user = User::factory()->create(['name' => 'Samantha Jones', 'email' => 'sam@example.test']);
        $token = $user->createToken('athlete')->plainTextToken;

        $this->send($this->payload(['athlete_name' => 'Sammy']), ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertSame('Sammy', AthleteFeedback::sole()->reported_name);
        $this->assertSame('Samantha Jones', $user->fresh()->name);

        $body = $this->feedBody();
        $row = collect(json_decode($body, true)['comments'])->firstWhere('uuid', PrismProgramComment::sole()->uuid);
        $this->assertSame('Samantha Jones', $row['author_name']);
        $this->assertTrue($row['author_signed_in']);
        $this->assertNull($row['author_email']);
        $this->assertStringNotContainsString('sam@example.test', $body);
    }

    public function test_a_sign_in_that_links_the_row_switches_the_feed_to_the_users_name(): void
    {
        $user = User::factory()->create(['name' => 'Samantha Jones', 'email' => 'sam@example.test', 'password' => Hash::make('secret123')]);
        $this->send($this->payload(['athlete_name' => 'Sam']))->assertOk();
        $row = $this->feedRow();
        $this->assertSame('Sam', $row['author_name']);
        $this->assertFalse($row['author_signed_in']);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/sync/login', [
            'email' => 'sam@example.test',
            'password' => 'secret123',
            'device_id' => self::DEVICE_ID,
        ])->assertOk();
        $this->app['auth']->forgetGuards();

        $body = $this->feedBody();
        $row = collect(json_decode($body, true)['comments'])->firstWhere('uuid', PrismProgramComment::sole()->uuid);
        $this->assertSame('Samantha Jones', $row['author_name']);
        $this->assertTrue($row['author_signed_in']);
        $this->assertNull($row['author_email']);
        $this->assertStringNotContainsString('sam@example.test', $body);
        $this->assertSame('Samantha Jones', $user->fresh()->name);
    }

    public function test_a_coach_comment_keeps_its_authors_name(): void
    {
        $coach = $this->asPrismProgrammer(User::factory()->create(['name' => 'Coach Carter']), 'the-cove');
        PrismProgramComment::create([
            'gym_id' => 'the-cove',
            'program_uuid' => self::PROGRAM_UUID,
            'uuid' => '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f',
            'workout_uuid' => self::WORKOUT_UUID,
            'body' => 'Go heavy',
            'author_user_id' => $coach->id,
        ]);

        $row = collect(json_decode($this->feedBody(), true)['comments'])->firstWhere('uuid', '6f1c2d3e-4a5b-4c6d-8e7f-9a0b1c2d3e4f');
        $this->assertSame('Coach Carter', $row['author_name']);
        $this->assertTrue($row['author_signed_in']);
    }

    /**
     * @return array<string, mixed>
     */
    private function feedRow(): array
    {
        $comments = json_decode($this->feedBody(), true)['comments'];
        $this->app['auth']->forgetGuards();

        return collect($comments)->firstWhere('uuid', PrismProgramComment::sole()->uuid);
    }

    private function feedBody(): string
    {
        Sanctum::actingAs($this->asPrismProgrammer(User::factory()->create(), 'the-cove'), ['*']);

        return $this->withHeaders(['X-Device-Id' => 'coach-device'])
            ->getJson('/api/sync/prism/the-cove/changes')->assertOk()->getContent();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'date' => '2026-12-14',
            'track' => 'peak',
            'comment' => 'Felt strong today',
            'program_uuid' => self::PROGRAM_UUID,
            'workout_id' => 'w2d3',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $headers
     */
    private function send(array $payload, array $headers = []): TestResponse
    {
        return $this->withHeaders(array_merge(['X-Device-Id' => self::DEVICE_ID], $headers))
            ->postJson('/api/sync/feedback', $payload);
    }
}
