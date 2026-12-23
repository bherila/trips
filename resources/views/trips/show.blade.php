@extends('layouts.app')
@section('title', $trip->title)

@section('content')
  <div id="live">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight">{{ $trip->title }}</h1>
        <p class="mt-1">{{ implode(' · ', array_filter([$trip->traveler, $trip->destination, $dates])) }}</p>
        @foreach ($merged as $item)
          <a class="mr-3 text-sm" href="{{ route('merged.show', $item['id']) }}" data-prefetch>See the group trip: {{ $item['title'] }}</a>
        @endforeach
      </div>
      <div class="flex flex-wrap gap-2">
        @if ($direct)
          <button type="button" class="btn" data-action="people">{{ $isOwner ? 'Share' : 'People' }}</button>
        @endif
        @if ($canEdit)
          <button type="button" class="btn" data-action="edit-trip">Edit trip</button>
          @if ($hasMail)
            <button type="button" class="btn" data-action="mail">Forward emails</button>
          @endif
          <button type="button" class="btn btn-primary" data-action="add-plan" data-date="{{ $trip->starts_on->format('Y-m-d') }}">Add plan</button>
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

    @forelse ($days as $day)
      <section class="mt-8">
        <h2 class="text-lg font-medium">{{ $day['label'] }}</h2>
        <ul class="mt-3 space-y-3">
          @foreach ($day['plans'] as $entry)
            <li class="plan-card">
              @include('plans._details', ['plan' => $entry['plan']])
              @if ($entry['from'])
                <div class="plan-detail">{{ $entry['from'] }}</div>
              @endif
            </li>
          @endforeach
        </ul>
      </section>
    @empty
      <p class="mt-8">Nothing planned yet.@if ($canEdit) Add a flight, a place to stay or anything else you know so far.@endif</p>
    @endforelse
  </div>
  @if ($direct)
    @include('trips._comments')
  @endif
  @include('trips._app')
@endsection
