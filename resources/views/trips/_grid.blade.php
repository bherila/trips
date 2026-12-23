<div class="trip-grid mt-6" data-lanes="{{ count($view['lanes']) }}">
  <div class="lane-heads">
    @foreach ($view['lanes'] as $lane)
      <div class="lane-head tone-{{ $lane['tone'] }}" data-col="{{ $loop->iteration }}">
        <a class="lane-name" href="{{ route('trips.show', [$trip, 'traveler' => $lane['id']]) }}" data-prefetch>{{ $lane['name'] }}</a>
        <div class="lane-detail">{{ $lane['detail'] }}</div>
      </div>
    @endforeach
  </div>

  @foreach ($view['blocks'] as $block)
    <section class="day-block">
      <h2 class="day-label">{{ $block['label'] }}@if ($block['detail'])<span class="block text-xs font-normal text-muted-foreground">{{ $block['detail'] }}</span>@endif</h2>
      @forelse ($block['rows'] as $row)
        @php($tone = $view['lanes'][$row['column'] - 1]['tone'])
        @foreach ($row['before'] as $slot)
          @include('trips._slot_row')
        @endforeach
        <div class="lane-row">
          @include('trips._cells', ['cells' => $row['here']])
          <div @class(['plan-card', 'plan-everyone' => $row['everyone'], "tone-{$tone}" => ! $row['everyone']]) data-col="{{ $row['column'] }}" data-span="{{ $row['span'] }}">
            <div class="plan-who">{{ $row['everyone'] ? 'Everyone' : implode(' and ', $row['plan']['traveler_names']) }}</div>
            @include('plans._details', ['plan' => $row['plan'], 'ride' => $row['ride']])
            @if ($row['with'] !== [])
              <div class="plan-detail plan-with">With {{ implode(' and ', $row['with']) }}</div>
            @endif
          </div>
        </div>
        @foreach ($row['after'] as $slot)
          @include('trips._slot_row')
        @endforeach
      @empty
        <div class="lane-row lane-row-quiet">
          @include('trips._cells', ['cells' => $block['here']])
          <div class="lane-quiet">Nothing planned</div>
        </div>
      @endforelse
    </section>
  @endforeach
</div>
@if ($view['blocks'] !== [])
  <p class="no-print mt-3 hidden text-sm md:block">A tinted column means that person is there.</p>
@endif
