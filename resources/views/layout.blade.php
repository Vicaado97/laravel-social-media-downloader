@php($site = \App\Models\ServiceSetting::settings())
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="{{ $site['accent'] }}">
    <title>@hasSection('title')@yield('title')@else{{ $site['name'] }} — {{ $site['title'] }}@endif</title>
    @if(request()->is('admin*') || !$site['indexable'])
        <meta name="robots" content="noindex,nofollow">
    @endif
    @unless(request()->is('admin*'))
        <meta name="description" content="{{ $site['description'] }}">
    @endunless
    <link rel="icon" href="{{ $site['logo'] ? '/brand/'.$site['logo'] : '/assets/mark.svg' }}">
    <link rel="preload" as="font" type="font/woff2" crossorigin href="/assets/fonts/poppins-latin-600-normal.woff2">
    <link rel="stylesheet" href="/assets/base.css">
    @stack('head')
    <style>:root{--blue:{{ $site['accent'] }}}.brand img{object-fit:contain}.brand{overflow-wrap:anywhere}
        @if($site['accent']!=='#1768ff')
        .primary,.primary:hover:not(:disabled){background:var(--blue);box-shadow:none}
        .intro h1 span{color:var(--blue);background:none;-webkit-text-fill-color:currentColor}
        @endif
    </style>
</head>
<body class="@yield('body')">
@yield('content')
</body>
</html>
