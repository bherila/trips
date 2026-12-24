{{-- A flight or train: where and when it leaves on the left, where and when it arrives on the right. --}}
<div class="leg">
  <div class="leg-ends">
    @foreach (['from', 'to'] as $end)
      <div class="leg-end">
        <div @class(['leg-place', 'leg-place-long' => mb_strlen($leg[$end]['place']) > 4])>{{ $leg[$end]['place'] }}</div>
        @if ($leg[$end]['time'] || $leg[$end]['day'])
          <div class="leg-time">
            @if ($leg[$end]['time'])<span class="whitespace-nowrap">{{ $leg[$end]['time'] }}@if ($leg[$end]['zone']) <span class="leg-zone">{{ $leg[$end]['zone'] }}</span>@endif</span>@endif
            @if ($leg[$end]['day'])<span class="leg-day">{{ $leg[$end]['day'] }}</span>@endif
          </div>
        @endif
      </div>
      @if ($end === 'from')
        <div class="leg-way">
          <span class="sr-only">to</span>
          <span class="leg-line" aria-hidden="true"><x-travel :kind="$plan['kind']" /></span>
          @if ($leg['duration'])<span class="leg-duration">{{ $leg['duration'] }}</span>@endif
        </div>
      @endif
    @endforeach
  </div>
</div>
