<?php

use App\DevMail\Controllers\MailOutboxController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Local mail outbox (#186, O1)
|--------------------------------------------------------------------------
|
| Lets the owner read queued and would-be emails on their own machine without
| sending them. Registered only in the `local` environment: anywhere else
| `/dev/mail` doesn't exist and answers 404.
|
*/

if (! app()->environment('local')) {
    return;
}

Route::prefix('dev/mail')->name('dev-mail.')->group(function (): void {
    Route::get('/', [MailOutboxController::class, 'index'])->name('index');
    Route::get('jobs/{job}', [MailOutboxController::class, 'showJob'])->whereNumber('job')->name('job');
    Route::get('feedback/{feedback}', [MailOutboxController::class, 'showFeedback'])->whereNumber('feedback')->name('feedback');
});
