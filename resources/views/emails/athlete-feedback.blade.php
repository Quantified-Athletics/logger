<!DOCTYPE html>
<html>
<body style="font-family: sans-serif; color: #111;">
@foreach ($sections as $section)
    @if ($section->key === 'raw')
        <hr>
        <h3>{{ $section->heading }}</h3>
        <pre style="font-family: monospace; font-size: 12px; white-space: pre-wrap;">{!! $section->html !!}</pre>
    @elseif ($section->key === 'comment')
        <blockquote style="margin: 0 0 16px; padding-left: 12px; border-left: 3px solid #ccc; white-space: pre-wrap;">{{ $section->lines[0] }}</blockquote>
    @else
        @if ($section->heading !== null)
            <h3>{{ $section->heading }}</h3>
        @endif
        @foreach ($section->lines as $line)
            <div>{{ $line }}</div>
        @endforeach
    @endif
@endforeach
</body>
</html>
