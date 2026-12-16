@foreach ($sections as $section)
@if ($section->key === 'raw')
----------------------------------------
{!! $section->heading !!}

{!! $section->lines[0] !!}
@else
@if ($section->heading !== null)
{!! $section->heading !!}
@endif
@foreach ($section->lines as $line)
{!! $section->key === 'comment' ? '> '.str_replace("\n", "\n> ", $line) : $line !!}
@endforeach

@endif
@endforeach
