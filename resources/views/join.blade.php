@extends('layouts.app')
@section('title', 'Join a trip')

@section('content')
  <div class="mx-auto max-w-md py-12">
    @if ($link === null)
      <h1 class="text-2xl font-semibold tracking-tight">This link has ended</h1>
      <p class="mt-2">Someone already used it, or it was cancelled or is too old. Ask the person who sent it for a new one.</p>
      @auth
        <a class="btn mt-6" href="{{ route('trips.index') }}">Your trips</a>
      @else
        <a class="btn mt-6" href="{{ route('login') }}">Sign in</a>
      @endauth
    @else
      <h1 class="text-2xl font-semibold tracking-tight">{{ $link->creator->name }} invited you to “{{ $link->trip->title }}”</h1>
      @if ($problem !== null)
        <p class="mt-2 text-destructive" role="alert">{{ $problem }}</p>
      @endif
      @auth
        <p class="mt-2">You will join as {{ auth()->user()->name }}.</p>
        <form method="post" action="{{ route('join.store', ['code' => $code]) }}" class="mt-6">
          @csrf
          <button type="submit" class="btn btn-primary">Join this trip</button>
        </form>
      @else
        <p class="mt-2">The link works for one person. New to {{ config('app.name') }}? You will set up how you sign in, then come back to the trip.</p>
        <div class="mt-6 flex flex-wrap gap-3">
          <a class="btn btn-primary" href="{{ $link->provider_url }}" rel="noreferrer">I’m new to {{ config('app.name') }}</a>
          <a class="btn" href="{{ route('login', ['redirect' => route('join', ['code' => $code], false)]) }}">I have an account</a>
        </div>
      @endauth
    @endif
  </div>
@endsection
