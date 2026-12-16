@php($listKeys = ['liked', 'disliked', 'personalized'])
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body style="margin: 0; padding: 16px; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; font-size: 15px; line-height: 1.45; color: #111827; background: #ffffff;">
<div style="max-width: 640px;">
@foreach ($sections as $section)
@if ($section->key === 'raw')
<hr style="margin: 24px 0 12px; border: 0; border-top: 1px solid #d1d5db;">
<h3 style="margin: 0 0 8px; font-size: 13px; color: #6b7280; text-transform: uppercase; letter-spacing: 0.04em;">{{ $section->heading }}</h3>
<pre style="margin: 0; padding: 12px; font-family: Menlo, Consolas, monospace; font-size: 12px; line-height: 1.4; white-space: pre-wrap; word-break: break-word; background: #f3f4f6; border-radius: 4px;">{!! $section->html !!}</pre>
@elseif ($section->key === 'comment')
<blockquote style="margin: 0 0 16px; padding: 4px 0 4px 12px; border-left: 3px solid #9ca3af; font-size: 16px; white-space: pre-wrap;">{{ $section->lines[0] }}</blockquote>
@else
<div style="margin: 0 0 14px;">
@if ($section->heading !== null)
<h3 style="margin: 0 0 4px; font-size: 14px; color: #374151;">{{ $section->heading }}</h3>
@endif
@if (in_array($section->key, $listKeys, true))
<ul style="margin: 0; padding-left: 20px;">
@foreach ($section->lines as $line)
<li>{{ $line }}</li>
@endforeach
</ul>
@else
@foreach ($section->lines as $line)
<div>{{ $line }}</div>
@endforeach
@endif
</div>
@endif
@endforeach
</div>
</body>
</html>
