{{-- React shows here that a page is a saved copy, and what waits to be sent (resources/js/trips/offline). --}}
<div id="sync" class="no-print" data-user="{{ auth()->id() }}" data-worker="{{ Illuminate\Support\Facades\Vite::isRunningHot() ? '' : route('offline.worker', absolute: false) }}"></div>
