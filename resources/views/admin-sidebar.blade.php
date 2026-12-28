<aside>
    <x-brand/>
    <nav aria-label="Dashboard sections">
        <a href="/admin#overview" @class(['active'=>request()->routeIs('admin.overview')])><x-icon name="layout-dashboard"/>Overview</a>
        <a href="/admin#activity"><x-icon name="activity"/>Activity</a>
        <a href="/admin#services"><x-icon name="server"/>Services</a>
        <a href="/admin/telegram" @class(['active'=>request()->routeIs('admin.telegram')])><x-icon name="brand-telegram"/>Telegram</a>
        <a href="/admin/profiles" @class(['active'=>request()->routeIs('admin.profiles')])><x-icon name="folder-down"/>Profiles</a>
        <a href="/admin/system" @class(['active'=>request()->routeIs('admin.system')])><x-icon name="server"/>System controls</a>
        <a href="/" target="_blank" rel="noopener"><x-icon name="arrow-up-right"/>Downloader</a>
    </nav>
    @if(request()->routeIs('admin.overview'))
        <a class="mobile-admin" href="/admin/telegram"><x-icon name="brand-telegram"/>Telegram</a>
    @else
        <a class="mobile-admin" href="/admin"><x-icon name="layout-dashboard"/>Overview</a>
    @endif
    <form method="post" action="{{ route('admin.logout') }}">
        @csrf
        <div class="identity"><strong>Administrator</strong><span>{{ $email }}</span></div>
        <button aria-label="Sign out"><x-icon name="log-out"/> Sign out</button>
    </form>
</aside>
