@extends('layouts.app')
@section('title', $trip->title)

@section('content')
  <div id="live">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight">{{ $trip->title }}</h1>
        <p class="mt-1">{{ implode(' · ', array_filter([$only === null && count($view['lanes']) === 1 ? $view['lanes'][0]['name'] : null, $trip->destination, $dates])) }}</p>
        @if ($only !== null)
          <p class="mt-1">Only {{ $only }}'s plans. <a href="{{ route('trips.show', $trip) }}" data-prefetch>Show everyone's</a></p>
        @elseif ($view['together'])
          <p class="mt-1">{{ $view['together'] }}</p>
        @endif
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" class="btn" data-action="people">People</button>
        @if ($canEdit)
          <button type="button" class="btn" data-action="edit-trip">Edit trip</button>
          @if ($hasMail)
            <button type="button" class="btn" data-action="mail">Forward emails</button>
          @endif
          <button type="button" class="btn btn-primary" data-action="add-plan" data-date="{{ $trip->starts_on->format('Y-m-d') }}">Add plan</button>
        @endif
      </div>
    </div>

    @foreach ($view['gaps'] as $gap)
      <div class="gap-note">
        <div>
          <div class="font-medium">{{ $gap['message'] }}</div>
          <div class="text-sm">{{ $gap['detail'] }}</div>
        </div>
        <div class="flex gap-2">
          @if ($gap['can_dismiss'])
            <button type="button" class="btn" data-action="no-ride-needed" data-plan-id="{{ $gap['plan_id'] }}">No ride needed</button>
          @endif
          @if ($gap['can_drive'])
            <button type="button" class="btn btn-primary" data-action="offer-ride" data-plan-id="{{ $gap['plan_id'] }}" data-edge="{{ $gap['edge'] }}">I can drive</button>
          @endif
        </div>
      </div>
    @endforeach

    @foreach ($emails as $email)
      <div class="gap-note" data-email="{{ $email['status'] }}">
        <div class="min-w-0">
          <div class="font-medium break-words">
            {{ match ($email['status']) {
                'held' => 'An email is waiting for you',
                'reading' => 'Reading an email',
                'done' => $email['note'],
                'nothing' => 'An email was read',
                default => 'An email could not be read',
            } }}
          </div>
          <div class="text-sm break-words">“{{ $email['subject'] }}” from {{ $email['from'] }}@if ($email['note'] && $email['status'] !== 'done'). {{ $email['note'] }}@endif</div>
          @if ($email['status'] === 'held')
            <div class="text-sm">This address cannot edit the trip, so nothing was read. Read it only if you expected it.</div>
          @endif
        </div>
        <div class="flex gap-2">
          @if ($email['can_read'])
            <button type="button" class="btn" data-action="email" data-method="POST" data-url="/emails/{{ $email['id'] }}/read">{{ $email['status'] === 'held' ? 'Read it' : 'Try again' }}</button>
          @endif
          @if ($email['status'] === 'done')
            <button type="button" class="btn" data-action="email" data-method="POST" data-url="/emails/{{ $email['id'] }}/undo">Undo</button>
          @endif
          @if ($email['status'] !== 'reading' || $email['can_read'])
            <button type="button" class="btn" data-action="email" data-method="DELETE" data-url="/emails/{{ $email['id'] }}">{{ $email['status'] === 'held' ? 'Discard' : 'Dismiss' }}</button>
          @endif
        </div>
      </div>
    @endforeach

    @if (count($view['lanes']) > 1 && $only === null)
      @include('trips._grid')
    @else
      @foreach ($view['blocks'] as $block)
        @continue($block['rows'] === [])
        <section class="mt-8">
          <h2 class="text-lg font-medium">{{ $block['label'] }}</h2>
          <ul class="mt-3 space-y-3">
            @foreach ($block['rows'] as $row)
              <li class="plan-card">@include('plans._details', ['plan' => $row['plan']])</li>
            @endforeach
          </ul>
        </section>
      @endforeach
    @endif
    @if ($view['blocks'] === [])
      <p class="mt-8">Nothing planned yet.@if ($canEdit) Add a flight, a place to stay or anything else you know so far.@endif</p>
    @endif
  </div>
  @include('trips._comments')
  @include('trips._app')
@endsection
