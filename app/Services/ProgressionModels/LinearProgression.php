<?php

namespace App\Services\ProgressionModels;

use App\Models\Exercise;
use App\Models\LiftLog;
use App\Services\ExerciseTypes\LogTypeTable;
use App\Services\OneRepMaxCalculatorService;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class LinearProgression implements ProgressionModel
{
    const RESOLUTION = 5.0;
    const LOOKBACK_WEEKS = 4;

    protected OneRepMaxCalculatorService $oneRepMaxCalculatorService;

    public function __construct(OneRepMaxCalculatorService $oneRepMaxCalculatorService)
    {
        $this->oneRepMaxCalculatorService = $oneRepMaxCalculatorService;
    }

    public function suggest(int $userId, int $exerciseId, Carbon $forDate = null): ?object
    {
        $forDate = $forDate ?? Carbon::now();
        if (! $this->suggestsFor($exerciseId)) {
            return null;
        }

        $recentLiftLogs = LiftLog::with('liftSets')
            ->where('user_id', $userId)
            ->where('exercise_id', $exerciseId)
            ->where('logged_at', '>=', $forDate->copy()->subWeeks(self::LOOKBACK_WEEKS))
            ->orderBy('logged_at', 'desc')
            ->get()
            // A banded log, which a gym exercise can hold beside weighted ones, has no weight
            ->filter(fn (LiftLog $liftLog) => is_numeric($liftLog->display_weight))
            ->values();

        if ($recentLiftLogs->isEmpty()) {
            return null;
        }

        $closestLog = $this->findClosestLiftLog($userId, $exerciseId, $recentLiftLogs);

        $user = \App\Models\User::find($userId);
        $unitResolver = app(\App\Services\UnitResolver::class);
        $preferredUnit = $unitResolver->getPreferredWeightUnit($user);

        $lastWeight = null;
        if ($closestLog) {
            $firstSet = $closestLog->liftSets->first();
            $loggedUnit = $firstSet->unit ?? 'lbs';
            $lastWeight = $unitResolver->convert($closestLog->display_weight, $loggedUnit, $preferredUnit);
        }
        $targetReps = $closestLog ? $closestLog->display_reps : config('training.defaults.reps', 10);

        $suggestedWeight = $this->suggestNextWeight($userId, $exerciseId, $targetReps, $forDate, $recentLiftLogs);

        return (object)[
            'suggestedWeight' => $suggestedWeight,
            'reps' => $closestLog ? $closestLog->display_reps : config('training.defaults.reps', 10),
            'sets' => $closestLog ? $closestLog->display_rounds : config('training.defaults.sets', 3),
            'lastWeight' => $lastWeight,
            'lastReps' => $closestLog ? $closestLog->display_reps : null,
            'lastSets' => $closestLog ? $closestLog->display_rounds : null,
        ];
    }

    private function suggestNextWeight(int $userId, int $exerciseId, int $targetReps, Carbon $forDate = null, Collection $recentLiftLogs = null): float|false
    {
        $forDate = $forDate ?? Carbon::now();

        if ($recentLiftLogs === null) {
            if (! $this->suggestsFor($exerciseId)) {
                return false;
            }

            $recentLiftLogs = LiftLog::with('liftSets')
                ->where('user_id', $userId)
                ->where('exercise_id', $exerciseId)
                ->where('logged_at', '>=', $forDate->copy()->subWeeks(self::LOOKBACK_WEEKS))
                ->orderBy('logged_at', 'desc')
                ->get();
        }

        if ($recentLiftLogs->isEmpty()) {
            return false;
        }

        $user = \App\Models\User::find($userId);
        $unitResolver = app(\App\Services\UnitResolver::class);
        $preferredUnit = $unitResolver->getPreferredWeightUnit($user);

        $allEstimated1RMs = collect();
        $hasRecentHigherOrEqualReps = false;

        foreach ($recentLiftLogs as $liftLog) {
            $loggedUnit = $liftLog->liftSets->first()->unit ?? 'lbs';
            foreach ($liftLog->liftSets as $liftSet) {
                if ($liftSet->reps >= $targetReps) {
                    $hasRecentHigherOrEqualReps = true;
                }
                if ($liftSet->weight > 0 && $liftSet->reps > 0) {
                    $weightInPreferredUnit = $unitResolver->convert($liftSet->weight, $loggedUnit, $preferredUnit);
                    $estimated1RM = $this->oneRepMaxCalculatorService->calculateOneRepMax($weightInPreferredUnit, $liftSet->reps);
                    if ($estimated1RM !== null) {
                        $allEstimated1RMs->push($estimated1RM);
                    }
                }
            }
        }

        $current1RM = null;
        if ($allEstimated1RMs->isNotEmpty()) {
            $current1RM = $allEstimated1RMs->max();
        }

        if ($current1RM !== null) {
            $predictedWeight = $this->oneRepMaxCalculatorService->getWeightFromOneRepMax($current1RM, $targetReps);
            $finalPredictedWeight = $predictedWeight;
            
            $resolution = $unitResolver->getWeightIncrement($user);
            
            if ($hasRecentHigherOrEqualReps) {
                $finalPredictedWeight += $resolution;
            }
            return ceil($finalPredictedWeight / $resolution) * $resolution;
        } else {
            return false;
        }
    }

    /**
     * Whether the exercise takes a weight suggestion: it has a row, soft-deleted or not, and its log type
     * is not a bodyweight one. A bodyweight exercise gets none, as it has no recent logs to suggest from.
     */
    private function suggestsFor(int $exerciseId): bool
    {
        $exercise = Exercise::withTrashed()->find($exerciseId);

        return $exercise !== null
            && ! in_array($exercise->log_type, LogTypeTable::logTypesFor('bodyweight'), true);
    }

    private function findClosestLiftLog(int $userId, int $exerciseId, Collection $recentLiftLogs = null): ?LiftLog
    {
        $defaultReps = config('training.defaults.reps', 10);
        $defaultSets = config('training.defaults.sets', 3);
        $highRepThreshold = config('training.defaults.high_rep_threshold', 20);

        if ($recentLiftLogs === null) {
            $recentLiftLogs = LiftLog::where('user_id', $userId)
                ->where('exercise_id', $exerciseId)
                ->where('logged_at', '>=', Carbon::now()->subWeeks(self::LOOKBACK_WEEKS))
                ->get();
        }

        if ($recentLiftLogs->isEmpty()) {
            return null;
        }

        $bestLog = null;
        $maxScore = -PHP_INT_MAX;

        foreach ($recentLiftLogs as $log) {
            if ($log->display_reps > $highRepThreshold) {
                continue;
            }

            $repsScore = $log->display_reps;
            $setsDistance = abs($log->display_rounds - $defaultSets);
            $totalScore = $repsScore - $setsDistance;

            if ($totalScore > $maxScore) {
                $maxScore = $totalScore;
                $bestLog = $log;
            } elseif ($totalScore === $maxScore) {
                if ($log->logged_at > $bestLog->logged_at) {
                    $bestLog = $log;
                }
            }
        }

        return $bestLog;
    }
}