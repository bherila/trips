{{-- React dialogs. They open from [data-action] buttons and refresh #live after a change. --}}
<div id="trip-app" data-props="{{ json_encode($props, JSON_THROW_ON_ERROR) }}"></div>
@push('scripts')
  @vite(['resources/js/trips/main.tsx'])
@endpush
