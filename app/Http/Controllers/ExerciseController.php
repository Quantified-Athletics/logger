<?php

namespace App\Http\Controllers;

use App\Actions\Exercises\CreateExerciseAction;
use App\Actions\Exercises\UpdateExerciseAction;
use App\Actions\Exercises\UpdateGymExerciseAction;
use App\Actions\Exercises\UpdateStandardExerciseAction;
use App\Http\Requests\UpdateGymExerciseRequest;
use App\Http\Requests\UpdateStandardExerciseRequest;
use App\Http\Requests\PromoteExerciseRequest;
use App\Actions\Exercises\PromoteExerciseToStandardAction;
use App\Actions\Exercises\PromoteGymExerciseToStandardAction;
use App\Actions\Exercises\MergeGymEditIntoStandardAction;
use App\Actions\Exercises\MergeExerciseAction;
use App\Actions\Exercises\MergeGymExerciseIntoStandardAction;
use App\Http\Requests\MergeGymExerciseRequest;
use App\ExerciseLibrary\GymExerciseListService;
use App\Models\Exercise;
use App\Models\User;
use App\Services\ExerciseService;
use App\Services\ExerciseMergeService;
use App\Services\ChartService;
use App\Services\ExercisePRService;
use App\Services\ComponentBuilder;
use App\Services\ExerciseFormService;
use App\Services\ExerciseListEntriesService;
use App\Services\ExercisePageService;
use App\Services\FabService;
use App\Presenters\LiftLogTablePresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

class ExerciseController extends Controller
{
    use AuthorizesRequests;

    /**
     * Why Unpromote and Delete refuse a standard exercise: the library has no op that takes a record out.
     */
    private const STANDARD_EXERCISE_REFUSAL = 'A standard exercise is changed through the library: edit it, or merge it into another standard exercise.';

    public function __construct(
        private ExerciseService $exerciseService,
        private ExerciseMergeService $exerciseMergeService,
        private ChartService $chartService,
        private LiftLogTablePresenter $liftLogTablePresenter,
        private ExercisePRService $exercisePRService,
        private CreateExerciseAction $createExerciseAction,
        private UpdateExerciseAction $updateExerciseAction,
        private MergeExerciseAction $mergeExerciseAction,
        private ExerciseFormService $exerciseFormService,
        private ExercisePageService $exercisePageService,
        private FabService $fabService
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(ExerciseListEntriesService $exerciseListEntriesService)
    {
        // Only admins can access the exercise index
        $this->authorize('viewAny', Exercise::class);
        
        $userId = Auth::id();
        
        // Build components array
        $components = [
            \App\Services\ComponentBuilder::title(
                'Exercises',
                'Select an exercise to edit its details, or create a new one.'
            )->build(),
        ];
        
        // Add success/error messages if present
        if ($sessionMessages = \App\Services\ComponentBuilder::messagesFromSession()) {
            $components[] = $sessionMessages;
        }
        
        // Add Exercise button
        $components[] = \App\Services\ComponentBuilder::button('Add Exercise')
            ->asLink(route('exercises.create'))
            ->build();

        if (Auth::user()->can('viewGymExercises', Exercise::class)) {
            $components[] = \App\Services\ComponentBuilder::button('Gym Exercises')
                ->asLink(route('exercises.gym'))
                ->build();
        }
        
        // Generate exercise selection list
        $exercises = Exercise::availableToUser($userId)
            ->with([
                'aliases' => function ($query) use ($userId) {
                    $query->where('user_id', $userId);
                },
                'user', // Load user relationship for ownership display
                'gym',
            ])
            ->orderBy('name', 'asc')
            ->get();

        // Apply aliases to exercises
        $aliasService = app(\App\Services\ExerciseAliasService::class);
        $user = Auth::user();
        $exercises = $aliasService->applyAliasesToExercises($exercises, $user);
        
        if ($exercises->isEmpty()) {
            $components[] = \App\Services\ComponentBuilder::messages()
                ->info('No exercises found. Add one to get started!')
                ->build();
        } else {
            $listBuilder = \App\Services\ComponentBuilder::itemList()
                ->filterPlaceholder('Search exercises...')
                ->noResultsMessage('No exercises found. Create one to get started!')
                ->initialState('expanded')
                ->showCancelButton(false)
                ->restrictHeight(false);
            
            foreach ($exerciseListEntriesService->entries($exercises, $user) as $entry) {
                $listBuilder->item(
                    (string) $entry['exercise']->id,
                    $entry['name'],
                    route('exercises.edit', $entry['exercise']),
                    $entry['label'],
                    'exercise-history'
                );
            }
            
            $components[] = $listBuilder->build();
        }

        // Add FAB
        $components[] = $this->fabService->createConnectionFab(Auth::user());

        $data = ['components' => $components];
        
        return view('mobile-entry.flexible', compact('data'));
    }

    /**
     * Every gym's exercises, for a library editor to take into the standard library (#100): one row per
     * gym exercise that isn't soft-deleted, retired ones included, by gym, then name.
     */
    public function gymExercises(GymExerciseListService $gymExerciseListService)
    {
        $this->authorize('viewGymExercises', Exercise::class);

        $components = [
            ComponentBuilder::title(
                'Gym Exercises',
                "Each gym's own exercises and its edits of standard exercises. Open one to take it into the standard library."
            )->build(),
        ];

        if ($sessionMessages = ComponentBuilder::messagesFromSession()) {
            $components[] = $sessionMessages;
        }

        $table = ComponentBuilder::table()->emptyMessage('No gym has an exercise of its own.');

        foreach ($gymExerciseListService->entries() as $entry) {
            $logCount = $entry['logCount'];
            $row = $table->row(
                $entry['exercise']->id,
                $entry['name'],
                "{$entry['gym']} · {$entry['exercise']->canonical_name}",
                $logCount === 1 ? '1 lift log' : "{$logCount} lift logs",
            )
                ->badge($entry['isEdit'] ? 'Edit' : 'Gym-only', $entry['isEdit'] ? 'info' : 'success')
                ->clickable(route('exercises.edit', $entry['exercise']));

            if ($entry['retired']) {
                $row->badge('Retired', 'warning');
            }

            $row->add();
        }

        $components[] = $table->build();

        return view('mobile-entry.flexible', ['data' => ['components' => $components]]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $exercise = new Exercise();
        $user = Auth::user();
        
        $components = [
            \App\Services\ComponentBuilder::title('Create Exercise')->build(),
        ];

        // Add session messages if any
        if ($sessionMessages = \App\Services\ComponentBuilder::messagesFromSession()) {
            $components[] = $sessionMessages;
        }

        // Add form component
        $components[] = $this->exerciseFormService->generateExerciseForm(
            $exercise,
            $user,
            route('exercises.store'),
            'POST'
        );

        return view('mobile-entry.flexible', [
            'data' => [
                'components' => $components,
            ]
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $exercise = $this->createExerciseAction->execute($request, Auth::user());
        
        return redirect()->route('exercises.index')->with('success', 'Exercise created successfully.');
    }

    /**
     * Display the specified resource.
     */
    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Exercise $exercise)
    {
        $this->authorize('edit', $exercise);
        $user = Auth::user();
        
        $components = [
            \App\Services\ComponentBuilder::title(
                $exercise->isGymOwned() ? 'Edit Exercise · '.$exercise->gym->name : 'Edit Exercise'
            )->build(),
        ];

        // Add session messages if any
        if ($sessionMessages = \App\Services\ComponentBuilder::messagesFromSession()) {
            $components[] = $sessionMessages;
        }

        // A gym's exercise has no Delete: an editor takes it into the standard library (#100) or merges a
        // gym-only one into another standard exercise (#102)
        $components[] = $this->buildExerciseUsageSummary($exercise);
        if (! $exercise->isGymOwned()) {
            $components[] = $this->buildExerciseQuickActions($exercise, $user);
        } elseif ($gymQuickActions = $this->buildGymExerciseQuickActions($exercise, $user)) {
            $components[] = $gymQuickActions;
        }

        // Add form component
        $components[] = $this->exerciseFormService->generateExerciseForm(
            $exercise,
            $user,
            route('exercises.update', $exercise),
            'PUT'
        );

        return view('mobile-entry.flexible', [
            'data' => [
                'components' => $components,
            ]
        ]);
    }

    /**
     * Build simple exercise usage summary with two cards
     */
    private function buildExerciseUsageSummary(Exercise $exercise): array
    {
        // Get basic statistics
        $totalLogs = $exercise->liftLogs()->count();
        $userCount = $exercise->liftLogs()->distinct('user_id')->count('user_id');

        // Get user names
        $users = $exercise->liftLogs()
            ->with('user:id,name')
            ->get()
            ->pluck('user.name')
            ->unique()
            ->values();

        // Build summary component with two simple items
        $summaryBuilder = \App\Services\ComponentBuilder::summary();
        
        // Show usernames in label, count in value
        if ($userCount === 1) {
            $summaryBuilder->item("Users with Logs ({$users->first()})", '1');
        } elseif ($userCount > 1) {
            $userList = $users->take(3)->implode(', ');
            if ($userCount > 3) {
                $remaining = $userCount - 3;
                $userList .= ", +{$remaining} more";
            }
            $summaryBuilder->item("Users with Logs ({$userList})", number_format($userCount));
        } else {
            $summaryBuilder->item('Users with Logs', '0');
        }
        
        $summaryBuilder->item('Total Lift Logs', number_format($totalLogs));

        return $summaryBuilder->build();
    }

    /**
     * Build quick actions component for exercise edit page
     */
    private function buildExerciseQuickActions(Exercise $exercise, User $currentUser): array
    {
        $quickActions = \App\Services\ComponentBuilder::quickActions('Quick Actions');

        // Admin actions
        if ($currentUser->hasRole('Admin')) {
            if (!$exercise->isGlobal()) {
                if ($currentUser->can('promoteToGlobal', $exercise)) {
                    $quickActions->formAction(
                        'fa-globe',
                        route('exercises.promote', $exercise),
                        'POST',
                        [],
                        'Promote',
                        'btn-success',
                        'Are you sure you want to add this exercise to the standard library?',
                        textFields: ['reason' => 'Reason for adding it to the standard library'],
                    );
                }
            }

            // Merge action if eligible
            if ($this->isExerciseMergeEligible($exercise)) {
                $quickActions->linkAction(
                    'fa-code-branch',
                    route('exercises.show-merge', $exercise),
                    'Merge',
                    'btn-info'
                );
            }
        }

        // Delete action - always show but disable if not allowed
        $canDelete = !$exercise->isGlobal() && $exercise->canBeDeletedBy($currentUser);
        $disabledReason = $canDelete ? '' : $this->getDeleteDisabledReason($exercise, $currentUser);
        
        $quickActions->formAction(
            'fa-trash',
            route('exercises.destroy', $exercise),
            'DELETE',
            [],
            'Delete',
            'btn-danger',
            'Are you sure you want to delete this exercise?',
            !$canDelete,
            $disabledReason
        );

        return $quickActions->build();
    }

    /**
     * The Quick Actions on a gym exercise's edit page, for a library editor. "Merge into standard" on a
     * gym's edit of a standard exercise, "Add to standard library" on a gym-only one with a name, naming the
     * log type it will get (#100); both post to `exercises.promote` with a reason. A gym-only exercise also
     * links to the merge page, "Merge into another exercise" (#102). Null when there is none to offer.
     */
    private function buildGymExerciseQuickActions(Exercise $exercise, User $user): ?array
    {
        $quickActions = ComponentBuilder::quickActions('Quick Actions');
        $hasAction = false;

        if ($user->can('promoteToGlobal', $exercise)) {
            $standard = app(MergeGymEditIntoStandardAction::class)->standardExerciseFor($exercise);
            $text = null;
            $confirm = null;

            if ($standard !== null) {
                $text = 'Merge into standard';
                $confirm = "Merge this gym's edit into the standard exercise '{$standard->name}'? Every value the gym set replaces the standard one, and its lift logs move to the standard exercise.";
            } elseif ($exercise->name !== null) {
                $logType = app(PromoteGymExerciseToStandardAction::class)->logTypeAsStandard($exercise);
                $text = 'Add to standard library';
                $confirm = "Add this exercise to the standard library? It will be logged as {$logType}.";
            }

            if ($text !== null) {
                $quickActions->formAction(
                    'fa-globe',
                    route('exercises.promote', $exercise),
                    'POST',
                    [],
                    $text,
                    'btn-success',
                    $confirm,
                    textFields: ['reason' => 'Reason for adding it to the standard library'],
                );
                $hasAction = true;
            }
        }

        if ($user->can('merge', $exercise)) {
            $quickActions->linkAction(
                'fa-code-branch',
                route('exercises.show-merge', $exercise),
                'Merge into another exercise',
                'btn-info'
            );
            $hasAction = true;
        }

        return $hasAction ? $quickActions->build() : null;
    }

    /**
     * Get the reason why delete is disabled for this exercise
     */
    private function getDeleteDisabledReason(Exercise $exercise, User $currentUser): string
    {
        if ($exercise->isGlobal()) {
            return self::STANDARD_EXERCISE_REFUSAL;
        }

        // Check if user has permission to delete
        if (!$currentUser->can('delete', $exercise)) {
            return 'You can only delete your own exercises';
        }
        
        // Check if exercise has lift logs
        if ($exercise->liftLogs()->exists()) {
            $logCount = $exercise->liftLogs()->count();
            $logText = $logCount === 1 ? 'lift log' : 'lift logs';
            return "Cannot delete: exercise has {$logCount} associated {$logText}";
        }
        
        return 'Cannot delete this exercise';
    }

    /**
     * Check if exercise is eligible for merge (simplified version of index logic)
     */
    private function isExerciseMergeEligible(Exercise $exercise): bool
    {
        // Only user exercises can be merged
        if ($exercise->isGlobal()) {
            return false;
        }

        // Check if there are compatible global exercises for merging
        $globalExercises = Exercise::onlyGlobal()->get();
        
        foreach ($globalExercises as $global) {
            if ($exercise->isCompatibleForMerge($global)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(
        Request $request,
        Exercise $exercise,
        UpdateStandardExerciseAction $updateStandardExerciseAction,
        UpdateGymExerciseAction $updateGymExerciseAction,
    ) {
        $this->authorize('update', $exercise);

        if ($exercise->isGymOwned()) {
            $updateGymExerciseAction->execute($exercise, app(UpdateGymExerciseRequest::class)->validated(), Auth::user());
        } elseif ($exercise->isGlobal()) {
            $validated = app(UpdateStandardExerciseRequest::class)->validated();
            $updateStandardExerciseAction->execute($exercise, $validated, Auth::user());
        } else {
            $this->updateExerciseAction->execute($request, $exercise, Auth::user());
        }

        return redirect()->route('exercises.edit', $exercise)->with('success', 'Exercise updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Exercise $exercise)
    {
        $this->authorize('delete', $exercise);

        if ($exercise->isGlobal()) {
            return back()->withErrors(['library' => self::STANDARD_EXERCISE_REFUSAL]);
        }

        if ($exercise->liftLogs()->exists()) {
            return back()->withErrors(['error' => 'Cannot delete exercise: it has associated lift logs.']);
        }
        
        $exercise->delete();
        
        return redirect()->route('exercises.index')->with('success', 'Exercise deleted successfully.');
    }

    /**
     * Take an athlete's or a gym's exercise into the standard library, through its change history (#100).
     * A gym's edit of a standard exercise is merged into it; a gym-only exercise is promoted in place, and
     * the message names the athletes' copies left as they are.
     */
    public function promote(
        PromoteExerciseRequest $request,
        Exercise $exercise,
        PromoteExerciseToStandardAction $promoteExerciseToStandardAction,
        PromoteGymExerciseToStandardAction $promoteGymExerciseToStandardAction,
        MergeGymEditIntoStandardAction $mergeGymEditIntoStandardAction,
    ) {
        $reason = $request->validated()['reason'];

        if ($exercise->isGymOwned() && $mergeGymEditIntoStandardAction->standardExerciseFor($exercise) !== null) {
            $standard = $mergeGymEditIntoStandardAction->execute($exercise, $reason, Auth::user());

            return redirect()->route('exercises.edit', $standard)
                ->with('success', "The gym's edit was merged into the standard exercise '{$standard->name}'.");
        }

        if ($exercise->isGymOwned()) {
            $standard = $promoteGymExerciseToStandardAction->execute($exercise, $reason, Auth::user());

            return redirect()->route('exercises.edit', $standard)
                ->with('success', $this->gymPromotionMessage($standard, $promoteGymExerciseToStandardAction->copiesLeftAsTheyAre($standard), $promoteGymExerciseToStandardAction->foldedCopyCount()));
        }

        $promoteExerciseToStandardAction->execute($exercise, $reason, Auth::user());

        return redirect()->route('exercises.edit', $exercise)
            ->with('success', "Exercise '{$exercise->name}' promoted to global status successfully.");
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Exercise>  $copiesLeft
     */
    private function gymPromotionMessage(Exercise $standard, \Illuminate\Support\Collection $copiesLeft, int $foldedCopyCount): string
    {
        $message = "Exercise '{$standard->name}' added to the standard library.".$this->foldedCopiesSentence($foldedCopyCount);

        if ($copiesLeft->isEmpty()) {
            return $message;
        }

        return "{$message} These athletes' own copies have a log type it can't take and were left as they are: {$this->copiesList($copiesLeft)}.";
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Exercise>  $copiesLeft
     */
    private function gymMergeMessage(Exercise $gymExercise, Exercise $target, \Illuminate\Support\Collection $copiesLeft, int $foldedCopyCount): string
    {
        $message = "The gym exercise '".($gymExercise->name ?? $gymExercise->canonical_name)."' was merged into '{$target->name}'.".$this->foldedCopiesSentence($foldedCopyCount);

        if ($copiesLeft->isEmpty()) {
            return $message;
        }

        return "{$message} These athletes' own copies have a log type it can't take and were left as they are: {$this->copiesList($copiesLeft)}.";
    }

    /**
     * The count of athletes' own copies a gym promote or merge folded in (#110), none when it folded none.
     */
    private function foldedCopiesSentence(int $foldedCopyCount): string
    {
        return $foldedCopyCount > 0 ? " Athletes' own copies folded in: {$foldedCopyCount}." : '';
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Exercise>  $copies
     */
    private function copiesList(\Illuminate\Support\Collection $copies): string
    {
        return $copies
            ->map(fn (Exercise $copy): string => ($copy->user?->name ?? "user #{$copy->user_id}")." ({$copy->log_type})")
            ->implode(', ');
    }

    /**
     * Refuse to turn a standard exercise back into a user's: the library has no op that takes a record
     * out, so a standard exercise is changed only through it.
     */
    public function unpromote(Exercise $exercise)
    {
        $this->authorize('unpromoteToUser', $exercise);

        return back()->withErrors(['library' => self::STANDARD_EXERCISE_REFUSAL]);
    }

    public function showLogs(Request $request, Exercise $exercise)
    {
        // Only allow viewing logs for exercises available to the user
        $availableExercise = Exercise::availableToUser()->find($exercise->id);
        if (!$availableExercise) {
            abort(403, 'Unauthorized action.');
        }
        
        $components = $this->exercisePageService->generatePage(
            $exercise,
            Auth::id(),
            'history', // Default to history tab for exercises/{id}/logs
            $request->query('from'),
            $request->query('date'),
            [] // No redirect params for this context
        );
        
        return view('mobile-entry.flexible', ['data' => ['components' => $components]]);
    }

    /**
     * Show the merge target selection page.
     */
    public function showMerge(Exercise $exercise, MergeGymExerciseIntoStandardAction $mergeGymExerciseIntoStandardAction)
    {
        $this->authorize('merge', $exercise);

        if ($exercise->isGymOwned()) {
            return $this->showGymMerge($exercise, $mergeGymExerciseIntoStandardAction);
        }

        // Check if exercise can be merged
        if (!$this->exerciseMergeService->canBeMerged($exercise)) {
            return back()->withErrors(['error' => "Exercise '{$exercise->name}' cannot be merged. It must be a user exercise with compatible global targets available."]);
        }

        // Get potential target exercises
        $potentialTargets = $this->exerciseMergeService->getPotentialTargets($exercise);
        
        // Get merge statistics for the source exercise
        $sourceStats = $this->exerciseMergeService->getMergeStatistics($exercise);
        
        // Get statistics and compatibility info for each target
        $targetsWithInfo = $potentialTargets->map(function ($target) use ($exercise) {
            $stats = $this->exerciseMergeService->getMergeStatistics($target);
            $compatibility = $this->exerciseMergeService->validateMergeCompatibility($exercise, $target);
            
            return [
                'exercise' => $target,
                'stats' => $stats,
                'compatibility' => $compatibility
            ];
        });

        return view('exercises.merge', compact('exercise', 'sourceStats', 'targetsWithInfo'));
    }

    /**
     * The merge page for a gym-only exercise (#102): every live standard exercise, likely match first, and
     * a reason field. No compatibility rule applies, so each target can be merged into.
     */
    private function showGymMerge(Exercise $exercise, MergeGymExerciseIntoStandardAction $mergeGymExerciseIntoStandardAction)
    {
        $exercise->loadMissing('gym');
        $targets = $mergeGymExerciseIntoStandardAction->targetsFor($exercise);
        $sourceStats = $this->exerciseMergeService->getMergeStatistics($exercise);
        $statistics = $this->exerciseMergeService->getMergeStatisticsForMany($targets);

        $targetsWithInfo = $targets->map(fn (Exercise $target): array => [
            'exercise' => $target,
            'stats' => $statistics[$target->id],
            'compatibility' => ['errors' => [], 'warnings' => [], 'can_merge' => true],
        ]);

        return view('exercises.merge', compact('exercise', 'sourceStats', 'targetsWithInfo'));
    }

    /**
     * Execute the merge operation.
     */
    public function merge(Request $request, Exercise $exercise, MergeGymExerciseIntoStandardAction $mergeGymExerciseIntoStandardAction)
    {
        $this->authorize('merge', $exercise);

        if ($exercise->isGymOwned()) {
            $validated = app(MergeGymExerciseRequest::class)->validated();
            $target = Exercise::findOrFail($validated['target_exercise_id']);
            $copiesLeft = $mergeGymExerciseIntoStandardAction->execute($exercise, $target, $validated['reason'], Auth::user());

            return redirect()->route('exercises.edit', $target)
                ->with('success', $this->gymMergeMessage($exercise, $target, $copiesLeft, $mergeGymExerciseIntoStandardAction->foldedCopyCount()));
        }

        try {
            $result = $this->mergeExerciseAction->execute($request, $exercise, Auth::user());
            
            return redirect()->route('exercises.index')
                ->with('success', $result['successMessage']);
                
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            return back()->withErrors(['error' => 'Merge failed: ' . $e->getMessage()]);
        }
    }
}
