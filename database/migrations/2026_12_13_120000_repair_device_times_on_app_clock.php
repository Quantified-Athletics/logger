<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #176: device times stored before the fix held UTC digits, which Logger reads back in the app time zone
 * (Los Angeles in production), 7 or 8 hours late. No schema change; values are written raw through the query
 * builder, and no `updated_at` moves.
 *
 * - `athlete_queue_items.item_updated_at` is set from the row's own JSON `updatedAt` on the app clock. Exact
 *   and idempotent; `down()` writes the UTC digits the old code stored.
 * - `prism_cell_revisions.committed_at` and `prism_programs.archived_at` are shifted per row from UTC digits
 *   to app-time-zone digits, so daylight saving is right. `down()` shifts back. Nulls stay null.
 *
 * The conversion is inlined (the same as `App\Sync\DeviceTime::parse`), so the migration never depends on an
 * app class a later change may delete.
 */
return new class extends Migration
{
    public function up(): void
    {
        $appTimeZone = config('app.timezone');

        $this->repairQueueItems(fn (string $updatedAt): Carbon => Carbon::parse($updatedAt)->setTimezone($appTimeZone));
        $this->shift('prism_cell_revisions', 'committed_at', 'UTC', $appTimeZone);
        $this->shift('prism_programs', 'archived_at', 'UTC', $appTimeZone);
    }

    public function down(): void
    {
        $appTimeZone = config('app.timezone');

        $this->repairQueueItems(fn (string $updatedAt): Carbon => Carbon::parse($updatedAt)->utc());
        $this->shift('prism_cell_revisions', 'committed_at', $appTimeZone, 'UTC');
        $this->shift('prism_programs', 'archived_at', $appTimeZone, 'UTC');
    }

    /**
     * A row whose JSON has no readable `updatedAt` is left as it is.
     *
     * @param  callable(string): Carbon  $instantOf
     */
    private function repairQueueItems(callable $instantOf): void
    {
        DB::table('athlete_queue_items')
            ->select(['id', 'item', 'item_updated_at'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($instantOf): void {
                foreach ($rows as $row) {
                    $item = json_decode((string) $row->item, true);
                    $updatedAt = is_array($item) ? ($item['updatedAt'] ?? null) : null;

                    if (! is_string($updatedAt) || $updatedAt === '') {
                        continue;
                    }

                    try {
                        $digits = $instantOf($updatedAt)->format('Y-m-d H:i:s.u');
                    } catch (\Throwable) {
                        continue;
                    }

                    if ($this->sameDigits((string) $row->item_updated_at, $digits)) {
                        continue;
                    }

                    DB::table('athlete_queue_items')->where('id', $row->id)->update(['item_updated_at' => $digits]);
                }
            });
    }

    /**
     * Reads each non-null value's digits in one time zone and writes the same instant's digits in another,
     * keeping fractional seconds only when the stored value had them.
     */
    private function shift(string $table, string $column, string $fromTimeZone, string $toTimeZone): void
    {
        if ($fromTimeZone === $toTimeZone) {
            return;
        }

        DB::table($table)
            ->select(['id', $column])
            ->whereNotNull($column)
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $column, $fromTimeZone, $toTimeZone): void {
                foreach ($rows as $row) {
                    $stored = (string) $row->{$column};
                    $format = str_contains($stored, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
                    $shifted = Carbon::parse($stored, $fromTimeZone)->setTimezone($toTimeZone)->format($format);

                    DB::table($table)->where('id', $row->id)->update([$column => $shifted]);
                }
            });
    }

    private function sameDigits(string $stored, string $digits): bool
    {
        return Carbon::parse($stored, 'UTC')->format('Y-m-d H:i:s.u') === $digits;
    }
};
