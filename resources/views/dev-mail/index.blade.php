@extends('dev-mail.layout')

@section('title', 'Local mail outbox')

@section('content')
<h1>Local mail outbox</h1>
<p class="hint">Local only. Nothing here sends, dispatches, deletes or releases a job.</p>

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
