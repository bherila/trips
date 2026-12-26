@extends('layouts.app')
@section('title', 'Settings')

@section('content')
  @include('trips._sync')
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
          <div class="text-sm">{{ match ($source) {
              App\Domain\Mail\AiSource::Shared => "Emails you forward are read with this site’s key, up to {$dailyLimit} a day. You have used {$spentToday} today.",
              App\Domain\Mail\AiSource::LimitReached => "You have used today’s allowance of this site’s key ({$dailyLimit}). Try again tomorrow, or add your own key.",
              default => 'Emails you forward cannot be read until you add one.',
          } }}</div>
        </div>
        <button type="button" class="btn btn-primary" data-action="ai-key">Add key</button>
      @endif
    </div>

    <h2 class="mt-8 mb-3 text-lg font-medium">Connect your AI</h2>
    <p class="max-w-prose">Claude, ChatGPT or Meta AI can look up your trips, add plans and read forwarded emails for you. In the app’s settings, add a connector (or custom app) with this address, then sign in here and approve it.</p>
    <p class="mt-3 max-w-prose rounded-lg bg-card px-4 py-3 break-all"><code class="text-sm select-all">{{ $connectAddress }}</code></p>
    @if ($connectedApps !== [])
      <div class="gap-note mt-3 max-w-prose">
        <div class="min-w-0">
          <div class="font-medium">Connected</div>
          <div class="text-sm">{{ implode(', ', $connectedApps) }}</div>
        </div>
        <button type="button" class="btn" data-action="disconnect-apps">Disconnect all</button>
      </div>
    @endif

    <h2 class="mt-8 mb-3 text-lg font-medium">Diagnostic history</h2>
    <p class="max-w-prose">To investigate missing plans, Trips keeps encrypted copies of your connected app requests, forwarded emails and email replies for up to 12 months. Deleting a trip clears its history.</p>
    @if ($hasHistory)
      <div class="gap-note mt-3 max-w-prose">
        <div class="min-w-0 text-sm">Clear your history across all trips. This also clears mail from unknown senders on trips you own. Your plans, comments and working inbox stay as they are.</div>
        <button type="button" class="btn" data-action="clear-history">Delete my history</button>
      </div>
    @else
      <p role="status" class="mt-3 text-sm">You have no saved diagnostic history.</p>
    @endif

    @if ($isAdmin)
      <h2 class="mt-8 mb-3 text-lg font-medium">AI key for everyone</h2>
      <p class="max-w-prose">It reads the emails of people who have not added their own key. You see this because you are an administrator.</p>
      <div class="gap-note max-w-prose">
        @if ($sharedProvider !== null)
          <div class="min-w-0">
            <div class="font-medium">{{ $sharedProvider }} key saved</div>
            <div class="text-sm">Each person can spend up to {{ $dailyLimit }} a day. Everyone together this month: {{ $spentThisMonth }}.</div>
          </div>
          <div class="flex gap-2">
            <button type="button" class="btn" data-action="shared-ai-key">Change</button>
            <button type="button" class="btn" data-action="remove-shared-ai-key">Remove</button>
          </div>
        @else
          <div class="min-w-0 font-medium">No key saved</div>
          <button type="button" class="btn" data-action="shared-ai-key">Add key</button>
        @endif
      </div>
    @endif
  </div>
  @include('trips._app')
@endsection
