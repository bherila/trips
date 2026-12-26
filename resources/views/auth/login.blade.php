@extends('layouts.app')

@section('content')
  <div class="mx-auto max-w-sm py-16 text-center">
    <h1 class="text-2xl font-semibold tracking-tight">Sign in to {{ config('app.name') }}</h1>
    <p class="mt-2 text-sm text-gray-600 dark:text-[#A1A09A]">
      You sign in with your account at the identity provider, then come back here.
    </p>
    <a
      href="{{ route('oauth.redirect', array_filter(['redirect' => request()->query('redirect')], 'is_string')) }}"
      class="mt-8 inline-flex items-center justify-center rounded-md bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-700 dark:bg-gray-100 dark:text-gray-900 dark:hover:bg-gray-300"
    >Continue to sign in</a>

    <div class="mt-6">
      <a href="{{ $switchAccountUrl }}" rel="nofollow noreferrer" class="inline-block py-2 text-sm font-medium underline underline-offset-4" aria-describedby="switch-account-help">Use another account</a>
      <p id="switch-account-help" class="text-sm text-gray-600 dark:text-[#A1A09A]">
        This signs you out of the identity provider in this browser before you sign in again.
      </p>
    </div>
  </div>
@endsection
