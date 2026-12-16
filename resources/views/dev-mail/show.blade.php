@extends('dev-mail.layout')

@section('title', $title)

@section('content')
<p><a href="{{ route('dev-mail.index') }}">← Outbox</a></p>
<h1>{{ $title }}</h1>
<p class="hint">Rendered here, never sent.</p>

@if ($entry !== null)
    @if (! $entry->readable)
        <p><span class="badge badge-bad">unreadable</span> {{ $entry->note }}</p>
    @elseif ($entry->note !== null)
        <p><span class="badge">{{ $entry->note }}</span></p>
    @endif
    @if ($entry->availableAt !== null)
        <p>Due {{ $entry->availableAt->format('Y-m-d H:i:s') }}</p>
    @endif
@endif

@if ($preview !== null)
<dl>
    <dt>From</dt><dd>{{ implode(', ', $preview->from) }}</dd>
    <dt>Reply-To</dt><dd>{{ $preview->replyTo !== [] ? implode(', ', $preview->replyTo) : '(none)' }}</dd>
    <dt>To</dt><dd>{{ $preview->to !== [] ? implode(', ', $preview->to) : '(no recipient: the email is off or has no address)' }}</dd>
    <dt>Subject</dt><dd>{{ $preview->subject }}</dd>
</dl>

@isset($captured)
<dl>
    <dt>Cc</dt><dd>{{ implode(', ', \App\DevMail\CapturedMailPreviewer::displayAddresses($captured->cc_addresses)) ?: '(none)' }}</dd>
    <dt>Bcc</dt><dd>{{ implode(', ', \App\DevMail\CapturedMailPreviewer::displayAddresses($captured->bcc_addresses)) ?: '(none)' }}</dd>
    <dt>Attachments</dt><dd>{{ $captured->attachment_names !== [] && $captured->attachment_names !== null ? implode(', ', $captured->attachment_names).' (not kept)' : '(none)' }}</dd>
    <dt>Mailer</dt><dd>{{ $captured->mailer ?? '(default)' }}</dd>
    <dt>Held back by</dt><dd>{{ $captured->base_path }} ({{ $captured->environment }})</dd>
    <dt>When</dt><dd>{{ $captured->created_at?->format('Y-m-d H:i:s') }}</dd>
</dl>
@endisset

<div class="tabs">
    <input type="radio" name="part" id="tab-html" checked><label for="tab-html">HTML</label>
    <input type="radio" name="part" id="tab-text"><label for="tab-text">Text</label>
    @if ($preview->rawJson !== null)
    <input type="radio" name="part" id="tab-raw"><label for="tab-raw">Raw data</label>
    @endif
    <div class="panel" id="panel-html"><iframe sandbox="" srcdoc="{{ $preview->html }}" title="HTML part"></iframe></div>
    <div class="panel" id="panel-text"><pre>{{ $preview->text ?? '(no plain-text part)' }}</pre></div>
    @if ($preview->rawJson !== null)
    <div class="panel" id="panel-raw"><pre>{{ $preview->rawJson }}</pre></div>
    @endif
</div>
@endif
@endsection
