<?php

namespace App\Sync\Services;

use App\ExerciseLibrary\ExerciseFactsWriter;
use App\Models\Exercise;
use App\Services\ExerciseTypes\LogTypeTable;
use App\Models\ExerciseAlias;
use App\Models\ExerciseMergeLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ExerciseResolverService
{
    public function __construct(private ?ExerciseFactsWriter $factsWriter = null) {}

    /**
     * Resolve a synced log's exercise to an Exercise, ids before names. In order: a standard exercise by
     * id (then former id); the athlete's own by id; a gym-only exercise by id (a retired one only for an
     * athlete with lift logs on it, #97); a standard exercise by name (then alias); a gym-only exercise
     * that is not retired by name or gym alias; the athlete's own by name; else a new one of the athlete's
     * own. A standard or gym exercise it matches is used as it is: a log never changes it. The athlete's
     * own soft-deleted exercise that was merged away resolves to the merge's live target and stays
     * deleted (#110); one never merged is restored.
     * The athlete's own exercise takes the name sent, never the log type: a log never decides an
     * exercise's log type (#96), which `POST /api/sync/exercises` sets. A new one takes the log's log type
     * (else the default) as facts, never as the override unless no facts reach it (#128 S3). Another
     * user's exercise is never read or changed.
     */
    public function resolve(string $exerciseName, User $user, ?string $logType = null, ?string $canonicalName = null): Exercise
    {
        $canonical = $canonicalName ?: Str::snake($exerciseName);

        $standardById = $this->findStandardExerciseById($canonical);

        if ($standardById) {
            return $standardById;
        }

        $own = Exercise::withTrashed()
            ->where('user_id', $user->id)
            ->where('canonical_name', $canonical)
            ->first();

        if ($own) {
            $mergeTarget = $this->liveMergeTargetOf($own);

            if ($mergeTarget) {
                return $mergeTarget;
            }

            if ($own->trashed()) {
                $own->restore();
            }

            $namesake = $this->findOwnExerciseByName($exerciseName, $user);

            $own->update([
                'name' => $namesake && ! $namesake->is($own) ? $own->name : $exerciseName,
            ]);

            return $own;
        }

        $gymOnly = $this->findGymOnlyExerciseById($canonical, $user)
            ?? $this->findStandardExerciseByName($exerciseName)
            ?? $this->findGymOnlyExerciseByName($exerciseName);

        if ($gymOnly) {
            return $gymOnly;
        }

        $namesake = $this->findOwnExerciseByName($exerciseName, $user);

        if ($namesake) {
            $mergeTarget = $this->liveMergeTargetOf($namesake);

            if ($mergeTarget) {
                return $mergeTarget;
            }

            if ($namesake->trashed()) {
                $namesake->restore();
            }

            return $namesake;
        }

        $exercise = new Exercise([
            'name' => $exerciseName,
            'canonical_name' => $canonical,
            'user_id' => $user->id,
            'show_in_feed' => true,
        ]);
        ($this->factsWriter ?? app(ExerciseFactsWriter::class))
            ->write($exercise, logType: $logType ?: LogTypeTable::DEFAULT_LOG_TYPE);
        $exercise->save();

        return $exercise;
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
     * The live exercise a soft-deleted exercise was merged into, following the chain when the target was
     * itself merged away (#110). Null for a live exercise, one never merged, or a chain that ends on a
     * deleted exercise nothing was merged into: those are restored as before. Another athlete's exercise
     * is never a target.
     */
    private function liveMergeTargetOf(Exercise $exercise): ?Exercise
    {
        $current = $exercise;
        $seen = [];

        while ($current->trashed() && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;

            $mergeLog = ExerciseMergeLog::query()
                ->where('source_exercise_id', $current->id)
                ->latest('id')
                ->first();

            $next = $mergeLog ? Exercise::withTrashed()->find($mergeLog->target_exercise_id) : null;

            if ($next === null) {
                return null;
            }

            $current = $next;
        }

        if ($current->is($exercise) || $current->trashed()) {
            return null;
        }

        return $current->user_id === null || $current->user_id === $exercise->user_id ? $current : null;
    }

    /**
     * Find a standard exercise by canonical name, then by former id.
     */
    private function findStandardExerciseById(string $canonical): ?Exercise
    {
        return Exercise::query()
            ->standard()
            ->where('canonical_name', $canonical)
            ->first()
            ?? $this->findStandardExerciseByFormerId($canonical);
    }

    /**
     * Find a standard exercise by name, then by standard alias (both case-insensitive).
     */
    private function findStandardExerciseByName(string $exerciseName): ?Exercise
    {
        return Exercise::query()
            ->standard()
            ->whereRaw('LOWER(name) = ?', [strtolower($exerciseName)])
            ->first()
            ?? ExerciseAlias::query()
                ->whereNull('user_id')
                ->whereRaw('LOWER(alias_name) = ?', [strtolower($exerciseName)])
                ->whereHas('exercise', fn ($query) => $query->standard())
                ->first()
                ?->exercise;
    }

    /**
     * The live gym-only exercise holding this canonical name, when exactly one gym holds it. An id two
     * gyms hold matches nothing, a retired row counting as held (#97). A retired row matches only an
     * athlete who already has lift logs on it, so their history stays on it.
     */
    private function findGymOnlyExerciseById(string $canonical, User $user): ?Exercise
    {
        $match = $this->soleOrNull(
            $this->gymOnlyExercises()->where('canonical_name', $canonical)->get()
        );

        if ($match === null || $match->retired_at === null) {
            return $match;
        }

        return $match->liftLogs()->where('user_id', $user->id)->exists() ? $match : null;
    }

    /**
     * The live, unretired gym-only exercise holding this name or gym alias (case-insensitive), when
     * exactly one such exercise holds it. A name two gyms hold matches nothing.
     */
    private function findGymOnlyExerciseByName(string $exerciseName): ?Exercise
    {
        $lowerName = strtolower($exerciseName);

        return $this->soleOrNull(
            $this->gymOnlyExercises()
                ->whereNull('retired_at')
                ->where(function (Builder $query) use ($lowerName) {
                    $query->whereRaw('LOWER(name) = ?', [$lowerName])
                        ->orWhereHas('aliases', fn (Builder $alias) => $alias
                            ->whereNull('user_id')
                            ->whereRaw('LOWER(alias_name) = ?', [$lowerName]));
                })
                ->get()
        );
    }

    /**
     * Live gym rows, retired ones included, whose canonical name no live standard exercise holds. A gym's
     * edit of a standard exercise is the standard movement, so it is never one of these.
     */
    private function gymOnlyExercises(): Builder
    {
        return Exercise::query()
            ->whereNotNull('gym_id')
            ->whereNotIn('canonical_name', Exercise::query()->standard()->whereNotNull('canonical_name')->select('canonical_name'));
    }

    /**
     * @param  Collection<int, Exercise>  $matches
     */
    private function soleOrNull(Collection $matches): ?Exercise
    {
        return $matches->count() === 1 ? $matches->first() : null;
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
