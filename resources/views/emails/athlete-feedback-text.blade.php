@php($listKeys = ['liked', 'disliked', 'personalized'])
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
@if ($section->key === 'comment')
{!! '> '.str_replace("\n", "\n> ", $line) !!}
@elseif (in_array($section->key, $listKeys, true))
{!! '- '.$line !!}
@else
{!! $line !!}
@endif
@endforeach

@endif
@endforeach
