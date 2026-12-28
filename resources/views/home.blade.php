@extends('layout')
@push('head')
    <link rel="stylesheet" href="/assets/home.css?v=2">
    <script src="/assets/home.js?v=4" defer></script>
    <link rel="stylesheet" href="/assets/library.css">
    <script src="/assets/profiles.js?v=4" defer></script>
    <script src="/assets/library.js" defer></script>
    <script src="/assets/transfer.js" defer></script>
@endpush
@section('content')
@php
$site = \App\Models\ServiceSetting::settings();
$names = ['tiktok'=>'TikTok','instagram'=>'Instagram','facebook'=>'Facebook','x'=>'X (Twitter)','reddit'=>'Reddit','pinterest'=>'Pinterest','snapchat'=>'Snapchat','bluesky'=>'Bluesky','vimeo'=>'Vimeo','youtube'=>'YouTube','vk'=>'VK','ok'=>'OK','rutube'=>'RuTube','dailymotion'=>'Dailymotion','bilibili'=>'Bilibili','giphy'=>'GIPHY','newgrounds'=>'Newgrounds'];
$featured = ['instagram','tiktok','facebook','x','pinterest','reddit','snapchat'];
@endphp
<header class="site-header" id="header">
    <div class="wrap navigation">
        <x-brand/>
        <nav id="menu" aria-label="Main">
            <a class="current" href="#downloader">Downloader</a>
            <button data-open="platform-list">Platforms <x-icon name="chevron-down"/></button>
            <button type="button" id="open-history">Downloads <span id="task-count" hidden></span></button>
            <a href="#how">How it works</a><a href="#faq">FAQ</a>
        </nav>
        <button class="tg-button" data-open="telegram"><x-icon name="brand-telegram"/>Telegram bot</button>
        <button class="hamburger square" aria-label="Menu" aria-expanded="false" aria-controls="menu"><x-icon name="menu"/></button>
    </div>
</header>
<main>
    <section id="downloader" class="hero">
        <div class="clouds"></div>
        <div aria-hidden="true" class="orbit">
            @foreach(['instagram','tiktok','x','facebook','pinterest','reddit'] as $app)
                <div class="float tile-{{ $loop->index }}"><x-social :name="$app"/></div>
            @endforeach
            <svg class="trail t-left" viewBox="0 0 220 275" fill="none"><path d="M199 16C97 12 21 32 46 64S123 39 76 39C30 39 7 138 71 179C126 213 168 174 144 159S83 191 153 258"/></svg>
            <svg class="trail t-right" viewBox="0 0 220 275" fill="none"><path d="M43 13C84 45 122 3 101 4C67 5 115 73 164 89S199 182 146 186C95 190 68 154 86 151S138 205 57 246"/></svg>
        </div>
        <div class="intro">
            <h1>Social media<br><span>downloader<svg viewBox="0 0 49 50" fill="none" aria-hidden="true"><path d="m5 24 7-19m6 27L37 13M25 43l19-5"/></svg></span></h1>
            <p class="lead">Save videos, photos, GIFs and carousels from your favorite platforms.</p>
            @if($site['maintenance'])<p role="status" class="notice">{{ $site['notice'] }}</p>@endif
            <form class="link-form" id="link-form" @if($site['maintenance']) inert @endif>
                <div class="search-bar">
                    <div class="field">
                        <x-icon name="link-2" class="chain"/>
                        <input type="url" inputmode="url" name="url" id="url" placeholder="{{ $profilesEnabled ? 'Paste a post or profile link...' : 'Paste your link here...' }}" aria-label="Public post link" autocomplete="off" maxlength="2048" required>
                        <button type="button" id="paste"><x-icon name="clipboard"/><span>Paste</span></button>
                        <button type="button" class="square" id="clear" hidden aria-label="Clear link"><x-icon name="x"/></button>
                    </div>
                    <button class="button primary" type="submit" id="resolve" @disabled($site['maintenance'])><x-icon name="download"/>Download</button>
                </div>
                <p role="alert" class="notice" id="link-error" hidden></p>
                <div class="options">
                    <label><x-icon name="sliders-horizontal"/><span id="quality-label">Best quality</span><x-icon name="chevron-down"/>
                        <select aria-label="Video quality" id="quality">
                            <option value="max">Best quality</option>
                            @foreach([2160,1440,1080,720,480,360] as $q)<option value="{{ $q }}">{{ $q }}p{{ $q===2160?' · 4K':'' }}</option>@endforeach
                        </select>
                    </label>
                    <i></i>
                    <label><x-icon name="layers"/><span id="watermark-label">Prefer clean</span><x-icon name="chevron-down"/>
                        <select aria-label="Watermark preference" id="watermark">
                            <option value="prefer_clean">Prefer clean</option>
                            <option value="clean_only">Watermark-free only</option>
                            <option value="source">Source version</option>
                        </select>
                    </label>
                    <i></i>
                    <button type="button" id="sample"><x-icon name="circle-play"/>Try example</button>
                </div>
                <p class="permission">By clicking Download, you confirm you have permission to save this media.</p>
            </form>
            <noscript>Enable JavaScript to check links and save files.</noscript>
        </div>
    </section>

    <section class="wrap platforms" id="platforms" aria-labelledby="sources-heading">
        <h2 id="sources-heading">Supported platforms</h2>
        <div class="logos">
            @foreach($featured as $app)
                <button data-platform="{{ $app }}"><x-social :name="$app"/>{{ $names[$app] }}</button>
            @endforeach
            <button data-open="platform-list" class="more"><span>+{{ count($sources)-count($featured) }}</span>View all</button>
        </div>
    </section>

    <section class="steps" id="how">
        <div class="wrap">
            <div class="eyebrow">How it works</div>
            <h2>From link to file in three steps</h2>
            <div class="step-list">
                <article><div class="step-art art-url"><span><x-icon name="link-2"/>https://...<b><x-icon name="copy"/></b></span><x-icon name="mouse-pointer-2"/></div>
                    <h3>1. Copy the post link</h3><p>Open a public post you can save. Tap Share, then Copy link, and paste it above.</p></article>
                <article><div class="step-art art-choice"><span><x-icon name="video"/>1080p <b><x-icon name="check"/></b></span><span><x-icon name="images"/>Photos <b><x-icon name="check"/></b></span></div>
                    <h3>2. Choose what to save</h3><p>Select your preferred video quality. For a carousel, pick individual items or keep them all.</p></article>
                <article><div class="step-art art-save"><div><x-icon name="folder-down"/><b><x-icon name="check"/></b></div></div>
                    <h3>3. Download your files</h3><p>Save files one at a time or download them together in a ZIP archive.</p></article>
            </div>
            <div class="bot-strip">
                <x-social name="telegram"/>
                <div><h3>Prefer Telegram?</h3><p>Send a link in a private chat and choose a quality right there.</p></div>
                <button class="button" data-open="telegram">Telegram bot <x-icon name="arrow-up-right"/></button>
            </div>
        </div>
    </section>
    <section class="wrap questions" id="faq">
        <div><div class="eyebrow">FAQ</div><h2>Frequently asked<br>questions</h2></div>
        <div>
        @foreach([
            'Can I download a whole profile?' => 'If enabled by the site owner, paste a public Instagram or TikTok profile link and choose photos, videos or both. Save individual files or download ZIP parts. Only save content with permission. Instagram may show only recent posts, and page limits apply.',
            'What links can I use?' => 'Use a direct public post or supported file link. Private content and login pages are unavailable. A supported platform may still restrict individual posts.',
            'Can I save photos from a carousel?' => 'Yes. Choose the photos or videos you want after checking the link. Choose individual files for separate download buttons, or save everything together in a ZIP.',
            'Can I download a video without a watermark?' => 'Prefer clean looks for a verified clean source first. Watermark-free only rejects unverified media. The downloader adds no branding and keeps any marks already embedded in a file.',
            'Which video quality should I choose?' => 'Best quality keeps the original file. A resolution such as 720p caps the shorter side of the frame. Lower settings can save space, and smaller originals stay at their native size.',
            'How long do download links last?' => 'Signed links last up to five minutes. Completed exports are held for '.config('media.file_minutes').' minutes, then scheduled for deletion. Keep your link private.',
            'Why did my download fail?' => 'A post might be restricted, deleted or too large. Try a public post, select fewer items, or retry later if a service is busy.',
        ] as $q=>$a)
            <details><summary>{{ $q }}<x-icon name="plus"/></summary><p>{{ $a }}</p></details>
        @endforeach
        </div>
    </section>
</main>
<footer class="wrap"><x-brand/><span>© {{ date('Y') }} {{ $site['name'] }}</span><a href="#downloader">Back to top ↑</a></footer>

<dialog id="platform-list" aria-labelledby="platform-heading">
    <button class="close square" aria-label="Close" data-close><x-icon name="x"/></button>
    <h2 id="platform-heading">Supported platforms</h2>
    <p>Check which link types this server accepts. Availability varies by post.</p>
    <label class="search-platform"><x-icon name="search"/><input id="filter" type="search" placeholder="Search platforms" aria-label="Search platforms"></label>
    <div class="directory">
    @foreach($sources as $source)
        @php
            $app = $source['id'];
            $routes = in_array($app, $site['disabled'], true) ? [] : array_keys(array_filter($source['routes']));
            $hint = !$routes ? 'Disabled on this server' : ($routes === ['direct'] ? 'Direct file link only' : ($app === 'mastodon' ? 'mastodon.social posts' : implode(', ', $source['media'])));
        @endphp
        <button data-source="{{ $app }}" @disabled(!$routes)><x-social :name="$app"/><span>{{ $names[$app] ?? ucfirst($app) }}<small>{{ $hint }}</small></span></button>
    @endforeach
    </div>
    <p id="no-platforms" hidden>No matching platforms.</p>
</dialog>
<dialog id="telegram" aria-labelledby="telegram-heading">
    <button class="close square" aria-label="Close" data-close><x-icon name="x"/></button>
    <x-social name="telegram"/><h2 id="telegram-heading">{{ $site['name'] }} on Telegram</h2>
    <p>Send a public link in a private chat. Check the detected platform and tap a quality to confirm you have permission. For galleries and profiles, choose separate files or a ZIP archive.</p>
    @if($botUrl)
        <a href="{{ $botUrl }}" class="button primary" target="_blank" rel="noopener">Open Telegram <x-icon name="arrow-up-right"/></a>
    @else
        <p class="notice">The bot isn’t connected on this server yet. You can download here in the meantime.</p>
        <button data-close class="button primary">Use web downloader</button>
    @endif
</dialog>
<dialog id="result" aria-labelledby="result-title">
    <button class="close square" aria-label="Close" data-close><x-icon name="x"/></button>
    <div id="result-icon"><x-icon name="cloud-download"/></div>
    <h2 id="result-title">Checking link…</h2>
    <p id="message" role="status"></p>
    <div id="picker" hidden>
        <div id="paging" hidden><button id="back-page">Previous</button><span id="page-count"></span><button id="next-page">Next posts</button></div>
        <div class="choice-header"><b>Choose items</b><button id="select-all" type="button">Select all</button></div>
        <div id="items"></div>
        <div id="resolutions"><b>Video quality</b>
            <div class="qualities">
                @foreach(['max','2160','1440','1080','720','480','360'] as $q)
                    <button data-quality="{{ $q }}" aria-pressed="false">{{ $q==='max'?'Best':$q.'p' }}</button>
                @endforeach
            </div>
            <small>Up to the selected quality. Smaller videos keep their original size.</small>
        </div>
        @include('delivery-choice', ['group' => 'post'])
        <button class="button primary" id="prepare"><x-icon name="download"/><span>Download</span></button>
    </div>
    <div id="profile-picker" data-enabled="{{ $profilesEnabled?'1':'0' }}" hidden>
        <div class="media-selector" role="group" aria-label="Media type">
            <button type="button" data-selection="both" aria-pressed="true">All media</button>
            <button type="button" data-selection="photos" aria-pressed="false"><x-icon name="image"/>Photos</button>
            <button type="button" data-selection="videos" aria-pressed="false"><x-icon name="video"/>Videos</button>
        </div>
        @include('delivery-choice', ['group' => 'profile'])
        <button type="button" class="button secondary" id="browse-profile"><x-icon name="layers"/>Choose specific posts</button>
        <button type="button" class="button primary" id="start-profile"><x-icon name="download"/>Prepare download</button>
    </div>
    <template id="file-row">
        <a class="file-row" download><x-icon name="image"/><span><b></b><small></small></span><x-icon name="download"/></a>
    </template>
    <div id="profile-files" aria-label="Download files" hidden></div>
    <button class="button secondary" id="cancel-profile" hidden>Cancel and delete export</button>
    <button class="button secondary" id="refresh-profile" hidden>Refresh private links</button>
    <div id="work" hidden>
        <div class="work-meta">
            <b id="work-label">Working…</b>
            <span id="elapsed" aria-label="Elapsed time"></span>
        </div>
        <div id="progress" role="progressbar" aria-labelledby="work-label" aria-valuemin="0" aria-valuemax="100"><span></span></div>
        <div class="work-steps" aria-hidden="true">
            <span id="work-source">Check link</span><span>Prepare</span><span>Ready</span>
        </div>
    </div>
    <p id="speed" hidden></p>
    <button id="background" class="button primary" hidden>Continue in background</button>
    <button id="cancel" class="button secondary" hidden>Cancel download</button>
    <a class="button primary" id="save" download hidden><x-icon name="download"/>Save to device</a>
    <button class="button secondary" id="refresh-link" hidden>Refresh private link</button>
    <button class="button primary" id="retry" hidden>Try again</button>
</dialog>
<dialog id="transfer" aria-labelledby="save-title">
    <h2 id="save-title">Save with controls</h2>
    <p id="save-name"></p>
    <progress id="save-bar" value="0" max="1"></progress>
    <p id="save-info" role="status"></p>
    <button id="pause-save" class="button primary">Pause</button>
    <button data-close id="stop-save">Cancel transfer</button>
</dialog>
<dialog id="preview" aria-labelledby="preview-title">
    <button class="close square" aria-label="Close preview" data-close><x-icon name="x"/></button>
    <h2 id="preview-title">Media preview</h2>
    <p id="preview-status" role="status"></p><img alt="" id="preview-img" hidden>
</dialog>
<dialog id="history" aria-labelledby="history-title">
    <button class="close square" aria-label="Close history" data-close><x-icon name="x"/></button>
    <h2 id="history-title">Your downloads</h2>
    <p>Recent jobs from this browser session. Reopen any available job for fresh links.</p>
    <div class="history-tools"><button id="notify-me">Enable notifications</button><button id="refresh-history">Refresh</button></div>
    <div id="history-list"></div><p id="history-note" role="status"></p>
</dialog>
<button type="button" id="job-toast" aria-live="polite" hidden></button>
@endsection
