{{-- Where a ride could go, before or after a flight. --}}
@if ($slot['ride'])
  <button type="button" @class(['ride-slot', 'ride-slot-open' => $slot['open']]) data-action="ride" data-ride="{{ json_encode($slot['ride'], JSON_THROW_ON_ERROR) }}">
    <span>@if ($named)<span class="plan-who">{{ $slot['who'] }}: </span>@endif{{ $slot['text'] }}</span>
    @if ($slot['open'])<span aria-hidden="true">+</span>@else<x-pencil /><span class="sr-only">Change</span>@endif
  </button>
@else
  <div class="ride-slot ride-slot-open"><span>@if ($named)<span class="plan-who">{{ $slot['who'] }}: </span>@endif{{ $slot['text'] }}</span></div>
@endif
