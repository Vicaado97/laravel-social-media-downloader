@extends('layout')
@section('title','Profile downloads · '.\App\Models\ServiceSetting::settings()['name'])
@section('body','dashboard')
@push('head')
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/telegram.css">
    <script src="/assets/profiles-admin.js" defer></script>
@endpush
@section('content')
@include('admin-sidebar')
<main class="telegram-admin">
    <header>
        <div><div class="eyebrow">Administration</div><h1>Profile downloads</h1></div>
        <a class="quiet" href="/admin/telegram">Telegram settings →</a>
    </header>
    <div class="tg-grid">
        <form id="profile-settings" class="panel" method="post" autocomplete="off">
            <h2>Instagram and TikTok</h2>
            <p>Your server collects public photos and videos directly from each social network. Choose where people can request a profile download.</p>
            @foreach(['web'=>'Website','api'=>'Authenticated API','telegram'=>'Telegram'] as $channel=>$label)
                <label class="setting">{{ $label }}<input type="checkbox" id="{{ $channel }}" role="switch" class="switch" @checked($config->{$channel})></label>
            @endforeach
            <div class="limits">
                <label>Pages per profile<input id="pages" type="number" min="1" max="100" required value="{{ $config->page_limit }}"></label>
                <label>Pages per day<input id="budget" type="number" min="1" max="10000" required value="{{ $config->daily_budget }}"></label>
            </div>
            <small>These limits protect your worker and disk space. The daily limit is shared across channels and counts each page attempt.</small>
            <div class="actions">
                <button class="button primary">Save settings</button>
            </div>
        </form>
        <div class="right-stack">
            <section class="panel">
                <h2>Today's page use</h2>
                <p>{{ $config->usedToday() }} of {{ $config->daily_budget }} pages · Resets at 00:00 UTC</p>
                <progress max="{{ $config->daily_budget }}" value="{{ $config->usedToday() }}"></progress>
            </section>
            <section class="panel">
                <h2>How exports work</h2>
                <p>Paste a public profile link, choose the media type and confirm permission. Choose individual files for separate downloads or ZIP archives for grouped files.</p>
                <p>Private posts, restricted downloads and duplicate posts are excluded. Large profiles can reach a page limit. Instagram may show only recent posts. Partial exports are labelled.</p>
                <p>Telegram platform rules and user restrictions still apply. A confirmed profile export counts as one request toward the user’s daily allowance.</p>
            </section>
        </div>
    </div>
</main>
<div id="feedback" role="status" hidden></div>
@endsection
