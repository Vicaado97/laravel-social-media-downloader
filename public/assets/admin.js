'use strict';

const byId = id => document.getElementById(id);
const number = new Intl.NumberFormat('en');
const cap = value => value.charAt(0).toUpperCase() + value.slice(1);
const platform = value => ({x:'X', tiktok:'TikTok', youtube:'YouTube', vk:'VK', giphy:'GIPHY'}[value] || cap(value));
const bytes = value => {
    if (!Number.isFinite(Number(value)) || value === null) return 'Unknown';
    const i = value > 0 ? Math.min(4, Math.floor(Math.log2(value)/10)) : 0;
    return Number((value / (1024 ** i)).toFixed(i === 0 ? 0 : 1)) + ' ' + ['B','KB','MB','GB','TB'][i];
};
function el(tag, text = '', cls = '') {
    const node = document.createElement(tag);
    node.textContent = text;
    node.className = cls;
    return node;
}
function render(data) {
    for (const key of ['requests','completed','failed']) byId(key).textContent = number.format(data[key]);
    byId('bytes').textContent = bytes(data.bytes);
    const graph = byId('chart');
    const max = Math.max(1, ...data.series.map(x => x.value));
    const skip = Math.ceil(data.series.length / 7);
    graph.replaceChildren();
    byId('chart-info').textContent = data.requests ? 'Hover or focus a bar for the exact count.' : 'No requests in this time range.';
    data.series.forEach(({label, value}, i) => {
        const column = el('div', '', 'column');
        column.tabIndex = 0;
        const tip = label + ' · ' + number.format(value) + (value === 1 ? ' request' : ' requests');
        column.setAttribute('aria-label', tip);
        column.onfocus = column.onmouseenter = () => byId('chart-info').textContent = tip;
        const bar = el('div', '', 'bar');
        bar.style.height = Math.max(1, value / max * 96) + '%';
        if (!value) bar.style.background = '#d6e4fa';
        column.append(bar);
        if (i % skip === 0) column.append(el('small', label));
        graph.append(column);
    });
    const platforms = byId('platforms');
    platforms.replaceChildren();
    if (!data.platforms.length) platforms.append(el('p','No platform activity yet.'));
    for (const item of data.platforms) {
        const row = el('div','','platform');
        const progress = el('progress');
        progress.max = data.requests || 1;
        progress.value = item.total;
        row.append(el('span',platform(item.platform)),progress,el('b',number.format(item.total)));
        platforms.append(row);
    }
    byId('recent').replaceChildren();
    byId('empty').hidden = !!data.recent.length;
    for (const job of data.recent) {
        const row = el('tr');
        const state = el('td');
        state.append(el('span',cap(job.status),'tag ' + job.status));
        const issue = job.failure ? cap(job.failure.toLowerCase().replaceAll('_', ' ')) :
            ({uploaded:'Sent to Telegram',link:'Link sent',partial:'Partially delivered',mixed:'Files and links sent',failed:'Delivery failed',blocked:'Restricted'}[job.delivery] || '—');
        row.append(el('td', platform(job.platform)), el('td', job.channel === 'api' ? 'API' : cap(job.channel)), state,
            el('td', job.bytes ? bytes(job.bytes) : '—'), el('td', issue), el('td', job.created_at.slice(5,16)));
        byId('recent').append(row);
    }
    byId('health').replaceChildren();
    for (const [name, status] of Object.entries(data.services)) {
        const unit = el('div');
        const ok = ['Online','Writable','Recent run','Configured','Synchronous'].includes(status);
        unit.append(el('span',name),el('strong',status,ok ? 'ok' : 'check'));
        byId('health').append(unit);
    }
    byId('capacity').textContent = 'Queue depth · ' + (data.backlog ?? 'Unknown') + '     /     Free storage · ' + bytes(data.free_bytes);
    byId('updated').textContent = 'Updated ' + new Date(data.updated).toLocaleTimeString() + ' · Refreshes every 30 seconds';
}

let pending;
async function refresh() {
    pending?.abort();
    pending = new AbortController();
    const current = pending;
    const params = new URLSearchParams(['days','channel','status'].map(id => [id,byId(id).value]));
    byId('refresh').disabled = true;
    try {
        const res = await fetch('/admin/stats?' + params, {cache:'no-store', headers:{Accept:'application/json'},signal:current.signal});
        if (res.status === 401) return location.replace('/admin/login');
        if (!res.ok) throw Error();
        render(await res.json());
    } catch (err) {
        if (err.name !== 'AbortError') byId('updated').textContent = 'Could not refresh. Check your connection or retry.';
    } finally {
        if (current === pending) byId('refresh').disabled = false;
    }
}
for (const select of document.querySelectorAll('select')) select.onchange = refresh;
byId('refresh').onclick = refresh;
const navigation = document.querySelectorAll('nav a[href^="/admin#"]');
function highlight() {
    for (const link of navigation) link.classList.toggle('active', link.hash === (location.hash || '#overview'));
}
addEventListener('hashchange', highlight);
highlight();
refresh();
setInterval(() => { if (!document.hidden && !byId('refresh').disabled) refresh(); }, 30000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
