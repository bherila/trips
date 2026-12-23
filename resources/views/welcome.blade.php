@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-2xl py-12">
    <h1 class="text-3xl font-semibold tracking-tight">Everyone's travel plans, lined up</h1>
    <p class="mt-4 text-lg">Put your flights, stays and plans in a trip and invite the people going with you. Side by side, you'll see who is there when, what you're doing together, and who still needs a ride.</p>
    @if (\App\Support\SignIn::available())
      <a class="btn btn-primary mt-8" href="{{ route('login') }}">Sign in</a>
    @endif
  </div>
@endsection
