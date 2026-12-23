<div class="lane-row">
  @include('trips._cells', ['cells' => $slot['here']])
  <div class="lane-slot tone-{{ $view['lanes'][$slot['column'] - 1]['tone'] }}" data-col="{{ $slot['column'] }}" data-span="{{ $slot['span'] }}">@include('trips._slot', ['named' => true])</div>
</div>
