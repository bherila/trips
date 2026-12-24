@extends('layouts.app', ['plain' => true])
@section('title', 'Offline')

@section('content')
  <div class="mx-auto max-w-sm py-16 text-center">
    <h1 class="text-2xl font-semibold tracking-tight">You’re offline</h1>
    <p class="mt-2">This page isn’t saved on this device. Open it again when you have a connection.</p>
    <a href="/trips" class="btn mt-6">Your trips</a>
  </div>
@endsection
