@extends('layouts.app')
@section('title', $trip->title)

@section('content')
  @include('trips._sync')
  <div id="live">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight">{{ $trip->title }}</h1>
        <p class="mt-1">{{ implode(' · ', array_filter([$only === null && count($view['lanes']) === 1 ? $view['lanes'][0]['name'] : null, $trip->destination, $dates])) }}</p>
        @if ($only !== null)
          <p class="mt-1">Only {{ $only }}'s plans. <a href="{{ route('trips.show', $trip) }}" class="no-print" data-prefetch>Show everyone's</a></p>
        @elseif ($view['together'])
          <p class="mt-1">{{ $view['together'] }}</p>
        @endif
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" class="btn" data-action="people">People</button>
        <button type="button" class="btn" data-action="calendar">Calendar</button>
        @if ($canEdit)
          <button type="button" class="btn" data-action="edit-trip">Edit trip</button>
          @if ($view['parts'] === [])
            <button type="button" class="btn" data-action="add-part">Add part</button>
          @endif
          @if ($hasMail)
            <button type="button" class="btn" data-action="mail">Forward emails</button>
          @endif
          <button type="button" class="btn btn-primary" data-action="add-plan" data-date="{{ $firstDay }}">Add plan</button>
        @endif
      </div>
    </div>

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

    @if ($view['items'] === [] && $view['open_items'] === [])
      <p class="mt-8">Nothing planned yet.@if ($canEdit) Add a flight, a place to stay or anything else you know so far.@endif</p>
    @endif
  </div>
  {{-- React lays out the days here (resources/js/trips/Itinerary.tsx). --}}
  <div id="itinerary"></div>
  <noscript><p class="mt-8">Turn on JavaScript to see the plans.</p></noscript>
  @include('trips._comments')
  @include('trips._app')
@endsection
