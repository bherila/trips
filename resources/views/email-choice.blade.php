@extends('layouts.app')
@section('title', 'Emails')

@section('content')
  @if ($title === null)
    <h1 class="text-2xl font-semibold tracking-tight">You are no longer on this trip</h1>
    <p class="mt-2">You will not get emails about it.</p>
  @elseif ($stopped)
    <h1 class="text-2xl font-semibold tracking-tight">Emails stopped</h1>
    <p class="mt-2">You will not get emails about {{ $about }} on “{{ $title }}”. You can turn them on again on the trip’s page.</p>
  @else
    <h1 class="text-2xl font-semibold tracking-tight">Stop emails about {{ $about }} on “{{ $title }}”?</h1>
    <p class="mt-2">You can still see everything on the trip’s page.</p>
    <form method="post" action="{{ request()->getRequestUri() }}" class="mt-6">
      <button type="submit" class="btn btn-primary">Stop emails</button>
    </form>
  @endif
@endsection
