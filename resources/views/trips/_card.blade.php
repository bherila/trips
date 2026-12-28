<li class="flex flex-col items-start">
  <a class="card-link w-full" href="{{ $trip['href'] }}" @unless ($byLink ?? false) data-prefetch @endunless>
    <span class="font-medium text-foreground">{{ $trip['title'] }}</span>
    <span class="text-sm text-muted-foreground">{{ $trip['about'] }}</span>
    @if ($trip['by'])
      <span class="text-sm text-muted-foreground">Shared by {{ $trip['by'] }}</span>
    @endif
  </a>
  @if ($byLink ?? false)
    <button type="button" class="no-print plan-edit text-sm" data-action="forget-shared" data-title="{{ $trip['title'] }}" data-url="{{ route('shared-trips.destroy', $trip['id'], false) }}" aria-label="Remove {{ $trip['title'] }} from my list">Remove from my list</button>
  @else
    <div class="no-print" data-save-trip="{{ $trip['id'] }}"></div>
  @endif
</li>
