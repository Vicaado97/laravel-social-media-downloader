'use strict';

const byId = id => document.getElementById(id);
const all = s => [...document.querySelectorAll(s)];
const csrf = document.querySelector('meta[name="csrf-token"]').content;
let feedbackTimer;

function notify(message, error = false) {
    const box = byId('feedback');
    box.textContent = message;
    box.classList.toggle('problem', error);
    box.hidden = false;
    clearTimeout(feedbackTimer);
    feedbackTimer = setTimeout(() => box.hidden = true, error ? 10000 : 3000);
}

function confirmAction(question, detail) {
    const dialog = byId('confirm');
    byId('question').textContent = question;
    byId('detail').textContent = detail;
    dialog.returnValue = '';
    dialog.showModal();
    return new Promise(resolve => dialog.onclose = () => resolve(dialog.returnValue === 'ok'));
}

async function post(path, payload) {
    let response;
    try {
        response = await fetch('/admin/telegram/' + path, {
            method:'POST', cache:'no-store',
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':csrf},
            body:JSON.stringify(payload)
        });
    } catch {
        throw Error('Connection lost. Refresh to check whether the change was saved.');
    }
    if ([401,419].includes(response.status)) {
        location.assign('/admin/login');
        throw Error('Sign in again.');
    }
    const data = await response.json().catch(() => ({}));
    if (!response.ok || (!data.ok && !data.checks)) {
        const detail = Object.values(data.errors || {}).flat()[0];
        throw Error(detail || (response.status === 429 ? 'Too many changes. Please wait a minute.' :
            response.status === 409 ? data.message : 'Could not save this change. Refresh and try again.'));
    }
    return data;
}

const saved = sessionStorage.getItem('telegramNotice');
if (saved) {
    sessionStorage.removeItem('telegramNotice');
    notify(saved);
}
function reload(message) {
    sessionStorage.setItem('telegramNotice',message);
    location.reload();
}

async function connection(action, token) {
    if (action === 'disconnect' && !await confirmAction('Disconnect this bot?', 'Droply will remove its webhook and saved credentials. Your user rules and settings will be kept.')) return;
    const controls = all('.connection button:not(:disabled)');
    controls.forEach(b => b.disabled = true);
    notify(action === 'check' ? 'Checking Telegram…' : 'Contacting Telegram…');
    try {
        const result = await post('connection',{action, token});
        if (result.checks) {
            const output = byId('check-results');
            output.hidden = false;
            output.replaceChildren();
            for (const [label, ok] of Object.entries(result.checks)) {
                const line = document.createElement('div');
                line.className = ok ? 'success' : 'danger';
                line.textContent = (ok ? '✓ ' : '× ') + label;
                output.append(line);
            }
            const good = Object.values(result.checks).every(Boolean);
            notify(good ? 'Connection verified.' : 'One or more checks failed.',!good);
        } else {
            reload({connect:'Bot connected.',disconnect:'Bot disconnected.',repair:'Webhook registered.'}[action]);
        }
    } catch (error) {
        notify(error.message,true);
    } finally {
        controls.forEach(b => b.disabled = false);
    }
}

byId('connect')?.addEventListener('submit', event => {
    event.preventDefault();
    const token = byId('bot-token').value.trim();
    byId('bot-token').value = '';
    connection('connect',token);
});
byId('replace')?.addEventListener('click', () => {
    byId('connect').hidden = !byId('connect').hidden;
    byId('bot-token').value = '';
    if (!byId('connect').hidden) byId('bot-token').focus();
});
all('[data-connection]').forEach(button => button.onclick = () => connection(button.dataset.connection));

byId('enabled')?.addEventListener('change',async event => {
    const button = event.target;
    button.disabled = true;
    try {
        if (!button.checked && !await confirmAction('Pause the bot?', 'This stops Telegram downloads for everyone. Your website and API stay available.')) {
            button.checked = true;
            return;
        }
        await post('settings',{enabled:button.checked});
        reload(button.checked ? 'Bot resumed.' : 'Bot paused.');
    } catch (error) {
        button.checked = !button.checked;
        notify(error.message,true);
    } finally { button.disabled = false; }
});
byId('preferences')?.addEventListener('submit', async event => {
    event.preventDefault();
    const button = event.target.querySelector('button');
    button.disabled = true;
    try {
        await post('settings',{
            daily_limit:Number(byId('daily').value), max_mb:Number(byId('upload').value),
            welcome:byId('welcome').value.trim(), approval:byId('approval').checked,
            allow_links:byId('allow-links').checked
        });
        reload('Settings saved.');
    } catch (error) { notify(error.message,true); }
    finally { button.disabled = false; }
});

byId('filter-platform')?.addEventListener('input', event => {
    const q = event.target.value.trim().toLowerCase();
    all('.platform-option').forEach(label => label.hidden = !label.dataset.name.includes(q));
    byId('none').hidden = !!document.querySelector('.platform-option:not([hidden])');
});

async function platformChange(source, allowed, control) {
    const controls = all('[data-platform], [data-everyone]');
    controls.forEach(item => item.disabled = true);
    try {
        await post('settings',{platform:source,allowed});
        if (source === 'all') all('[data-platform]').forEach(item => item.checked = allowed);
        notify('Platform settings saved.');
    } catch (error) {
        if (control) control.checked = !allowed;
        notify(error.message,true);
    } finally { controls.forEach(item => item.disabled = false); }
}
all('[data-platform]').forEach(box => box.onchange = () => platformChange(box.dataset.platform,box.checked,box));
all('[data-everyone]').forEach(button => button.onclick = async () => {
    const allow = button.dataset.everyone === 'true';
    if (await confirmAction(allow?'Allow all platforms?':'Disable all platforms?', 'This affects every platform, including those hidden by the search. Individual restrictions stay in place.')) {
        platformChange('all',allow);
    }
});

all('[data-status]').forEach(button => button.onclick = async () => {
    const block = button.dataset.status === 'blocked';
    if (block && !await confirmAction('Block this user?', 'They will lose access to new downloads and existing temporary links. Files already sent cannot be recalled.')) return;
    button.disabled = true;
    try {
        await post('users/' + button.dataset.id, {status:button.dataset.status});
        reload(block ? 'User blocked.' : 'User activated.');
    } catch (error) { notify(error.message,true); button.disabled = false; }
});
let selected;
all('[data-manage]').forEach(button => button.onclick = () => {
    selected = button.dataset;
    byId('member-title').textContent = selected.title;
    byId('member-limit').value = selected.limit;
    byId('member-status').value = selected.state;
    byId('member-error').hidden = true;
    const denied = selected.denied.split(',');
    all('[data-personal]').forEach(box => box.checked = !box.disabled && !denied.includes(box.dataset.personal));
    byId('member').showModal();
});
byId('close-member')?.addEventListener('click', () => byId('member').close());
byId('member-settings')?.addEventListener('submit', async event => {
    event.preventDefault();
    const limit = byId('member-limit').value;
    const before = selected.denied.split(',');
    // Preserve individual choices hidden under a global ban.
    const denied = all('[data-personal]').filter(box => box.disabled ? before.includes(box.dataset.personal) : !box.checked).map(box => box.dataset.personal);
    const button = event.target.querySelector('.primary');
    button.disabled = true;
    try {
        await post('users/' + selected.manage, {status:byId('member-status').value,
            daily_limit:limit === '' ? null : Number(limit),denied});
        reload('User access saved.');
    } catch (error) {
        byId('member-error').textContent = error.message;
        byId('member-error').hidden = false;
    } finally { button.disabled = false; }
});
