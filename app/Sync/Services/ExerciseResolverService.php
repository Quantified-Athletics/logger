<?php

namespace App\Sync\Services;

use App\Models\Exercise;
use App\Services\ExerciseTypes\LogTypeTable;
use App\Models\ExerciseAlias;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ExerciseResolverService
{
    /**
     * Resolve an exercise name to an Exercise model.
     */
    public function resolve(string $exerciseName, User $user, ?string $logType = null, ?string $canonicalName = null): Exercise
    {
        $canonical = $canonicalName ?: Str::snake($exerciseName);

        // 1. Exact match on exercises.canonical_name (scoped to global only)
        $exercise = Exercise::query()
            ->whereNull('user_id')
            ->where('canonical_name', $canonical)
            ->first();

        if ($exercise) {
            $updates = [];
            if ($exercise->name !== $exerciseName) {
                $updates['name'] = $exerciseName;
            }
            // Populate log_type if not already set and we have one from the sync payload
            if ($logType && !$exercise->log_type) {
                $updates['log_type'] = $logType;
            }
            if (!empty($updates)) {
                $exercise->update($updates);
            }

            return $exercise;
        }

        // 1b. A standard exercise that carries the pushed canonical name as a former id
        $exercise = $this->findStandardExerciseByFormerId($canonical);

        if ($exercise) {
            if ($logType && !$exercise->log_type) {
                $exercise->update(['log_type' => $logType]);
            }

            return $exercise;
        }

        // 2. Case-insensitive match on exercises.name (scoped to global only)
        $exercise = Exercise::query()
            ->whereNull('user_id')
            ->whereRaw('LOWER(name) = ?', [strtolower($exerciseName)])
            ->first();

        if ($exercise) {
            $updates = [];
            if ($exercise->name !== $exerciseName) {
                $updates['name'] = $exerciseName;
            }
            if ($logType && !$exercise->log_type) {
                $updates['log_type'] = $logType;
            }
            if (!empty($updates)) {
                $exercise->update($updates);
            }

            return $exercise;
        }

        // 3. Case-insensitive match on exercise_aliases.alias_name (scoped to global only)
        $alias = ExerciseAlias::query()
            ->whereNull('user_id')
            ->whereRaw('LOWER(alias_name) = ?', [strtolower($exerciseName)])
            ->first();

        if ($alias) {
            $exercise = $alias->exercise;
            if ($exercise && $exercise->user_id === null) {
                $updates = [];
                if ($exercise->name !== $exerciseName) {
                    $updates['name'] = $exerciseName;
                }
                if ($logType && !$exercise->log_type) {
                    $updates['log_type'] = $logType;
                }
                if (!empty($updates)) {
                    $exercise->update($updates);
                }

                return $exercise;
            }
        }

        // 4. Auto-create new exercise or promote user-owned if canonical_name conflict exists
        $existingUserOwned = Exercise::query()
            ->whereNotNull('user_id')
            ->where('canonical_name', $canonical)
            ->first();

        if ($existingUserOwned) {
            $updates = ['user_id' => null];
            if ($existingUserOwned->name !== $exerciseName) {
                $updates['name'] = $exerciseName;
            }
            if ($logType && !$existingUserOwned->log_type) {
                $updates['log_type'] = $logType;
            }
            $existingUserOwned->update($updates);

            return $existingUserOwned;
        }

        return Exercise::create([
            'name' => $exerciseName,
            'canonical_name' => $canonical,
            'log_type' => $logType ?: LogTypeTable::DEFAULT_LOG_TYPE,
            'user_id' => null,
            'show_in_feed' => true,
        ]);
    }

    /**
     * Find the standard exercise whose former_ids contains the given canonical name.
     * The library forbids two rows sharing a former id; if it happens anyway, the lowest id wins.
     */
    private function findStandardExerciseByFormerId(string $canonical): ?Exercise
    {
        $matches = Exercise::query()
            ->whereNull('user_id')
            ->whereJsonContains('former_ids', $canonical)
            ->orderBy('id')
            ->get();

        if ($matches->count() > 1) {
            Log::warning('Several standard exercises claim the same former id; using the lowest id.', [
                'former_id' => $canonical,
                'exercise_ids' => $matches->pluck('id')->all(),
            ]);
        }

        return $matches->first();
    }
}
