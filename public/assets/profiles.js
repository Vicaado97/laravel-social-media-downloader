'use strict';

// Reuse the downloader modal, CSRF client and generation guard from home.js.
function quantity(n, noun) { return n + ' ' + noun + (n === 1 ? '' : 's'); }
function isProfile(url) {
    try {
        const source = new URL(url);
        const instagram = ['www.instagram.com','instagram.com'].includes(source.hostname) &&
            /^\/[a-z0-9_.]+\/?$/i.test(source.pathname);
        const tiktok = ['tiktok.com','www.tiktok.com','m.tiktok.com'].includes(source.hostname) &&
            /^\/@[a-z0-9_.]+\/?$/i.test(source.pathname);
        return instagram || tiktok;
    } catch { return false; }
}

function offerProfile() {
    download = null;
    profileId = null;
    const enabled = $('profile-picker').dataset.enabled === '1';
    const name = new URL(input.value.trim()).hostname.endsWith('instagram.com') ? 'Instagram' : 'TikTok';
    stage(name + ' profile', enabled ?
        'Choose photos, videos or both. Only public posts you have permission to save are eligible. Some posts may be unavailable.' :
        'Profile downloads are off on this server. You can still paste a single post link.', 'pick');
    $('profile-picker').hidden = !enabled;
    if (!modal.open) modal.showModal();
}
all('[data-selection]').forEach(button => button.onclick = () => {
    all('[data-selection]').forEach(choice => choice.setAttribute('aria-pressed', String(choice === button)));
});
$('start-profile').onclick = async () => {
    const id = ++generation;
    const selection = document.querySelector('[data-selection][aria-pressed="true"]').dataset.selection;
    stage('Starting profile export…','Checking profile permissions.', 'busy', ['check', 'Checking permissions']);
    $('work-source').textContent = 'Scan profile';
    try {
        const result = await api('profiles','POST',{
            url:input.value.trim(), selection, format:delivery('profile'), rights_confirmed:true,
            quality:$('quality').value,watermark:$('watermark').value
        });
        trackJob(result.id);
        if (!active(id)) return;
        profileId = result.id;
        checkProfile(id);
    } catch (error) {
        if (active(id)) fail(error, offerProfile);
    }
};

async function checkProfile(id) {
    if (!active(id)) return;
    try {
        const data = await api('profiles/' + profileId);
        if (!active(id)) return;
        const busy = data.status === 'processing';
        const parts = data.parts.filter(p => p.status === 'completed');
        const count = parts.reduce((sum,p) => sum + p.items,0);
        const heading = {processing:'Collecting media…',failed:'No files ready',completed:'Profile export ready',partial:'Partial profile export'};
        const detail = [quantity(data.pages, 'page') + ' checked', quantity(count, 'file') + ' ready', quantity(data.skipped_posts, 'post') + ' skipped'].join(' · ');
        const missing = data.skipped_files ? ' · ' + quantity(data.skipped_files, 'file') + ' unavailable' : '';
        const processed = data.parts.reduce((sum,p) => sum + p.processed, 0);
        const total = data.parts.reduce((sum,p) => sum + p.total, 0);
        const progress = data.scanning ? ['check', 'Scanning public posts'] :
            ['prepare', processed + ' of ' + total + ' files prepared', processed, total];
        stage(heading[data.status],detail + missing + '. ' + (data.note || 'Only publicly available media is included.'),
            busy ? 'busy' : parts.length ? 'ready' : 'error', progress);
        const list = $('profile-files');
        const scroll = list.scrollTop;
        list.hidden = false;
        list.replaceChildren();
        for (const part of data.parts) {
            if (part.files?.length) {
                part.files.forEach(file => appendFile(list, file, part.id));
                continue;
            }
            const node = document.createElement(part.file_url ? 'a':'p');
            if (part.file_url) {
                node.href = part.file_url;
                node.download = part.filename;
                node.className = 'button primary';
                node.textContent = 'Download ZIP ' + part.part + ' · ' + quantity(part.items, 'file') + ' · ' + bytes(part.bytes);
            } else {
                node.textContent = 'Part ' + part.part + ' · ' + (part.error?.message || part.status);
            }
            list.append(node);
            if (part.file_url) controlledSave(node, part, part.id);
            if (!busy && part.status === 'failed') {
                const retry = document.createElement('button');
                retry.textContent = 'Retry part ' + part.part;
                retry.className = 'toggle-post';
                retry.onclick = async () => {
                    retry.disabled = true;
                    try {
                        await api('downloads/'+part.id+'/retry','POST',{});
                        trackJob(data.id);
                        if (active(id)) checkProfile(id);
                    } catch (error) {
                        if (active(id)) node.textContent = error.message;
                        retry.disabled = false;
                    }
                };
                list.append(retry);
            }
        }
        list.scrollTop = scroll;
        if (busy) showTransfer(data.parts.find(part => part.transfer)?.transfer);
        $('cancel-profile').hidden = !busy;
        $('refresh-profile').hidden = busy || !parts.length;
        if (busy) timer = setTimeout(() => checkProfile(id),3000);
    } catch (error) {
        if (active(id)) fail(error,() => checkProfile(id));
    }
}
$('refresh-profile').onclick = () => checkProfile(generation);
$('cancel-profile').onclick = async () => {
    const id = ++generation;
    clearTimeout(timer);
    try {
        await api('profiles/' + profileId,'DELETE');
        if (active(id)) modal.close();
    } catch (error) {
        if (active(id)) fail(error, () => checkProfile(id));
    }
};
