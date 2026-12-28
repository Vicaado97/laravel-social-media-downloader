<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#e2f3ff">
    <title>@yield('title', 'Droply — Social Media Downloader')</title>
    @if(request()->is('admin*'))
        <meta name="robots" content="noindex,nofollow">
    @else
        <meta name="description" content="Save public videos, photos, GIFs and full carousels you have permission to download. Choose video quality and save individual files or a ZIP with Droply.">
    @endif
    <link rel="icon" href="/assets/mark.svg">
    <link rel="preload" as="font" type="font/woff2" crossorigin href="/assets/fonts/poppins-latin-600-normal.woff2">
    <link rel="stylesheet" href="/assets/base.css">
    @stack('head')
</head>
<body class="@yield('body')">
@yield('content')
</body>
</html>
