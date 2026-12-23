@foreach ($cells as $here)
  <div class="lane-cell tone-{{ $view['lanes'][$loop->index]['tone'] }}" data-col="{{ $loop->iteration }}" data-here="{{ $here ? 'true' : 'false' }}"></div>
@endforeach
