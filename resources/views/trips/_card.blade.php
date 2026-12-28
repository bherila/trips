<li>
  <a class="card-link" href="{{ route('trips.show', $trip['id']) }}" data-prefetch>
    <span class="font-medium text-foreground">{{ $trip['title'] }}</span>
    <span class="text-sm text-muted-foreground">{{ implode(' · ', array_filter([$trip['travelers'], $trip['destination'], $trip['dates']])) }}</span>
    @if ($trip['owner'])
      <span class="text-sm text-muted-foreground">Shared by {{ $trip['owner'] }}</span>
    @endif
  </a>
  <div class="no-print" data-save-trip="{{ $trip['id'] }}"></div>
</li>
