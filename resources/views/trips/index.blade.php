@extends('layouts.app')
@section('title', 'Trips')

@section('content')
  <div id="live">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="text-2xl font-semibold tracking-tight">Trips</h1>
      <div class="flex gap-2">
        <button type="button" class="btn" data-action="new-merged">New group trip</button>
        <button type="button" class="btn btn-primary" data-action="new-trip">New trip</button>
      </div>
    </div>

    @if ($merged !== [])
      <h2 class="mt-8 mb-3 text-lg font-medium">Group trips</h2>
      <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($merged as $item)
          <li>
            <a class="card-link" href="{{ route('merged.show', $item['id']) }}" data-prefetch>
              <span class="font-medium text-foreground">{{ $item['title'] }}</span>
              <span class="text-sm text-muted-foreground">{{ $item['travelers'] === [] ? 'No trips added yet' : implode(', ', $item['travelers']) }}</span>
            </a>
          </li>
        @endforeach
      </ul>
    @endif

    <h2 class="mt-8 mb-3 text-lg font-medium">Upcoming</h2>
    @if ($upcoming === [])
      <p>No upcoming trips. Start one, then add your flights and plans.</p>
    @else
      <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($upcoming as $trip)
          @include('trips._card')
        @endforeach
      </ul>
    @endif

    @if ($past !== [])
      <h2 class="mt-8 mb-3 text-lg font-medium">Past</h2>
      <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($past as $trip)
          @include('trips._card')
        @endforeach
      </ul>
    @endif
  </div>
  @include('trips._app')
@endsection
