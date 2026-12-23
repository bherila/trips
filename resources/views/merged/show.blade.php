@extends('layouts.app')
@section('title', $merged->title)

@section('content')
  <div id="live">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h1 class="text-2xl font-semibold tracking-tight">{{ $merged->title }}</h1>
        @if ($view['dates'])
          <p class="mt-1">{{ $view['dates'] }}.@if ($view['together']) {{ $view['together'] }}@endif</p>
        @endif
      </div>
      <div class="flex flex-wrap gap-2">
        <button type="button" class="btn" data-action="people">{{ $isOwner ? 'Share' : 'People' }}</button>
        @if ($canEdit)
          <button type="button" class="btn" data-action="edit-merged">Rename</button>
        @endif
        <button type="button" class="btn" data-action="add-my-trip">Add my trip</button>
        @if ($canEdit)
          <button type="button" class="btn btn-primary" data-action="add-plan" data-date="{{ $view['blocks'][0]['rows'][0]['plan']['day'] ?? '' }}">Add shared plan</button>
        @endif
      </div>
    </div>

    @foreach ($view['gaps'] as $gap)
      <div class="gap-note">
        <div>
          <div class="font-medium">{{ $gap['message'] }}</div>
          <div class="text-sm">{{ $gap['detail'] }}</div>
        </div>
        <div class="flex gap-2">
          @if ($gap['can_dismiss'])
            <button type="button" class="btn" data-action="no-ride-needed" data-plan-id="{{ $gap['plan_id'] }}">No ride needed</button>
          @endif
          @if ($gap['can_drive'])
            <button type="button" class="btn btn-primary" data-action="offer-ride" data-plan-id="{{ $gap['plan_id'] }}" data-edge="{{ $gap['edge'] }}">I can drive</button>
          @endif
        </div>
      </div>
    @endforeach

    @if ($view['lanes'] === [])
      <p class="mt-8">No trips here yet. Add your trip, then share this so the others can add theirs.</p>
      @foreach ($view['blocks'] as $block)
        @if ($block['rows'] !== [])
          <section class="mt-8">
            <h2 class="text-lg font-medium">{{ $block['label'] }}</h2>
            <ul class="mt-3 space-y-3">
              @foreach ($block['rows'] as $row)
                <li class="plan-card">@include('plans._details', ['plan' => $row['plan']])</li>
              @endforeach
            </ul>
          </section>
        @endif
      @endforeach
    @else
      <div class="merged-grid mt-6" data-lanes="{{ count($view['lanes']) }}">
        <div class="lane-heads">
          @foreach ($view['lanes'] as $lane)
            <div class="lane-head tone-{{ $lane['tone'] }}" data-col="{{ $loop->iteration }}">
              <a class="lane-name" href="{{ route('trips.show', $lane['id']) }}" data-prefetch>{{ $lane['name'] }}</a>
              <div class="lane-detail">{{ $lane['detail'] }}</div>
              @if ($lane['can_remove'])
                <button type="button" class="plan-edit" data-action="remove-trip" data-trip-id="{{ $lane['id'] }}" data-name="{{ $lane['name'] }}">Remove<span class="sr-only"> {{ $lane['name'] }}'s trip</span></button>
              @endif
            </div>
          @endforeach
        </div>

        @foreach ($view['blocks'] as $block)
          <section class="day-block">
            <h2 class="day-label">{{ $block['label'] }}@if ($block['detail'])<span class="block text-xs font-normal text-muted-foreground">{{ $block['detail'] }}</span>@endif</h2>
            @forelse ($block['rows'] as $row)
              @php($tone = $view['lanes'][$row['column'] - 1]['tone'] ?? 1)
              <div class="lane-row">
                @foreach ($row['here'] as $here)
                  <div class="lane-cell tone-{{ $view['lanes'][$loop->index]['tone'] }}" data-col="{{ $loop->iteration }}" data-here="{{ $here ? 'true' : 'false' }}"></div>
                @endforeach
                <div @class(['plan-card', 'plan-everyone' => $row['everyone'], "tone-{$tone}" => ! $row['everyone']]) data-col="{{ $row['column'] }}" data-span="{{ $row['span'] }}">
                  <div class="plan-who">
                    @if ($row['everyone'])
                      Everyone
                    @else
                      {{ implode(' and ', array_map(fn ($id) => collect($view['lanes'])->firstWhere('id', $id)['name'] ?? '', $row['lanes'])) }}
                    @endif
                  </div>
                  @include('plans._details', ['plan' => $row['plan']])
                  @if ($row['with'] !== [])
                    <div class="plan-detail plan-with">With {{ implode(' and ', $row['with']) }}</div>
                  @endif
                </div>
              </div>
            @empty
              <div class="lane-row lane-row-quiet">
                @foreach ($block['here'] as $here)
                  <div class="lane-cell tone-{{ $view['lanes'][$loop->index]['tone'] }}" data-col="{{ $loop->iteration }}" data-here="{{ $here ? 'true' : 'false' }}"></div>
                @endforeach
                <div class="lane-quiet">Nothing planned</div>
              </div>
            @endforelse
          </section>
        @endforeach
      </div>
      <p class="mt-3 hidden text-sm md:block">A tinted column means that person is in town.</p>
    @endif
  </div>
  @include('trips._comments')
  @include('trips._app')
@endsection
