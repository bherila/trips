{{-- For anyone with the trip's link, signed in or not (docs/SHARING.md). --}}
@extends('layouts.app')
@section('title', $title)

@section('content')
  <div id="live">
    @include('trips._heading')
    <p class="no-print mt-1 text-sm text-muted-foreground">Someone shared this trip with you to look at. Confirmation numbers, prices and notes are left out.</p>
    @if ($view['items'] === [] && $view['open_items'] === [])
      <p class="mt-8">Nothing planned yet.</p>
    @endif
  </div>
  @include('trips._days')
  @include('trips._app')
@endsection
