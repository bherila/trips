@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-2xl py-12">
    <h1 class="text-3xl font-semibold tracking-tight">Everyone's travel plans, lined up</h1>
    <p class="mt-4 text-lg">Put your flights, stays and plans in a trip, share it, and see it side by side with your family's in a group trip. You'll see who is in town when, what you're doing together, and who still needs a ride.</p>
    @if (\App\Support\SignIn::available())
      <a class="btn btn-primary mt-8" href="{{ route('login') }}">Sign in</a>
    @endif
  </div>
@endsection
