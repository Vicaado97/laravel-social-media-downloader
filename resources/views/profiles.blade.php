@extends('layout')
@section('title','Profile downloads · Droply Admin')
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
            <p>Collect photos, videos or both from a public profile. This optional feature uses a paid Scrape Creators account. Single-post downloads use their existing providers.</p>
            <div class="credential">
                <label>Scrape Creators API key<input type="password" id="provider" maxlength="256" autocomplete="new-password" placeholder="{{ $config->provider_key?'Key saved · leave blank to keep':'Paste provider key' }}"></label>
                <small>Stored encrypted. The key is checked on the first export. <a href="https://scrapecreators.com" class="quiet" rel="noopener" target="_blank">Provider site ↗</a></small>
            </div>
            @foreach(['web'=>'Website','api'=>'Authenticated API','telegram'=>'Telegram'] as $channel=>$label)
                <label class="setting">{{ $label }}<input type="checkbox" id="{{ $channel }}" role="switch" class="switch" @checked($config->{$channel})></label>
            @endforeach
            <div class="limits">
                <label>Pages per profile<input id="pages" type="number" min="1" max="100" required value="{{ $config->page_limit }}"></label>
                <label>Pages per day<input id="budget" type="number" min="1" max="10000" required value="{{ $config->daily_budget }}"></label>
            </div>
            <small>The daily cap is shared across channels. Each page request counts, including empty pages and errors. Enabling the website allows public visitors to use this budget.</small>
            <div class="actions">
                <button class="button primary">Save settings</button>
                @if($config->provider_key)<button type="button" id="remove" class="quiet danger">Remove key and disable</button>@endif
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
                <p>Paste a public profile link, choose the media type and confirm permission. Droply collects the available posts and prepares numbered ZIP files.</p>
                <p>Private posts, restricted downloads and duplicate posts are excluded. Large profiles can reach a page limit. The provider can omit posts.</p>
                <p>Telegram platform rules and user restrictions still apply. A confirmed profile export counts as one request toward the user’s daily allowance.</p>
            </section>
        </div>
    </div>
</main>
<div id="feedback" role="status" hidden></div>
@endsection
