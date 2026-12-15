<?php

use App\Sync\Controllers\AthleteFeedbackController;
use App\Sync\Controllers\AthletePublicationFeedController;
use App\Sync\Controllers\AthleteQueueController;
use App\Sync\Controllers\AuthController;
use App\Sync\Controllers\BlueprintController;
use App\Sync\Controllers\ChangesController;
use App\Sync\Controllers\CoachProgramController;
use App\Sync\Controllers\ExerciseLibraryController;
use App\Sync\Controllers\LogController;
use App\Sync\Controllers\PreferencesController;
use App\Sync\Controllers\PrismAthletePublicationController;
use App\Sync\Controllers\PrismChangesController;
use App\Sync\Controllers\PrismCoachPublicationController;
use App\Sync\Controllers\PrismCommentController;
use App\Sync\Controllers\PrismDisplayChangesController;
use App\Sync\Controllers\PrismExerciseController;
use App\Sync\Controllers\PrismExerciseLimitsController;
use App\Sync\Controllers\PrismInterferenceDismissalController;
use App\Sync\Controllers\PrismPreferencesController;
use App\Sync\Controllers\PrismProgramController;
use App\Sync\Controllers\PrismProgramDestinationController;
use App\Sync\Controllers\RestoreController;
use App\Sync\Controllers\TrackProgramController;
use App\Sync\Controllers\WhoAmIController;
use App\Sync\Middleware\AddCapabilitiesHeader;
use App\Sync\Middleware\EnsureAthletePublicationsReadToken;
use App\Sync\Middleware\EnsureFullAccessToken;
use App\Sync\Middleware\EnsurePrismAccess;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/auth/google/redirect', [AuthController::class, 'googleRedirect']);
Route::get('/auth/google/callback', [AuthController::class, 'googleCallback']);
Route::post('/auth/apple', [AuthController::class, 'appleAuth']);
Route::post('/auth/check', [AuthController::class, 'checkEmail'])->middleware('throttle:email-check');
Route::post('/telemetry', [\App\Sync\Controllers\TelemetryController::class, 'store'])
    ->middleware(['device-id', 'throttle:telemetry', 'log-sync-request']);
// Athlete feedback on a day's track (#179): anonymous athletes too, keyed by device id. A token is read when sent.
Route::post('/feedback', [AthleteFeedbackController::class, 'store'])
    ->middleware(['device-id', 'throttle:feedback', 'log-sync-request']);
Route::get('/gyms/{gym}/track-programs', [TrackProgramController::class, 'index'])
    ->middleware(['device-id', 'throttle:track-programs']);
// A gym display (a TV) reads the gym's programs, cells and Momence destinations without sign-in (#172).
Route::get('/prism/{gym}/display/changes', [PrismDisplayChangesController::class, 'index'])
    ->middleware(['device-id', 'throttle:prism-display']);
// The standard library is public: Athlete pulls it signed out. A token, Relay's read token included, is ignored.
Route::get('/library', [ExerciseLibraryController::class, 'index'])
    ->middleware(['device-id', 'throttle:library']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::middleware(['auth:sanctum', EnsureFullAccessToken::class, AddCapabilitiesHeader::class, 'throttle:sync-per-user', 'throttle:sync-global', 'device-id', 'log-sync-request'])->group(function () {
    Route::post('/logs', [LogController::class, 'store']);
    Route::delete('/logs/{liftLog}', [LogController::class, 'destroy']);
    Route::post('/blueprint', [BlueprintController::class, 'store']);
    Route::post('/preferences', [PreferencesController::class, 'store']);
    Route::get('/restore', [RestoreController::class, 'index']);
    Route::get('/changes', [ChangesController::class, 'index']);
    Route::post('/library/ops', [ExerciseLibraryController::class, 'store']);
    Route::get('/me', [WhoAmIController::class, 'show']);
    Route::get('/coach-programs', [CoachProgramController::class, 'index']);
    Route::post('/exercises', [\App\Sync\Controllers\ExerciseController::class, 'store']);
    Route::post('/queue/sync', [AthleteQueueController::class, 'sync']);
    Route::get('/queue/changes', [AthleteQueueController::class, 'changes']);
    Route::delete('/queue/{id}', [AthleteQueueController::class, 'destroy']);
});

Route::middleware(['auth:sanctum', EnsureFullAccessToken::class, AddCapabilitiesHeader::class, 'throttle:sync-batch', 'device-id', 'log-sync-request'])->group(function () {
    Route::post('/logs/batch', [LogController::class, 'batch']);
});

// Prism (#150): every /prism/{gym}/… route carries EnsurePrismAccess at the level it needs, last in its
// list. Comments and the changes feed need `viewer`; every other write needs `editor`.
Route::middleware(['auth:sanctum', EnsureFullAccessToken::class, AddCapabilitiesHeader::class, 'throttle:prism-write', 'device-id', 'log-sync-request', EnsurePrismAccess::class.':editor'])->group(function () {
    Route::post('/prism/{gym}/programs/{program_uuid}', [PrismProgramController::class, 'storeProgram']);
    Route::post('/prism/{gym}/programs/{program_uuid}/cells', [PrismProgramController::class, 'storeCells']);
    Route::post('/prism/{gym}/programs/{program_uuid}/destinations', [PrismProgramDestinationController::class, 'store']);
    Route::post('/prism/{gym}/programs/{program_uuid}/athlete-publications', [PrismAthletePublicationController::class, 'store']);
    Route::post('/prism/{gym}/programs/{program_uuid}/coach-publications', [PrismCoachPublicationController::class, 'store']);
    Route::post('/prism/{gym}/programs/{program_uuid}/coach-publications/revoke', [PrismCoachPublicationController::class, 'revoke']);
    Route::post('/prism/{gym}/exercises', [PrismExerciseController::class, 'store']);
    Route::post('/prism/{gym}/exercises/{exerciseId}/promote', [PrismExerciseController::class, 'promote']);
    Route::post('/prism/{gym}/preferences', [PrismPreferencesController::class, 'store']);
    Route::post('/prism/{gym}/interference-dismissals', [PrismInterferenceDismissalController::class, 'store']);
    Route::post('/prism/{gym}/exercise-limits', [PrismExerciseLimitsController::class, 'store']);
});

Route::middleware(['auth:sanctum', EnsureFullAccessToken::class, AddCapabilitiesHeader::class, 'throttle:prism-write', 'device-id', 'log-sync-request', EnsurePrismAccess::class.':viewer'])->group(function () {
    Route::post('/prism/{gym}/programs/{program_uuid}/comments', [PrismCommentController::class, 'store']);
});

Route::middleware(['auth:sanctum', EnsureFullAccessToken::class, AddCapabilitiesHeader::class, 'throttle:prism-poll', 'device-id', 'log-sync-request', EnsurePrismAccess::class.':viewer'])->group(function () {
    Route::get('/prism/{gym}/changes', [PrismChangesController::class, 'index']);
});

Route::middleware(['auth:sanctum', EnsureAthletePublicationsReadToken::class, AddCapabilitiesHeader::class, 'throttle:prism-poll', 'log-sync-request'])->group(function () {
    Route::get('/athlete-publications', [AthletePublicationFeedController::class, 'index']);
});
