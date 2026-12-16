@extends('dev-mail.layout')

@section('title', 'Mail outbox')

@section('content')
<h1>Mail outbox</h1>
<p class="hint">This machine doesn't send mail. Nothing here sends, dispatches, deletes or releases a job.</p>

<h2>Captured</h2>
<p class="hint">Emails this machine held back instead of sending, newest first. Only the newest {{ \App\MailGuard\Models\CapturedMail::KEEP_NEWEST }} are kept.</p>
@if ($captured->isEmpty())
<p>No email was held back.</p>
@else
<table>
    <thead>
        <tr><th>Email</th><th>Subject</th><th>To</th><th>When</th><th>Mailer</th></tr>
    </thead>
    <tbody>
    @foreach ($captured as $mail)
        <tr>
            <td><a href="{{ route('dev-mail.captured', $mail->id) }}">#{{ $mail->id }}</a></td>
            <td>{{ $mail->subject }}</td>
            <td>{{ implode(', ', \App\DevMail\CapturedMailPreviewer::displayAddresses($mail->to_addresses)) }}</td>
            <td>{{ $mail->created_at?->format('Y-m-d H:i:s') }}</td>
            <td>{{ $mail->mailer ?? '—' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<h2>Queued mail</h2>
<p class="hint">Pending mail jobs in the database queue, newest first.</p>
@if ($entries === [])
<p>No mail is queued.</p>
@else
<table>
    <thead>
        <tr><th>Job</th><th>Subject</th><th>To</th><th>Due</th></tr>
    </thead>
    <tbody>
    @foreach ($entries as $entry)
        <tr>
            <td><a href="{{ route('dev-mail.job', $entry->jobId) }}">#{{ $entry->jobId }}</a></td>
            <td>
                @if (! $entry->readable)
                    <span class="badge badge-bad">unreadable</span>
                @elseif ($entry->preview !== null)
                    {{ $entry->preview->subject }}
                @endif
                @if ($entry->note !== null && $entry->readable)
                    <div><span class="badge">{{ $entry->note }}</span></div>
                @endif
            </td>
            <td>{{ $entry->preview !== null ? implode(', ', $entry->preview->to) : '' }}</td>
            <td>{{ $entry->availableAt?->format('Y-m-d H:i:s') }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<h2>Preview by feedback</h2>
<p class="hint">The latest feedback rows; each opens the email that row would produce now.</p>
@if ($feedbackRows->isEmpty())
<p>No feedback yet.</p>
@else
<table>
    <thead>
        <tr><th>Feedback</th><th>Date</th><th>Track</th><th>Athlete</th><th>Comment</th><th>Saved</th><th>Emailed</th></tr>
    </thead>
    <tbody>
    @foreach ($feedbackRows as $row)
        <tr>
            <td><a href="{{ route('dev-mail.feedback', $row->id) }}">#{{ $row->id }}</a></td>
            <td>{{ $row->date?->format('Y-m-d') }}</td>
            <td>{{ $row->track }}</td>
            <td>{{ \App\Sync\AthleteDisplayName::of($row->user?->name, $row->reported_name) }}</td>
            <td>{{ \Illuminate\Support\Str::limit((string) $row->comment, 60) }}</td>
            <td>{{ $row->updated_at?->format('Y-m-d H:i:s') }}</td>
            <td>{{ $row->emailed_at?->format('Y-m-d H:i:s') ?? '—' }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif
@endsection
