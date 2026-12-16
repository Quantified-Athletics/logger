<?php

use App\DevMail\Controllers\MailOutboxController;
use App\DevMail\Middleware\AllowMailOutboxAccess;
use App\MailGuard\MailGate;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mail outbox (#186, O1; #189, G5)
|--------------------------------------------------------------------------
|
| Lets the owner read held-back, queued and would-be emails without sending
| them. Registered wherever the mail gate blocks mail: any machine that isn't
| the production site, whatever the environment file says. On the production
| site `/dev/mail` doesn't exist and answers 404. Open under `local`;
| elsewhere a signed-in admin only, 404 for anyone else. The middleware asks
| the gate again on every request, so a route cache built elsewhere can't
| open it.
|
*/

if (app(MailGate::class)->mayLeave()) {
    return;
}

Route::prefix('dev/mail')->name('dev-mail.')->middleware(AllowMailOutboxAccess::class)->group(function (): void {
    Route::get('/', [MailOutboxController::class, 'index'])->name('index');
    Route::get('captured/{captured}', [MailOutboxController::class, 'showCaptured'])->whereNumber('captured')->name('captured');
    Route::get('jobs/{job}', [MailOutboxController::class, 'showJob'])->whereNumber('job')->name('job');
    Route::get('feedback/{feedback}', [MailOutboxController::class, 'showFeedback'])->whereNumber('feedback')->name('feedback');
});
