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
        <div class="lane-row">
          @foreach ($row['here'] as $here)
            <div class="lane-cell tone-{{ $view['lanes'][$loop->index]['tone'] }}" data-col="{{ $loop->iteration }}" data-here="{{ $here ? 'true' : 'false' }}"></div>
          @endforeach
          <div @class(['plan-card', 'plan-everyone' => $row['everyone'], "tone-{$tone}" => ! $row['everyone']]) data-col="{{ $row['column'] }}" data-span="{{ $row['span'] }}">
            <div class="plan-who">{{ $row['everyone'] ? 'Everyone' : implode(' and ', $row['plan']['traveler_names']) }}</div>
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
@if ($view['blocks'] !== [])
  <p class="mt-3 hidden text-sm md:block">A tinted column means that person is there.</p>
@endif
