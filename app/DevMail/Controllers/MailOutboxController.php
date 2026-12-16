<?php

namespace App\DevMail\Controllers;

use App\DevMail\FeedbackEmailPreviewer;
use App\DevMail\Models\QueuedJob;
use App\DevMail\QueuedMailReader;
use App\Http\Controllers\Controller;
use App\Sync\Models\AthleteFeedback;
use Illuminate\View\View;

/**
 * The local mail outbox (#186, O1–O5): pending mail jobs and the latest feedback rows, each shown as the email it
 * would send. Registered only in `local`; it reads and renders, and never sends or touches a job.
 */
class MailOutboxController extends Controller
{
    private const FEEDBACK_ROWS = 25;

    public function index(QueuedMailReader $reader): View
    {
        return view('dev-mail.index', [
            'entries' => $reader->pending(),
            'feedbackRows' => AthleteFeedback::query()
                ->with('user')
                ->latest('updated_at')
                ->latest('id')
                ->limit(self::FEEDBACK_ROWS)
                ->get(),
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
