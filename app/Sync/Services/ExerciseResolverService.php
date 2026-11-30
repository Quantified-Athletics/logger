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
     * Resolve a synced log's exercise name to an Exercise. A standard exercise it matches is used as it
     * is: the standard library changes only through its history, never through a log. A name Logger
     * doesn't know becomes the athlete's own exercise; another user's exercise is never read or changed.
     */
    public function resolve(string $exerciseName, User $user, ?string $logType = null, ?string $canonicalName = null): Exercise
    {
        $canonical = $canonicalName ?: Str::snake($exerciseName);

        $standard = $this->findStandardExercise($exerciseName, $canonical);

        if ($standard) {
            return $standard;
        }

        $own = Exercise::withTrashed()
            ->where('user_id', $user->id)
            ->where('canonical_name', $canonical)
            ->first();

        if ($own) {
            if ($own->trashed()) {
                $own->restore();
            }

            $namesake = $this->findOwnExerciseByName($exerciseName, $user);

            $own->update([
                'name' => $namesake && ! $namesake->is($own) ? $own->name : $exerciseName,
                'log_type' => $logType ?: ($own->log_type ?: LogTypeTable::DEFAULT_LOG_TYPE),
            ]);

            return $own;
        }

        $namesake = $this->findOwnExerciseByName($exerciseName, $user);

        if ($namesake) {
            if ($namesake->trashed()) {
                $namesake->restore();
            }

            return $namesake;
        }

        return Exercise::create([
            'name' => $exerciseName,
            'canonical_name' => $canonical,
            'log_type' => $logType ?: LogTypeTable::DEFAULT_LOG_TYPE,
            'user_id' => $user->id,
            'show_in_feed' => true,
        ]);
    }

    /**
     * The athlete's exercise, soft-deleted or not, that holds this name. Logger keeps an athlete's names
     * unique without regard to case by asking here before it creates or renames one; the database holds
     * only `(owner_key, canonical_name)` unique since #74.
     */
    public function findOwnExerciseByName(string $exerciseName, User $user): ?Exercise
    {
        return Exercise::withTrashed()
            ->where('user_id', $user->id)
            ->whereRaw('LOWER(name) = ?', [strtolower($exerciseName)])
            ->first();
    }

    /**
     * Find a standard exercise by canonical name, then by former id, then by name and then by alias
     * (both case-insensitive).
     */
    private function findStandardExercise(string $exerciseName, string $canonical): ?Exercise
    {
        $exercise = Exercise::query()
            ->standard()
            ->where('canonical_name', $canonical)
            ->first()
            ?? $this->findStandardExerciseByFormerId($canonical)
            ?? Exercise::query()
                ->standard()
                ->whereRaw('LOWER(name) = ?', [strtolower($exerciseName)])
                ->first();

        if ($exercise) {
            return $exercise;
        }

        return ExerciseAlias::query()
            ->whereNull('user_id')
            ->whereRaw('LOWER(alias_name) = ?', [strtolower($exerciseName)])
            ->whereHas('exercise', fn ($query) => $query->standard())
            ->first()
            ?->exercise;
    }

    /**
     * Find the standard exercise whose former_ids contains the given canonical name.
     * The library forbids two rows sharing a former id; if it happens anyway, the lowest id wins.
     */
    public function findStandardExerciseByFormerId(string $canonical): ?Exercise
    {
        $matches = Exercise::query()
            ->standard()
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
