@if ($replyAbove !== null)
{!! $replyAbove !!}

@endif
{!! $author !!} commented on "{!! $title !!}":

{!! $body !!}

See the trip: {!! $url !!}
@if ($replyAbove !== null)
You can answer by replying to this email. Everyone on the trip sees your answer.
@endif

Stop emails about comments on this trip: {!! $stopUrl !!}
