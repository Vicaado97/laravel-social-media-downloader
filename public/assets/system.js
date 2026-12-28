'use strict';
const element = id => document.getElementById(id);
function size(value) {
    if (!value) return '0 B';
    const unit = Math.min(4, Math.floor(Math.log(value) / Math.log(1024)));
    return Number((value / 1024 ** unit).toFixed(1)) + ' ' + ['B','KiB','MiB','GiB','TiB'][unit];
}
function rows(id, records, empty) {
    const table = element(id);
    table.replaceChildren();
    if (!records.length) {
        const cell = table.insertRow().insertCell();
        cell.colSpan = 6;
        cell.textContent = empty;
    }
    for (const values of records) {
        const tr = table.insertRow();
        for (const value of values) tr.insertCell().append(value ?? '—');
    }
}
function retry(job) {
    if (!job.retry) return job.status === 'failed' ? 'Unavailable' : '—';
    const button = document.createElement('button');
    button.className = 'action';
    button.textContent = 'Retry (' + (3 - job.retries) + ' left)';
    button.onclick = () => action(button, 'retry/' + job.retry);
    return button;
}
async function action(button, path) {
    button.disabled = true;
    const result = element('result');
    result.hidden = false;
    result.className = 'flash';
    result.textContent = 'Working…';
    try {
        const response = await fetch('/admin/operations/' + path, {
            method:'POST', headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('[name=csrf-token]').content}
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || 'Please try again.');
        result.textContent = data.message;
        result.className = 'flash ok';
        await refresh();
    } catch (e) {
        result.textContent = e instanceof SyntaxError ? 'Refresh the page to sign in again.' : e.message;
        result.className = 'flash failed';
    } finally { button.disabled = false; }
}
let updating = false;
async function refresh() {
    if (updating || document.hidden) return;
    updating = true;
    try {
        const response = await fetch('/admin/operations', {headers:{Accept:'application/json'}});
        if (response.status === 401) { location.replace('/admin/login'); return; }
        if (!response.ok) throw new Error();
        const data = await response.json();
        for (const id of ['stored','reserved','outgoing','disk_free']) element(id).textContent = size(data[id]);
        for (const [id,limit] of [['stored',data.storage_limit],['outgoing',data.outgoing_limit]]) {
            element(id+'-info').textContent = limit ? 'Limit ' + size(limit) : 'Unlimited';
        }
        element('reserved-info').textContent = 'In progress';
        element('disk_free-info').textContent = 'On this server';
        for (const [key, stats] of Object.entries(data.platforms)) {
            const note = element('health-'+key);
            if (!note) continue;
            const total = stats.completed + stats.failed;
            const state = stats.paused ? 'Paused' : !stats.available ? 'Unconfigured' : !total ? 'No results' :
                Math.round(100*stats.completed/total)+'% completed';
            note.textContent = state + (total ? ' · '+stats.failed+' failed' : '');
        }
        rows('jobs',data.jobs.map(job=>[job.platform,new Date(job.time).toLocaleTimeString(),job.status,
            job.processed+' / '+job.total+(job.transfer ? ' · '+size(job.transfer.bytes_per_second)+'/s' : ''),job.reason,retry(job)]),'No active or failed jobs.');
        rows('issues',data.issues.map(item=>[item.platform,item.failure || 'Delivery '+item.delivery,String(item.quantity)]),'No issues recorded.');
        element('live').textContent = 'Live · Updated '+new Date().toLocaleTimeString();
    } catch {
        element('live').textContent = 'Connection interrupted. Retrying…';
    } finally { updating = false; }
}
element('clean').onclick = () => action(element('clean'),'cleanup');
document.addEventListener('visibilitychange',refresh);
refresh();
setInterval(refresh,5000);
