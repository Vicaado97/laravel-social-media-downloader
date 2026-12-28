'use strict';

const $ = id => document.getElementById(id);
const all = selector => [...document.querySelectorAll(selector)];
const modal = $('result');
const input = $('url');
const hamburger = document.querySelector('.hamburger');
const token = document.querySelector('meta[name="csrf-token"]').content;
let generation = 0, timer, resolution, download, requestKey, profileId;

function menu(open) {
    $('menu').classList.toggle('open', open);
    hamburger.setAttribute('aria-expanded', String(open));
}
hamburger.onclick = () => menu(!$('menu').classList.contains('open'));
document.addEventListener('click', event => {
    if (!hamburger.contains(event.target)) menu(false);
});
document.addEventListener('keydown', event => { if (event.key === 'Escape') menu(false); });
function header() {
    $('header').classList.toggle('scrolled', scrollY > 30);
    const section = ['faq', 'how', 'downloader'].find(id => $(id).getBoundingClientRect().top <= 130);
    all('nav a').forEach(a => a.classList.toggle('current', a.hash === '#' + section));
}
addEventListener('scroll', header, {passive:true});
header();

function openPlatforms(term = '') {
    $('filter').value = term;
    $('filter').dispatchEvent(new Event('input'));
    $('platform-list').showModal();
    $('filter').focus();
}
all('[data-open]').forEach(button => button.onclick = () => {
    if (button.dataset.open === 'platform-list') openPlatforms();
    else $(button.dataset.open).showModal();
});
all('[data-close]').forEach(button => button.onclick = () => button.closest('dialog').close());
all('dialog').forEach(dialog => dialog.onclick = e => {
    if (e.target !== dialog) return;
    const rect = dialog.getBoundingClientRect();
    if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) dialog.close();
});
$('filter').oninput = () => {
    const term = $('filter').value.trim().toLowerCase();
    const buttons = all('[data-source]');
    buttons.forEach(b => b.hidden = !b.textContent.toLowerCase().includes(term));
    $('no-platforms').hidden = buttons.some(b => !b.hidden);
};
all('[data-platform]').forEach(b => b.onclick = () => openPlatforms(b.textContent.trim()));
all('[data-source]').forEach(b => b.onclick = () => {
    $('platform-list').close();
    $('downloader').scrollIntoView();
    input.placeholder = 'Paste a ' + b.querySelector('span:last-child').firstChild.textContent.trim() + ' link...';
    input.focus({preventScroll:true});
});

function inputState() {
    $('clear').hidden = !input.value;
    $('paste').hidden = !!input.value;
    $('link-error').hidden = true;
}
input.oninput = inputState;
$('paste').onclick = async () => {
    input.focus();
    try {
        input.value = (await navigator.clipboard.readText()).trim();
        inputState();
    } catch {
        $('link-error').textContent = 'Clipboard unavailable. Paste directly into the link box.';
        $('link-error').hidden = false;
    }
};
$('clear').onclick = () => { input.value = ''; inputState(); input.focus(); };
$('sample').onclick = () => {
    input.value = 'https://upload.wikimedia.org/wikipedia/commons/a/a9/Example.jpg';
    inputState();
    $('watermark').value = 'prefer_clean';
    $('watermark').onchange();
    input.focus();
};
for (const id of ['quality', 'watermark']) {
    $(id).onchange = () => {
        $(id + '-label').textContent = $(id).selectedOptions[0].textContent;
        if (id === 'quality') {
            all('[data-quality]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.quality === $('quality').value)));
        }
    };
    $(id).onchange();
}
all('[data-quality]').forEach(b => b.onclick = () => {
    $('quality').value = b.dataset.quality;
    $('quality').onchange();
});
inputState();

async function api(path, method = 'GET', data, key) {
    const headers = {'Accept':'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN': token};
    if (key) headers['Idempotency-Key'] = key;
    let response;
    try {
        response = await fetch('/web/' + path, {method, headers, body:JSON.stringify(data), cache:'no-store'});
    } catch {
        throw Error('Connection interrupted. Check your network and try again.');
    }
    if (response.status === 204) return;
    const body = await response.json().catch(() => ({}));
    if (!response.ok || !body.data) {
        const error = Error(body.error?.message || 'Could not reach the downloader. Please try again.');
        error.status = response.status;
        throw error;
    }
    return body.data;
}

let clock, started;
function stopClock() {
    clearInterval(clock);
    clock = null;
}
function workProgress(step, label, done = 0, total = 0, scanning = false) {
    const bar = $('progress');
    const known = !scanning && total > 1 && done < total;
    const percent = known ? Math.floor(done * 100 / total) : null;
    $('work').dataset.step = step;
    $('work-source').textContent = profileId && !download ? 'Scan profile' : 'Check link';
    $('work-label').textContent = known ? label + ' · ' + percent + '%' : label;
    if (known) {
        bar.setAttribute('aria-valuenow', percent);
        bar.firstElementChild.style.width = percent + '%';
    } else {
        bar.removeAttribute('aria-valuenow');
        bar.firstElementChild.style.removeProperty('width');
    }
    if (!clock) {
        started = performance.now();
        const tick = () => {
            const seconds = Math.floor((performance.now() - started) / 1000);
            $('elapsed').textContent = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
        };
        tick();
        clock = setInterval(tick, 1000);
    }
}
function stage(title, detail, mode = 'busy', progress = null) {
    $('result').querySelectorAll('.controlled-save').forEach(button => button.remove());
    for (const id of ['speed','background','profile-picker','profile-files','cancel-profile','refresh-profile','picker','work','cancel','save','retry','refresh-link']) $(id).hidden = true;
    $('result-title').textContent = title;
    $('message').textContent = detail;
    $('result-icon').dataset.mode = mode;
    const icon = {error:'circle-alert', ready:'circle-check', pick:'layers'}[mode] || 'cloud-download';
    $('result-icon').querySelector('use').setAttribute('href', '/assets/icons.svg#' + icon);
    if (mode === 'busy') {
        $('work').hidden = false;
        workProgress(...(progress || ['check','Checking link']));
    } else {
        stopClock();
    }
}
function fail(error, retry) {
    stage('Couldn’t finish', error.message, 'error');
    $('retry').hidden = false;
    $('retry').onclick = error.status === 419 ? () => location.reload() : retry;
    $('retry').textContent = error.status === 419 ? 'Refresh page' : 'Try again';
}
function active(id) { return id === generation && modal.open; }
modal.addEventListener('close', () => {
    ++generation;
    clearTimeout(timer);
    stopClock();
    $('save').removeAttribute('href');
    $('profile-files').replaceChildren();
});
function selected() { return all('#items input:checked').map(box => Number(box.value)); }
function delivery(group) {
    return document.querySelector('input[name="' + group + '-format"]:checked').value;
}
all('#post-delivery input').forEach(radio => radio.onchange = selection);
function selection() {
    const positions = selected();
    const video = positions.some(n => resolution.items[n-1].type === 'video');
    $('resolutions').hidden = !video;
    $('prepare').disabled = !positions.length;
    $('post-delivery').hidden = positions.length < 2;
    $('select-all').textContent = positions.length === resolution.items.length ? 'Clear all' : 'Select all';
    $('prepare').querySelector('span').textContent = positions.length > 1
        ? (delivery('post') === 'zip' ? 'Prepare ZIP · ' + positions.length + ' items' : 'Prepare ' + positions.length + ' files')
        : positions.length ? 'Download ' + resolution.items[positions[0]-1].type : 'Choose an item';
    requestKey = null;
}
$('select-all').onclick = () => {
    const choose = selected().length < resolution.items.length;
    all('#items input').forEach(box => box.checked = choose);
    selection();
};
function picker() {
    const name = document.querySelector('[data-source="' + resolution.platform + '"] span:last-child')?.firstChild.textContent.trim() || resolution.platform;
    stage(name + ' · ' + resolution.items.length + (resolution.items.length === 1 ? ' item' : ' items'), 'Select the media you want to save.', 'pick');
    $('picker').hidden = false;
    $('paging').hidden = !resolution.page;
    if (resolution.page) updatePageControls();
    $('items').replaceChildren();
    for (const item of resolution.items) {
        const label = document.createElement('label');
        label.className = 'item';
        const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        icon.classList.add('icon');
        const use = document.createElementNS(icon.namespaceURI, 'use');
        use.setAttribute('href','/assets/icons.svg#' + (item.type === 'video' ? 'video' : 'image'));
        icon.append(use);
        const text = document.createElement('span');
        text.textContent = item.position + '. ' + ({image:'Photo', video:'Video', gif:'GIF'}[item.type] || 'Media');
        const small = document.createElement('small');
        small.textContent = {clean:'Verified clean source', present:'Watermark present'}[item.watermark] || 'Watermark status unknown';
        text.append(small);
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.checked = true;
        box.value = item.position;
        box.onchange = selection;
        label.append(icon, text, box);
        addPreviewRow(label,item);
    }
    selection();
}
async function resolveLink() {
    const id = ++generation;
    download = null;
    profileId = null;
    stage('Checking link…', 'Looking for photos and videos.');
    if (!modal.open) modal.showModal();
    try {
        const data = await api('resolve', 'POST', {
            url:input.value.trim(), rights_confirmed:true, quality:'max', watermark:$('watermark').value
        });
        if (!active(id)) return;
        resolution = data;
        picker();
    } catch (error) {
        if (active(id)) fail(error, resolveLink);
    }
}
$('link-form').onsubmit = event => { event.preventDefault(); if (typeof isProfile === 'function' && isProfile(input.value.trim())) offerProfile(); else resolveLink(); };

function bytes(size) {
    return size > 1048576 ? (size / 1048576).toFixed(1) + ' MB' : Math.ceil(size / 1024) + ' KB';
}
function appendFile(list, file, jobId) {
    const row = $('file-row').content.firstElementChild.cloneNode(true);
    row.href = file.file_url;
    row.download = file.filename;
    row.setAttribute('aria-label', 'Download ' + file.filename);
    const ext = file.filename.split('.').pop().toUpperCase();
    const video = ['MP4','WEBM','MOV','MKV'].includes(ext);
    row.querySelector('use').setAttribute('href', '/assets/icons.svg#' + (video ? 'video' : 'image'));
    row.querySelector('b').textContent = file.filename;
    row.querySelector('small').textContent = ext + ' · ' + bytes(file.bytes);
    list.append(row);
    controlledSave(row, file, jobId);
}
async function watch(id, data) {
    if (!active(id)) return;
    try {
        const job = data || await api('downloads/' + download);
        if (!active(id)) return;
        if (job.status === 'completed') {
            $('refresh-link').textContent = job.files?.length ? 'Refresh private links' : 'Refresh private link';
            if (job.files?.length) {
                stage('Your files are ready', job.files.length + ' files · ' + bytes(job.bytes) + '. Tap a file to save it. Links last up to 5 minutes.', 'ready');
                const list = $('profile-files');
                list.replaceChildren();
                job.files.forEach(file => appendFile(list, file, job.id));
                list.hidden = $('refresh-link').hidden = false;
                return;
            }
            stage('Your download is ready', job.filename + ' · ' + bytes(job.bytes) + '. This private link lasts up to 5 minutes.', 'ready');
            $('save').href = job.file_url;
            $('save').download = job.filename;
            controlledSave($('save'), job, job.id);
            $('save').hidden = $('refresh-link').hidden = false;
            return;
        }
        if (job.status === 'failed') {
            fail(Error(job.error?.message || 'Unable to prepare the file.'), () => retryDownload(download));
            return;
        }
        const queued = job.status === 'queued';
        const packing = job.format === 'zip' && job.processed === job.total;
        const detail = queued ? 'Your selection is queued. You can leave this window.' :
            packing ? 'All selected files are prepared. Creating your ZIP archive.' :
            job.total === 1 ? 'Your file is being prepared.' : 'You can reopen this job from Downloads.';
        const label = queued ? 'Waiting for a worker' : packing ? 'Creating ZIP' : job.total === 1 ?
            'Processing file' : job.processed + ' of ' + job.total + ' files prepared';
        stage(queued ? 'In the queue' : packing ? 'Finishing up…' : 'Preparing files…', detail, 'busy',
            ['prepare', label, job.processed, queued ? 0 : job.total]);
        showTransfer(job.transfer);
        $('cancel').hidden = false;
        timer = setTimeout(() => watch(id), 2000);
    } catch (error) {
        if (active(id)) fail(error, [404,410].includes(error.status) ? resolveLink : () => watch(id));
    }
}
$('refresh-link').onclick = () => watch(generation);
$('prepare').onclick = async function prepare() {
    const id = ++generation;
    const positions = selected();
    const format = positions.length > 1 ? delivery('post') : 'file';
    const quality = $('resolutions').hidden ? 'max' : $('quality').value;
    requestKey ||= Array.from(crypto.getRandomValues(new Uint32Array(4))).join('-');
    stage('Starting download…', 'Sending your selection to the download queue.', 'busy', ['prepare','Submitting selection']);
    try {
        const job = await api('downloads', 'POST', {resolution_id:resolution.id, positions, quality, format}, requestKey);
        trackJob(job.id);
        if (!active(id)) return;
        download = job.id;
        watch(id, job);
    } catch (error) {
        if (active(id)) fail(error, [404,410].includes(error.status) ? resolveLink : prepare);
    }
};
$('cancel').onclick = async function cancel() {
    const id = ++generation;
    clearTimeout(timer);
    stage('Cancelling…', 'Removing the download.', 'busy', ['prepare','Cancelling']);
    try {
        await api('downloads/' + download, 'DELETE');
        if (active(id)) modal.close();
    } catch (error) {
        if (active(id)) fail(error, cancel);
    }
};
