<div class="metrics user-totals">
    @foreach([''=>'All users','active'=>'Active','pending'=>'Pending','blocked'=>'Blocked'] as $id=>$label)
        <a class="panel metric {{ request('status','')===$id ? 'selected' : '' }}" href="/admin/telegram/users{{ $id?'?status='.$id:'' }}"><div>{{ $label }}</div><strong>{{ $id?($counts[$id]??0):$counts->sum() }}</strong></a>
    @endforeach
</div>
<section class="panel member-list">
    <h2>Telegram users</h2>
    <p>People appear after messaging this bot. Search by name, username or complete Telegram ID.</p>
    <form class="filter-row" method="get" action="/admin/telegram/users">
        <input type="search" aria-label="Search users" placeholder="Name, username or ID" maxlength="80" name="q" value="{{ request('q') }}">
        <select name="status" aria-label="Status"><option value="">All statuses</option>
            @foreach(['active','pending','blocked'] as $status)<option value="{{ $status }}" @selected(request('status')===$status)>{{ ucfirst($status) }}</option>@endforeach
        </select>
        <button class="button primary">Search</button>
        @if(request()->filled('q') || request()->filled('status'))<a class="quiet" href="/admin/telegram/users">Clear</a>@endif
    </form>
    @forelse($members as $member)
        @php
            $title = $member->display_name ?: ($member->username ? '@'.$member->username : 'User #'.$member->id);
            $limit = $member->daily_limit ?? $settings->daily_limit;
        @endphp
        <article class="person">
            <div class="name">
                <span class="badge">{{ mb_strtoupper(mb_substr($title,0,1)) }}</span>
                <div><strong>{{ $title }}</strong><small>{{ $member->username ? '@'.$member->username.' · ' : '' }}ID {{ $member->chat_id }}</small></div>
            </div>
            <span class="tag {{ $member->status==='active'?'completed':($member->status==='blocked'?'failed':'queued') }}">{{ ucfirst($member->status) }}</span>
            <div>{{ $member->usedToday() }} / {{ $limit ?: '∞' }} today<small>{{ $member->delivered }} delivered · {{ $member->requests }} requests</small></div>
            <div>Last seen<small>{{ $member->last_seen_at->format('d M, H:i') }} UTC</small></div>
            <div class="member-actions">
                @if($member->status !== 'active')
                    <button type="button" data-status="active" data-id="{{ $member->id }}" class="quiet">{{ $member->status==='pending'?'Approve':'Unblock' }}</button>
                @endif
                @if($member->status !== 'blocked')
                    <button type="button" class="quiet danger" data-status="blocked" data-id="{{ $member->id }}">Block</button>
                @endif
                <button type="button" class="button secondary" data-manage="{{ $member->id }}" data-title="{{ $title }}" data-state="{{ $member->status }}" data-limit="{{ $member->daily_limit }}" data-denied="{{ implode(',',$member->denied ?? []) }}">Manage</button>
            </div>
        </article>
    @empty
        <div class="empty-state"><span class="badge"><x-icon name="users"/></span>
            <h2>{{ $configured?'No matching users':'Connect your bot first' }}</h2>
            <p>{{ $configured?'Try a different filter or ask a user to send /start in a private chat.':'Once a bot is connected, new private conversations will appear here.' }}</p>
            @if(!$configured)<a href="/admin/telegram" class="button primary">Bot settings</a>@endif
        </div>
    @endforelse
    @if($members->hasPages())
        <div class="paging">@if($members->previousPageUrl())<a href="{{ $members->previousPageUrl() }}">← Previous</a>@endif
        <span>Page {{ $members->currentPage() }} of {{ $members->lastPage() }}</span>
        @if($members->nextPageUrl())<a href="{{ $members->nextPageUrl() }}">Next →</a>@endif</div>
    @endif
</section>
<dialog id="member" class="panel" aria-labelledby="member-title">
    <form id="member-settings">
        <div class="heading"><h2 id="member-title"></h2><button type="button" aria-label="Close" class="square" id="close-member"><x-icon name="x"/></button></div>
        <div class="limits">
            <label>Account status<select id="member-status"><option value="active">Active</option><option value="pending">Pending</option><option value="blocked">Blocked</option></select></label>
            <label>Daily limit<input type="number" min="0" max="10000" id="member-limit" placeholder="Default · {{ $settings->daily_limit ?: 'Unlimited' }}"></label>
        </div>
        <small>Leave blank to use the bot default. Enter 0 for unlimited requests.</small>
        <h3>Platform access</h3>
        <small>Disabled platforms stay off for everyone. Switches below apply to this person.</small>
        <div class="personal-grid">
            @foreach($sources as $source)
                @php($id=$source['id'])
                <label>{{ $names[$id] ?? ucfirst($id) }}<input type="checkbox" class="switch" role="switch" data-personal="{{ $id }}" @disabled(in_array($id,$disabled,true))></label>
            @endforeach
        </div>
        <p class="warning" role="alert" id="member-error" hidden></p>
        <button class="button primary">Save user access</button>
    </form>
</dialog>
