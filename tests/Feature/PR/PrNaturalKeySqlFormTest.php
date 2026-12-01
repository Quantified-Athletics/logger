<?php

namespace Tests\Feature\PR;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Models\User;
use App\Services\PR\PrNaturalKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * #120 S1: PrNaturalKey's PHP form and its SQL form give the same key on a stored row, keyed or unkeyed,
 * and the SQL form is null on a trashed row and on a row without a slot.
 */
class PrNaturalKeySqlFormTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pr(array $overrides): int
    {
        $athlete = User::factory()->create();
        $exercise = Exercise::factory()->create(['user_id' => null]);
        $log = LiftLog::factory()->create(['user_id' => $athlete->id, 'exercise_id' => $exercise->id]);

        return DB::table('personal_records')->insertGetId(array_merge([
            'user_id' => $athlete->id,
            'exercise_id' => $exercise->id,
            'lift_log_id' => $log->id,
            'unit' => 'lbs',
            'value' => 18,
            'achieved_at' => '2026-11-20 09:00:00',
            'created_at' => '2026-11-20 09:00:00',
            'updated_at' => '2026-11-20 09:00:00',
        ], $overrides));
    }

    private function sqlKey(int $id): ?string
    {
        $expression = PrNaturalKey::sqlExpression(DB::connection()->getDriverName());

        return DB::table('personal_records')->where('id', $id)->selectRaw("{$expression} as natural_key")->value('natural_key');
    }

    private function phpKey(int $id): ?string
    {
        return PrNaturalKey::forRow((array) DB::table('personal_records')->find($id));
    }

    #[Test]
    public function both_forms_agree_on_a_keyed_row(): void
    {
        $id = $this->pr(['pr_type' => 'speed', 'rep_count' => null, 'weight' => 220, 'pr_slot' => 'load=220;distance=40']);

        $this->assertStringEndsWith('|speed|load=220;distance=40', $this->phpKey($id));
        $this->assertSame($this->phpKey($id), $this->sqlKey($id));
    }

    #[Test]
    public function both_forms_agree_on_an_unkeyed_row(): void
    {
        $id = $this->pr(['pr_type' => 'one_rm', 'rep_count' => null, 'weight' => null, 'pr_slot' => '']);

        $this->assertStringEndsWith('|one_rm|', $this->phpKey($id));
        $this->assertSame($this->phpKey($id), $this->sqlKey($id));
    }

    #[Test]
    public function the_sql_form_is_null_on_a_trashed_row_and_on_a_row_without_a_slot(): void
    {
        $trashed = $this->pr(['pr_type' => 'one_rm', 'pr_slot' => '', 'deleted_at' => '2026-11-21 09:00:00']);
        $withoutSlot = $this->pr(['pr_type' => 'one_rm', 'pr_slot' => null]);

        $this->assertNull($this->sqlKey($trashed));
        $this->assertNull($this->sqlKey($withoutSlot));
        $this->assertNull($this->phpKey($withoutSlot));
    }
}
