@extends('layouts.app')
@section('title', 'Trips')

@section('content')
  @include('trips._sync')
  <div id="live">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h1 class="text-2xl font-semibold tracking-tight">Trips</h1>
      <button type="button" class="btn btn-primary" data-action="new-trip">New trip</button>
    </div>

    @if ($inProgress !== [])
      <h2 class="mt-8 mb-3 text-lg font-medium">In progress</h2>
      <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($inProgress as $trip)
          @include('trips._card')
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

    @if ($shared !== [])
      <h2 class="mt-8 text-lg font-medium">Shared with me</h2>
      <p class="mb-3 text-sm text-muted-foreground">Trips you opened by a link. You can look at them but not change them.</p>
      <ul class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($shared as $trip)
          @include('trips._card', ['byLink' => true])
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
