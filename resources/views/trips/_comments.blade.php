{{-- Complete without JavaScript; React takes over this element to add and delete. --}}
<section id="comments" class="mt-10 max-w-2xl{{ $comments === [] ? ' no-print' : '' }}"
  data-base="{{ $props['base'] }}"
  data-owner="{{ $isOwner ? 'true' : 'false' }}"
  data-emails="{{ $commentEmails ? 'true' : 'false' }}"
  data-ride-emails="{{ $rideEmails === null ? '' : ($rideEmails ? 'true' : 'false') }}"
  data-comments="{{ json_encode($comments, JSON_THROW_ON_ERROR) }}"
>
  <h2 class="text-lg font-medium">Comments</h2>
  <ul class="mt-3 space-y-4">
    @foreach ($comments as $comment)
      <li>
        <span class="font-medium text-foreground">{{ $comment['author'] }}</span>
        <div class="whitespace-pre-wrap break-words text-foreground">{{ $comment['body'] }}</div>
      </li>
    @endforeach
  </ul>
</section>
