<?php

namespace Tests\Feature\Sync;

use App\Models\PersonalRecord;
use App\Models\User;
use App\Services\PR\PrNaturalKey;
use App\Sync\Actions\StoreSyncLogAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #116: re-syncing an existing log slot once wrote a second set of PRs. Since #111 the log's PRs are
 * reconciled, so syncing a slot three times leaves one live PR per natural key.
 */
class ResyncedSlotKeepsOnePrPerKeyTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function re_syncing_a_slot_twice_leaves_one_live_pr_per_key(): void
    {
        $athlete = User::factory()->create();
        $payload = [
            'exercise_name' => 'Back Squat',
            'date' => now()->toDateString(),
            'log_type' => 'barbell',
            'weight_unit' => 'lbs',
            'sets' => [
                ['weight' => 225, 'reps' => 5],
                ['weight' => 245, 'reps' => 3],
            ],
        ];
        $action = app(StoreSyncLogAction::class);

        $log = $action->execute($athlete, $payload, 'device-1');
        $this->assertNotSame(0, PersonalRecord::query()->where('lift_log_id', $log->id)->count(), 'The first sync records PRs.');

        $this->assertSame($log->id, $action->execute($athlete, $payload, 'device-1')->id);
        $this->assertSame($log->id, $action->execute($athlete, $payload, 'device-1')->id);

        $keys = PersonalRecord::query()->where('lift_log_id', $log->id)->get()
            ->map(fn (PersonalRecord $pr): string => PrNaturalKey::forRow($pr->getAttributes()))
            ->all();
        $this->assertSame(array_values(array_unique($keys)), $keys, 'A key holds more than one live PR.');
    }
}
