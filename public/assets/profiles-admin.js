'use strict';

const field = id => document.getElementById(id);
async function save(remove) {
    const form = field('profile-settings');
    const status = field('feedback');
    const payload = {
        remove, provider_key:field('provider').value.trim(),
        web:field('web').checked, api:field('api').checked, telegram:field('telegram').checked,
        page_limit:Number(field('pages').value),daily_budget:Number(field('budget').value)
    };
    field('provider').value = '';
    status.hidden = true;
    form.querySelectorAll('button').forEach(b => b.disabled = true);
    try {
        const result = await fetch('/admin/profiles', {
            method:'POST', body:JSON.stringify(payload),
            headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}
        });
        if ([401,419].includes(result.status)) return location.assign('/admin/login');
        const body = await result.json().catch(() => ({}));
        if (!result.ok || !body.ok) throw Error(Object.values(body.errors || {}).flat()[0] || 'Could not save. Please retry.');
        sessionStorage.setItem('profilesSaved','1');
        location.reload();
    } catch (error) {
        status.textContent = error.message;
        status.className = 'problem';
        status.hidden = false;
    } finally {
        form.querySelectorAll('button').forEach(b => b.disabled = false);
    }
}
field('profile-settings').onsubmit = event => { event.preventDefault(); save(false); };
field('remove')?.addEventListener('click', () => {
    if (confirm('Remove the key and disable all profile downloads?')) save(true);
});
if (sessionStorage.getItem('profilesSaved')) {
    sessionStorage.removeItem('profilesSaved');
    field('feedback').textContent = 'Profile settings saved.';
    field('feedback').hidden = false;
    setTimeout(() => field('feedback').hidden = true, 3000);
}
