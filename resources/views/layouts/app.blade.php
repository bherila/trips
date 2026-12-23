<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    @viteReactRefresh
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    {{-- The site has its own dark colours; this keeps the Dark Reader extension off. --}}
    <meta name="darkreader-lock">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@hasSection('title')@yield('title') · @endif{{ config('app.name') }}</title>
    <meta name="color-scheme" content="dark light">
    <script @cspNonce>
      (function() {
        try {
          var theme = localStorage.getItem('theme') || 'system';
          var d = document.documentElement;
          var isDark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
          if (isDark) d.classList.add('dark'); else d.classList.remove('dark');
        } catch (e) { /* no-op */ }
      })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/navbar.tsx'])
    @stack('head')
    <script @cspNonce>(_=>{let a})()</script>
  </head>
  <body class="flex min-h-screen flex-col">
    <header class="site-header sticky top-0 z-30 h-14 border-b border-border">
      <div id="navbar"
        data-authenticated="{{ auth()->check() ? 'true' : 'false' }}"
        data-sign-in-url="{{ \App\Support\SignIn::available() ? route('login') : '' }}"
        data-settings-url="{{ \App\Domain\Mail\TripAddress::domain() === null ? '' : route('settings') }}"
        data-sign-out-url="{{ route('logout') }}"
      ></div>
    </header>

    <main class="mx-auto w-full max-w-6xl flex-1 px-4 py-6 sm:px-6 sm:py-8">
      @yield('content')
    </main>

    @stack('scripts')
  </body>
</html>
