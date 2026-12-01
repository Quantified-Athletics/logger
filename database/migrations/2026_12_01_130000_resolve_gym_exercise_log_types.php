<?php

use App\ExerciseLibrary\ExerciseLogTypeMaterialiser;
use App\Models\Exercise;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every live gym row's `log_type` is resolved (#83 S3). Before #83 a gym row's `log_type` was only the
 * mirror of its override, so null unless the gym stored one. Each row now goes through the same
 * `ExerciseLogTypeMaterialiser` a save runs, on its layered record, PR family guard included, in chunks
 * so the small production box isn't held up.
 *
 * A row is written only when its log type changes, quietly and without touching `updated_at`: no model
 * hook runs, no activity is logged and nothing new reaches the sync feed. No column changes. A removed
 * gym row is left as it is; restoring it saves it, which resolves it.
 */
return new class extends Migration
{
    private const CHUNK = 100;

    public function up(): void
    {
        $materialiser = app(ExerciseLogTypeMaterialiser::class);

        Exercise::query()
            ->whereNotNull('gym_id')
            ->chunkById(self::CHUNK, function ($gymRows) use ($materialiser) {
                foreach ($gymRows as $gymRow) {
                    $materialiser->materialise($gymRow);

                    if (! $gymRow->isDirty(['log_type', 'log_type_override'])) {
                        continue;
                    }

                    $gymRow->timestamps = false;
                    $gymRow->saveQuietly();
                }
            });
    }

    /**
     * Puts every gym row's `log_type` back to its override, the mirror it held before #83. An override
     * the PR family guard wrote stays.
     */
    public function down(): void
    {
        DB::table('exercises')
            ->whereNotNull('gym_id')
            ->update(['log_type' => DB::raw('log_type_override')]);
    }
};
