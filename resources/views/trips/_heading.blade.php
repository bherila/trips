<h1 class="text-2xl font-semibold tracking-tight">{{ $title }}</h1>
<p class="mt-1">{{ $about }}</p>
@if ($only !== null)
  <p class="mt-1">Only {{ $only }}'s plans. <a href="{{ $base }}" class="no-print" data-prefetch>Show everyone's</a></p>
@elseif ($together)
  <p class="mt-1">{{ $together }}</p>
@endif
