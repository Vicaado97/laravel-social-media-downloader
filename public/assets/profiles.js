'use strict';

// Reuse the downloader modal, CSRF client and generation guard from home.js.
let profileId;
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
    profileId = null;
    const enabled = $('profile-picker').dataset.enabled === '1';
    stage('Profile download', enabled ?
        'Select what you have permission to save. Public posts will be grouped into ZIP parts. Instagram may show only recent posts. Private and restricted posts are skipped.' :
        'Profile downloads are off on this server. You can still paste a single post link.', 'pick');
    $('profile-picker').hidden = !enabled;
    modal.showModal();
}
all('[data-selection]').forEach(button => button.onclick = async () => {
    const id = ++generation;
    stage('Starting profile export…','Checking profile permissions.');
    try {
        const result = await api('profiles','POST',{
            url:input.value.trim(),selection:button.dataset.selection,rights_confirmed:true,
            quality:$('quality').value,watermark:$('watermark').value
        });
        if (!active(id)) return;
        profileId = result.id;
        checkProfile(id);
    } catch (error) {
        if (active(id)) fail(error, offerProfile);
    }
});

async function checkProfile(id) {
    if (!active(id)) return;
    try {
        const data = await api('profiles/' + profileId);
        if (!active(id)) return;
        const busy = data.status === 'processing';
        const parts = data.parts.filter(p => p.file_url);
        const count = parts.reduce((sum,p) => sum + p.items,0);
        const heading = {processing:'Collecting media…',failed:'No files ready',completed:'Profile export ready',partial:'Partial profile export'};
        const detail = [quantity(data.pages, 'page') + ' checked', quantity(count, 'file') + ' ready', quantity(data.skipped_posts, 'post') + ' skipped'].join(' · ');
        const missing = data.skipped_files ? ' · ' + quantity(data.skipped_files, 'file') + ' unavailable' : '';
        stage(heading[data.status],detail + missing + '. ' + (data.note || 'Only publicly available media is included.'),busy?'busy':parts.length?'ready':'error');
        const list = $('profile-files');
        list.hidden = false;
        list.replaceChildren();
        for (const part of data.parts) {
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
        }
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
