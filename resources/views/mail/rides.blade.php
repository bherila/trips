Your rides on "{!! $title !!}" changed:

@foreach ($changes as ['was' => $was, 'now' => $now])
{!! $now === null ? 'Cancelled, or without you' : ($was === null ? 'New' : 'Changed') !!}: {!! ($now ?? $was)['title'] !!}
@foreach ($now === null ? ['It was' => $was] : array_filter(['Now' => $now, 'Before' => $was]) as $label => $ride)
{!! $label !!}: {!! implode(', ', array_filter([$ride['when'].(($was['when'] ?? '') === ($now['when'] ?? '') && $was['offset'] !== $now['offset'] ? ' ('.$ride['offset'].')' : ''), $ride['places'], $ride['by']])) !!}. On it: {!! $ride['names'] !!}.
@endforeach

@endforeach
See the trip: {!! $url !!}

Stop emails about your rides on this trip: {!! $stopUrl !!}
