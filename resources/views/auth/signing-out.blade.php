<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta http-equiv="refresh" content="0; url={{ $target }}">
    <title>Signing out</title>
  </head>
  <body>
    <main>
      <p>Signing out of the identity provider…</p>
      <a href="{{ $target }}" rel="nofollow noreferrer">Continue signing out</a>
    </main>
  </body>
</html>
