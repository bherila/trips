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
          <button type="button" class="btn btn-primary" data-action="add-plan" data-date="{{ $trip->starts_on->format('Y-m-d') }}">Add plan</button>
        @endif
      </div>
    </div>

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
