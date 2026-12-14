<?php

namespace Tests\Feature\Sync\Prism;

use App\Sync\Models\Gym;
use App\Sync\Models\PrismAthletePublication;
use App\Sync\Models\PrismPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Athlete reads a gym's pace overrides with its track programs, so a block's pacing there uses the gym's paces, as
 * Prism's does. Logger passes Prism's stored `pacing` through unchanged and only when the gym has some.
 */
class TrackProgramsPacingTest extends TestCase
{
    use RefreshDatabase;

    private const PACING = [
        'transitionSec' => [2, 5],
        'classes' => ['ballisticLight' => ['rep' => [2, 3.5]]],
        'movements' => ['fixture-box-leap' => ['rep' => [1.5, 3], 'setup' => [0, 2], 'breakEvery' => null, 'effort' => 2]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-14 12:00:00');
        Gym::create(['id' => 'the-cove', 'name' => 'The Cove']);
        Gym::create(['id' => 'other-gym', 'name' => 'Other Gym']);
        $publication = new PrismAthletePublication([
            'gym_id' => 'the-cove',
            'program_uuid' => 'prog-1',
            'track' => 'peak',
            'start_date' => '2026-12-14',
            'raw' => json_encode(['metadata' => ['program_name' => 'Peak'], 'workouts' => []]),
        ]);
        $publication->published_at = now();
        $publication->save();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function storePreferences(array $data, string $gym = 'the-cove'): void
    {
        PrismPreference::updateOrCreate(['gym_id' => $gym], ['data' => $data, 'device_id' => 'dev-prism']);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function read(array $headers = []): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => 'dev-a'] + $headers)->getJson('/api/sync/gyms/the-cove/track-programs');
    }

    public function test_a_gym_with_no_preferences_sends_no_pacing(): void
    {
        $response = $this->read()->assertOk();

        $this->assertArrayNotHasKey('pacing', $response->json());
    }

    public function test_preferences_without_pacing_send_no_pacing(): void
    {
        $this->storePreferences(['programmingRules' => ['squat' => ['maxConsecutiveDays' => 1]]]);

        $this->assertArrayNotHasKey('pacing', $this->read()->assertOk()->json());
    }

    public function test_an_empty_pacing_sends_no_pacing(): void
    {
        $this->storePreferences(['pacing' => new \stdClass]);

        $this->assertArrayNotHasKey('pacing', $this->read()->assertOk()->json());
    }

    public function test_the_gyms_pacing_is_sent_as_prism_stored_it(): void
    {
        $this->storePreferences(['pacing' => self::PACING, 'programmingRules' => ['x' => 1]]);

        $response = $this->read()->assertOk();

        $this->assertSame(self::PACING, $response->json('pacing'));
        $this->assertArrayNotHasKey('programmingRules', $response->json());
        $this->assertStringContainsString('"rep":[2,3.5]', $response->getContent());
    }

    public function test_another_gyms_pacing_is_never_sent(): void
    {
        $this->storePreferences(['pacing' => self::PACING], 'other-gym');

        $this->assertArrayNotHasKey('pacing', $this->read()->assertOk()->json());
    }

    public function test_a_pace_change_changes_the_etag_and_the_body(): void
    {
        $this->storePreferences(['pacing' => self::PACING]);
        $before = $this->read()->headers->get('ETag');

        $this->storePreferences(['pacing' => ['transitionSec' => [1, 1]]]);
        $response = $this->read(['If-None-Match' => $before]);

        $response->assertOk();
        $this->assertNotSame($before, $response->headers->get('ETag'));
        $this->assertSame(['transitionSec' => [1, 1]], $response->json('pacing'));
    }

    public function test_unchanged_pacing_keeps_the_etag(): void
    {
        $this->storePreferences(['pacing' => self::PACING]);
        $etag = $this->read()->headers->get('ETag');

        $this->read(['If-None-Match' => $etag])->assertStatus(304);
    }
}
