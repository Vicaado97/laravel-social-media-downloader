@extends('layout')
@section('title','Telegram · '.\App\Models\ServiceSetting::settings()['name'])
@section('body','dashboard')
@push('head')
    <link rel="stylesheet" href="/assets/admin.css">
    <link rel="stylesheet" href="/assets/telegram.css">
    <script src="/assets/telegram.js" defer></script>
@endpush
@section('content')
@include('admin-sidebar')
@php
    $names = ['tiktok'=>'TikTok','x'=>'X (Twitter)','youtube'=>'YouTube','vk'=>'VK','ok'=>'OK','rutube'=>'RuTube','giphy'=>'GIPHY','newgrounds'=>'Newgrounds'];
    $disabled = $settings->denied ?? [];
    $pending = (int) ($counts['pending'] ?? 0);
@endphp
<main class="telegram-admin">
    <header>
        <div><div class="eyebrow">Administration</div><h1>Telegram</h1></div>
        <div class="bot-state">
            <span class="tag {{ ! $configured ? 'cancelled' : ($settings->enabled ? 'completed' : 'expired') }}">
                {{ ! $configured ? 'Not connected' : ($settings->enabled ? 'Enabled' : 'Paused') }}
            </span>
            @if($botUrl)<a href="{{ $botUrl }}" target="_blank" rel="noopener">{{ '@'.$username }} <x-icon name="external-link"/></a>@endif
        </div>
    </header>
    <div class="tabs" role="navigation" aria-label="Telegram controls">
        @foreach(['settings'=>'Bot settings','platforms'=>'Platforms','users'=>'Users'] as $id=>$label)
            <a href="/admin/telegram{{ $id==='settings' ? '' : '/'.$id }}" @if($section===$id) aria-current="page" @endif>{{ $label }}
                @if($id==='users' && $pending)<em>{{ $pending }}</em>@endif
            </a>
        @endforeach
    </div>

    @if($section === 'settings')
        <section class="panel connection">
            <div class="connection-header">
                <x-social name="telegram"/>
                <div><h2>{{ $configured ? 'Bot connection' : 'Connect your bot' }}</h2>
                <p>{{ $configured ? 'The saved token stays hidden. Test the connection or replace the token below.' : 'Paste the token from BotFather. Droply will find the username and register this site automatically.' }}</p></div>
                @if($configured)
                    <label class="switch-pair">{{ $settings->enabled ? 'Active' : 'Paused' }}
                        <input type="checkbox" class="switch" role="switch" id="enabled" aria-label="Activate Telegram bot" @checked($settings->enabled)>
                    </label>
                @endif
            </div>
            @if(!$endpoint)
                <p class="warning">This server needs a public HTTPS address. Set APP_URL to the deployed site before connecting.</p>
            @endif
            @if($configured)
                <div class="actions">
                    <button type="button" class="button primary" data-connection="check"><x-icon name="activity"/>Test connection</button>
                    <button type="button" class="button secondary" data-connection="repair" @disabled(!$endpoint)>Repair webhook</button>
                    <button type="button" class="quiet" id="replace">Replace token</button>
                    <button type="button" class="quiet danger" data-connection="disconnect">Disconnect</button>
                </div>
                <div id="check-results" aria-live="polite" hidden></div>
            @endif
            <form id="connect" autocomplete="off" @if($configured) hidden @endif>
                <label for="bot-token">Bot token</label>
                <div class="token-row">
                    <input type="password" id="bot-token" placeholder="Paste your bot token here" required autocomplete="new-password" maxlength="220" spellcheck="false">
                    <button class="button primary" @disabled(!$endpoint)>Connect bot <x-icon name="arrow-right"/></button>
                </div>
                <small><x-icon name="lock-keyhole"/> Encrypted on the server. <a href="https://t.me/BotFather" target="_blank" rel="noopener">Open BotFather ↗</a></small>
            </form>
        </section>
        <div class="tg-grid">
            <form id="preferences" class="panel">
                <h2>Download settings</h2>
                <label class="setting"><span>Approve new users<small>New users wait for your approval. Existing users keep their status.</small></span>
                    <input type="checkbox" role="switch" class="switch" id="approval" @checked($settings->approval)></label>
                <label class="setting"><span>Allow temporary links<small>Offer a private link if a file is too large or the upload fails.</small></span>
                    <input type="checkbox" role="switch" class="switch" id="allow-links" @checked($settings->allow_links)></label>
                <div class="limits">
                    <label>Daily limit per user<input type="number" min="0" max="10000" step="1" required id="daily" value="{{ $settings->daily_limit }}"><small>0 for unlimited. Resets at 00:00 UTC.</small></label>
                    <label>Upload limit (MB)<input type="number" min="1" max="50" step="1" required id="upload" value="{{ max(1, floor($settings->uploadLimit()/1000000)) }}"><small>Up to 50 MB per file or ZIP.</small></label>
                </div>
                <label for="welcome">Welcome message</label>
                <textarea id="welcome" rows="4" maxlength="1000" placeholder="Leave blank for the default message">{{ $settings->greeting() }}</textarea>
                <small>Sent on /start. Each confirmed download counts once, even if the source fails.</small>
                <button class="button primary">Save settings</button>
            </form>
            <div class="right-stack">
                <section class="panel shortcuts">
                    <a href="/admin/profiles"><span class="badge"><x-icon name="folder-down"/></span><div>Profile downloads<small>Instagram and TikTok exports</small></div><x-icon name="chevron-right"/></a>
                    <a href="/admin/telegram/platforms"><span class="badge"><x-icon name="globe"/></span><div>Platforms<small>{{ count($sources)-count($disabled) }} of {{ count($sources) }} allowed by policy</small></div><x-icon name="chevron-right"/></a>
                    <a href="/admin/telegram/users"><span class="badge"><x-icon name="users"/></span><div>Telegram users<small>{{ $counts['active'] ?? 0 }} active · {{ $pending }} pending · {{ $counts['blocked'] ?? 0 }} blocked</small></div><x-icon name="chevron-right"/></a>
                </section>
                <section class="panel audit">
                    <h2>Recent changes</h2>
                    @forelse($changes as $change)
                        <div>{{ $change->action }}<small>{{ $change->email ?? 'Former administrator' }} · {{ substr($change->created_at,0,16) }} UTC</small></div>
                    @empty<p>No changes recorded yet.</p>@endforelse
                </section>
            </div>
        </div>
    @elseif($section==='platforms')
        <section class="panel">
            <h2>Allowed platforms</h2>
            <p>These switches affect Telegram only. Turning a platform off overrides every user’s settings. A provider must also support the link.</p>
            <div class="filter-row">
                <input type="search" id="filter-platform" placeholder="Find a platform" aria-label="Find a platform">
                <button class="button secondary" data-everyone="true">Allow all</button>
                <button class="button secondary danger" data-everyone="false">Disable all</button>
            </div>
            <div class="platform-grid">
                @foreach($sources as $source)
                    @php
                        $id=$source['id'];
                        $available=array_keys(array_filter($source['routes']));
                        $name=$names[$id] ?? ucfirst($id);
                    @endphp
                    <label class="platform-option" data-name="{{ strtolower($name) }}">
                        <x-social :name="$id"/>
                        <span>{{ $name }}<small>{{ !$available ? 'Provider not configured' : ($available===['direct']?'Direct files only':implode(' · ',$source['media'])) }}</small></span>
                        <input type="checkbox" role="switch" aria-label="{{ $name }}" class="switch" data-platform="{{ $id }}" @checked(!in_array($id,$disabled,true))>
                    </label>
                @endforeach
            </div>
            <p id="none" hidden>No platforms match your search.</p>
        </section>
    @else
        @include('telegram-users')
    @endif
</main>
<div id="feedback" role="status" hidden></div>
<dialog id="confirm" class="panel">
    <h2 id="question"></h2><p id="detail"></p>
    <form method="dialog" class="actions"><button value="cancel" class="button secondary" autofocus>Cancel</button><button value="ok" class="button primary">Confirm</button></form>
</dialog>
@endsection
