@extends('layout')
@section('title','System overview · Droply')
@section('body','dashboard')
@push('head')
<link rel="stylesheet" href="/assets/admin.css">
<script src="/assets/admin.js" defer></script>
@endpush
@section('content')
<aside>
    <x-brand/>
    <nav aria-label="Dashboard sections">
        <a href="#overview" class="active"><x-icon name="layout-dashboard"/>Overview</a>
        <a href="#activity"><x-icon name="activity"/>Activity</a>
        <a href="#services"><x-icon name="server"/>Services</a>
        <a href="/" target="_blank" rel="noopener"><x-icon name="arrow-up-right"/>Downloader</a>
    </nav>
    <form method="post" action="{{ route('admin.logout') }}">
        @csrf
        <div class="identity"><strong>Administrator</strong><span>{{ $email }}</span></div>
        <button aria-label="Sign out"><x-icon name="log-out"/> Sign out</button>
    </form>
</aside>
<main id="overview">
    <header>
        <div><div class="eyebrow">Operations</div><h1>System overview</h1></div>
        <div class="tools">
            <select id="channel" aria-label="Channel"><option value="all">All channels</option><option value="web">Web</option><option value="telegram">Telegram</option><option value="api">API</option></select>
            <select id="days" aria-label="Time range"><option value="1">Today</option><option value="7" selected>Last 7 days</option><option value="30">Last 30 days</option></select>
            <button id="refresh" class="square" aria-label="Refresh dashboard"><x-icon name="refresh-cw"/></button>
        </div>
    </header>
    <div class="sync" role="status" id="updated">Loading dashboard…</div>
    <div class="metrics">
        @foreach([['requests','Requests','chart-column'],['completed','Files prepared','circle-check'],['failed','Failed requests','triangle-alert'],['bytes','Data prepared','hard-drive']] as [$id,$title,$icon])
        <div class="panel metric"><div><span class="badge"><x-icon :name="$icon"/></span>{{ $title }}</div><strong id="{{ $id }}">—</strong></div>
        @endforeach
    </div>
    <div class="columns">
        <section class="panel"><div class="heading"><h2>Request volume</h2><small>UTC</small></div>
            <div class="chart-area"><div class="chart" id="chart" aria-label="Requests over time"></div></div>
            <p class="caption" id="chart-info">Hover or focus a bar for the exact count.</p>
        </section>
        <section class="panel"><h2>Top platforms</h2><div id="platforms"></div></section>
    </div>
    <section class="panel activity" id="activity">
        <div class="heading">
            <h2>Recent activity</h2>
            <select id="status" aria-label="Activity status">
                <option value="all">All statuses</option>
                @foreach(['failed','completed','processing','queued','cancelled','expired'] as $status)
                <option value="{{ $status }}">{{ ucfirst($status) }}</option>
                @endforeach
            </select>
        </div>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Platform</th><th>Channel</th><th>Preparation</th><th>File size</th><th>Delivery or issue</th><th>Started (UTC)</th></tr></thead>
                <tbody id="recent"></tbody>
            </table>
        </div>
        <p id="empty" hidden>No matching requests for this period.</p>
        <p class="caption">Up to 40 recent events. Requests include failed link checks and downloads. Prepared files may not have been saved by the recipient.</p>
    </section>
    <section class="panel" id="services">
        <div class="heading"><h2>Service health</h2><small>All channels</small></div>
        <div class="services" id="health"></div>
        <div class="caption" id="capacity"></div>
    </section>
</main>
@endsection
