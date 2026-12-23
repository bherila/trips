@extends('layouts.app')
@section('title', 'Settings')

@section('content')
  <div id="live">
    <h1 class="text-2xl font-semibold tracking-tight">Settings</h1>
    <h2 class="mt-8 mb-3 text-lg font-medium">Your AI key</h2>
    <p class="max-w-prose">It reads the confirmation emails you forward or approve, on every trip you can edit. Only you use it, and other people on your trips never see it.</p>
    <div class="gap-note max-w-prose">
      @if ($provider !== null)
        <div class="min-w-0 font-medium">{{ $provider }} key saved</div>
        <div class="flex gap-2">
          <button type="button" class="btn" data-action="ai-key">Replace</button>
          <button type="button" class="btn" data-action="remove-ai-key">Remove</button>
        </div>
      @else
        <div class="min-w-0">
          <div class="font-medium">No key saved</div>
          <div class="text-sm">{{ $source === 'shared' ? 'Emails you forward are read with this site’s key.' : 'Emails you forward cannot be read until you add one.' }}</div>
        </div>
        <button type="button" class="btn btn-primary" data-action="ai-key">Add key</button>
      @endif
    </div>
  </div>
  @include('trips._app')
@endsection
