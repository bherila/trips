@php($leg = \App\Domain\Plans\Leg::of($plan))
@php($status = \App\Domain\Plans\FlightStatus::url($plan))
@php($provider = \App\Domain\Trips\Transfer::route($plan['provider']) ?? $plan['provider'])
@php($facts = array_filter([$provider !== null && ! str_contains($plan['title'], $provider) ? $provider : null, $plan['confirmation'] ? 'Confirmation '.$plan['confirmation'] : null, $plan['price']]))
@if ($leg === null && $plan['when'] !== '')
  <div class="plan-when">{{ $plan['when'] }}</div>
@endif
<div class="font-medium break-words">{{ $plan['title'] }}</div>
@if ($leg !== null)
  @include('plans._leg')
@elseif ($plan['route'])
  <div class="plan-detail">{{ $plan['route'] }}</div>
@endif
@if ($facts !== [])
  <div class="plan-detail">{{ implode(' · ', $facts) }}</div>
@endif
@if ($plan['notes'])
  <div class="plan-detail whitespace-pre-wrap break-words">{{ $plan['notes'] }}</div>
@endif
@if ($status !== null)
  <a class="plan-link no-print" href="{{ $status }}" target="_blank" rel="noopener noreferrer">Flight status<span class="sr-only"> of {{ $plan['title'] }}, on FlightStats</span></a>
@endif
@if ($plan['can_edit'])
  <button type="button" class="icon-button" title="Edit" aria-label="Edit {{ $plan['title'] }}" data-action="{{ $ride ? 'ride' : 'edit-plan' }}" data-plan="{{ json_encode($plan, JSON_THROW_ON_ERROR) }}" data-ride="{{ $ride ? json_encode($ride, JSON_THROW_ON_ERROR) : '' }}"><x-pencil /></button>
@endif
