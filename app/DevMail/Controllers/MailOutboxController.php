<?php

namespace App\DevMail\Controllers;

use App\DevMail\CapturedMailPreviewer;
use App\DevMail\FeedbackEmailPreviewer;
use App\DevMail\Models\QueuedJob;
use App\DevMail\QueuedMailReader;
use App\Http\Controllers\Controller;
use App\MailGuard\Models\CapturedMail;
use App\Sync\Models\AthleteFeedback;
use Illuminate\View\View;

/**
 * The mail outbox (#186, O1–O5; #189, G4): the emails the mail gate held back, pending mail jobs and the latest
 * feedback rows, each shown as the email it is or would be. Registered only where mail is blocked (`routes/dev-mail.php`);
 * it reads and renders, and never sends or touches a job or a kept email.
 */
class MailOutboxController extends Controller
{
    private const FEEDBACK_ROWS = 25;

    public function index(QueuedMailReader $reader): View
    {
        return view('dev-mail.index', [
            'captured' => CapturedMail::query()
                ->select(['id', 'subject', 'to_addresses', 'mailer', 'created_at'])
                ->latest('id')
                ->get(),
            'entries' => $reader->pending(),
            'feedbackRows' => AthleteFeedback::query()
                ->with('user')
                ->latest('updated_at')
                ->latest('id')
                ->limit(self::FEEDBACK_ROWS)
                ->get(),
        ]);
    }

    public function showCaptured(CapturedMail $captured, CapturedMailPreviewer $previewer): View
    {
        return view('dev-mail.show', [
            'title' => "Held-back email #{$captured->id}",
            'entry' => null,
            'captured' => $captured,
            'preview' => $previewer->preview($captured),
        ]);
    }

    public function showJob(int $job, QueuedMailReader $reader): View
    {
        $entry = $reader->read(QueuedJob::query()->findOrFail($job));
        abort_if($entry === null, 404);

        return view('dev-mail.show', [
            'title' => "Queued job #{$job}",
            'entry' => $entry,
            'preview' => $entry->preview,
        ]);
    }

    public function showFeedback(AthleteFeedback $feedback, FeedbackEmailPreviewer $previewer): View
    {
        $feedback->loadMissing('user');

        return view('dev-mail.show', [
            'title' => "Feedback #{$feedback->id}, as it would be emailed now",
            'entry' => null,
            'preview' => $previewer->preview($feedback),
        ]);
    }
}
