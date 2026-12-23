@php($facts = array_filter([$plan['provider'], $plan['confirmation'] ? 'Confirmation '.$plan['confirmation'] : null, $plan['price']]))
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
  <button type="button" class="plan-edit" data-action="edit-plan" data-plan="{{ json_encode($plan, JSON_THROW_ON_ERROR) }}">Edit<span class="sr-only"> {{ $plan['title'] }}</span></button>
@endif
