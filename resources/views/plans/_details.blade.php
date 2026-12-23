@php($facts = array_filter([$plan['provider'] !== null && ! str_contains($plan['title'], $plan['provider']) ? $plan['provider'] : null, $plan['confirmation'] ? 'Confirmation '.$plan['confirmation'] : null, $plan['price']]))
@if ($plan['when'] !== '')
  <div class="plan-when">{{ $plan['when'] }}</div>
@endif
<div class="font-medium break-words">{{ $plan['title'] }}</div>
@if ($plan['route'])
  <div class="plan-detail">{{ $plan['route'] }}</div>
@endif
@if ($facts !== [])
  <div class="plan-detail">{{ implode(' · ', $facts) }}</div>
@endif
@if ($plan['notes'])
  <div class="plan-detail whitespace-pre-wrap break-words">{{ $plan['notes'] }}</div>
@endif
@if ($plan['can_edit'])
  <button type="button" class="icon-button" title="Edit" aria-label="Edit {{ $plan['title'] }}" data-action="{{ $ride ? 'ride' : 'edit-plan' }}" data-plan="{{ json_encode($plan, JSON_THROW_ON_ERROR) }}" data-ride="{{ $ride ? json_encode($ride, JSON_THROW_ON_ERROR) : '' }}"><x-pencil /></button>
@endif
