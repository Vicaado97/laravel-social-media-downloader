@extends('layout')
@section('title','System controls · '.$settings['name'])
@section('body','dashboard')
@push('head')
<link rel="stylesheet" href="/assets/admin.css">
<link rel="stylesheet" href="/assets/system.css">
<script src="/assets/system.js" defer></script>
@endpush
@section('content')
@include('admin-sidebar')
<main id="operations">
    <header>
        <div><div class="eyebrow">Administration</div><h1>System controls</h1></div>
        <a class="button primary" href="#site">Edit settings</a>
    </header>
    <div class="sync"><span id="live" role="status">Connecting…</span> · <a href="/admin/profiles">Profiles</a> · <a href="/admin/telegram">Telegram</a></div>
    @if(session('notice'))<p role="status" class="flash ok">{{ session('notice') }}</p>@endif
    @if($errors->any())<div role="alert" class="flash failed">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    @if($settings['maintenance'])<p class="flash failed">Maintenance is on. New downloads are paused.</p>@endif
    <div class="metrics">
        @foreach(['stored'=>['Stored files','hard-drive'],'reserved'=>['Worker reservations','server'],'outgoing'=>['Outgoing today','arrow-up-right'],'disk_free'=>['Free disk space','hard-drive']] as $id=>[$label,$icon])
        <div class="panel metric"><div><span class="badge"><x-icon :name="$icon"/></span>{{ $label }}</div><strong id="{{ $id }}">—</strong><small id="{{ $id }}-info"></small></div>
        @endforeach
    </div>
    <section class="panel">
        <div class="heading"><h2>Live jobs</h2><button type="button" class="action" id="clean">Clean up expired files</button></div>
        <p class="hint">Latest 50 queued, active or failed jobs. Retry is available up to three times while the source is valid.</p>
        <p id="result" role="status" hidden class="flash"></p>
        <div class="table-scroll"><table><thead><tr><th>Platform</th><th>Updated</th><th>Status</th><th>Progress</th><th>Issue</th><th>Retry</th></tr></thead>
        <tbody id="jobs"></tbody></table></div>
    </section>
    <section class="panel">
        <h2>Failed requests &amp; delivery issues</h2><p class="hint">Last 24 hours, grouped by cause.</p>
        <div class="table-scroll"><table><thead><tr><th>Platform</th><th>Issue</th><th>Count</th></tr></thead><tbody id="issues"></tbody></table></div>
    </section>
    <form method="post" action="/admin/system" enctype="multipart/form-data" id="site">
        @csrf
        <section class="panel">
            <div class="heading"><h2>Platform health &amp; access</h2><small>Last 24 hours</small></div>
            <p class="hint">Based on actual requests. Select Pause to stop new jobs across web, API and Telegram. Telegram restrictions also apply.</p>
            <div class="sources">
            @foreach($platforms as $platform)
                @php($id=$platform['id'])
                <div class="source">
                    <div><strong>{{ ucfirst($id) }}</strong><small id="health-{{ $id }}">Checking…</small></div>
                    <label class="check"><input type="checkbox" name="disabled[]" value="{{ $id }}" @checked(in_array($id,old('disabled',$errors->any()?[]:$settings['disabled'])))> Pause</label>
                </div>
            @endforeach
            </div>
        </section>
        <section class="panel">
            <h2>Limits &amp; retention</h2>
            <p class="hint">Storage includes published files and active reservations. Transfers include authorized byte ranges, previews and Telegram uploads. The daily allowance resets at midnight UTC.</p>
            <div class="fields">
            @foreach(['max_mb'=>['Per download (MiB)',1,intdiv(config('media.max_bytes'),1048576)],'max_items'=>['Items per download',1,config('media.max_items')],'minutes'=>['Keep files (minutes)',1,1440],'storage_mb'=>['Storage (MiB)',0,10000000],'bandwidth_mb'=>['Daily transfers (MiB)',0,10000000]] as $field=>[$label,$min,$max])
            <label>{{ $label }}<input type="number" name="{{ $field }}" min="{{ $min }}" max="{{ $max }}" value="{{ old($field,$settings[$field]?:($min?'':0)) }}" placeholder="Server default" @required($field!=='max_mb')>
            <small>{{ $min ? 'Maximum '.$max : 'Use 0 for unlimited' }}</small></label>
            @endforeach
            </div>
        </section>
        <section class="panel">
            <h2>Brand &amp; search</h2>
            <div class="fields">
                <label>Website name<input name="name" maxlength="32" value="{{ old('name',$settings['name']) }}" required></label>
                <label>Accent color<input name="accent" type="color" value="{{ old('accent',$settings['accent']) }}"></label>
                <label>Logo<input type="file" name="logo" accept="image/png,image/jpeg,image/webp"><small>PNG, JPG or WebP up to 256 KiB</small></label>
                @if($settings['logo'])<label class="check"><input type="checkbox" name="remove_logo" value="1"> Restore original logo</label>@endif
                <label class="wide">Page title<input name="title" maxlength="100" value="{{ old('title',$settings['title']) }}" required></label>
                <label class="wide">Description<textarea name="description" maxlength="320" required>{{ old('description',$settings['description']) }}</textarea></label>
            </div>
            <label class="check"><input type="checkbox" name="indexable" value="1" @checked(old('indexable',!$errors->any()&&$settings['indexable']))> Allow search engines to index the homepage</label>
        </section>
        <section class="panel">
            <h2>Maintenance</h2>
            <p class="hint">Pause new requests and jobs waiting to start. Existing private links remain valid until expiry.</p>
            <label class="check"><input type="checkbox" name="maintenance" value="1" @checked(old('maintenance',!$errors->any()&&$settings['maintenance']))> Enable maintenance mode</label>
            <label>Public notice<input name="notice" maxlength="220" value="{{ old('notice',$settings['notice']) }}" required></label>
        </section>
        <div class="form-actions"><a href="/admin/system">Discard changes</a><button class="button primary">Save settings</button></div>
    </form>
</main>
@endsection
