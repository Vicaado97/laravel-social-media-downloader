'use strict';

let pages = [], currentPage = 0, browseInput;
const tracked = new Set();
let historyTimer, toastTimer, historyLoading = false;
const nameOf = key => document.querySelector('[data-source="'+key+'"] span:last-child')?.firstChild.textContent.trim() || key;
function showTransfer(transfer) {
    $('background').hidden = false;
    if (!transfer?.bytes_per_second) return;
    const eta = transfer.seconds_left;
    $('speed').textContent = bytes(transfer.received) + (transfer.total ? ' of ' + bytes(transfer.total) : '') +
        ' · ' + bytes(transfer.bytes_per_second) + '/s' + (eta ? ' · about ' + eta + 's left for this file' : '');
    $('speed').hidden = false;
}
function addPreviewRow(label,item) {
    const row=document.createElement('div');
    row.className='preview-row';
    if (item.post) {
        const last=$('items').lastElementChild;
        if (!last || last.dataset.post !== String(item.post)) {
            const toggle = document.createElement('button');
            toggle.className='toggle-post';
            toggle.textContent='Post '+item.post+' · Toggle all';
            toggle.onclick=()=>{
                const boxes=all('#items [data-post="'+item.post+'"] input');
                const check=boxes.some(box=>!box.checked);
                boxes.forEach(box=>box.checked=check);
                selection();
            };
            $('items').append(toggle);
        }
        row.dataset.post=item.post;
    }
    const button=document.createElement('button');
    button.textContent='Preview';
    button.setAttribute('aria-label','Preview item '+item.position);
    button.onclick=()=>{
        const img=$('preview-img');
        img.hidden=true;
        $('preview-status').textContent='Preparing a thumbnail…';
        $('preview-title').textContent=(item.type==='video'?'Video still':'Preview')+' · '+item.position;
        img.alt='Preview of item '+item.position;
        img.onload=()=>{ img.hidden=false; $('preview-status').textContent=''; };
        img.onerror=()=>{ $('preview-status').textContent='Preview unavailable. You can still select this item.'; };
        img.src='/web/previews/'+resolution.id+'/'+item.position;
        $('preview').showModal();
    };
    row.append(label,button);
    $('items').append(row);
}
function rememberSelection() {
    if (resolution.page) resolution.checked=selected();
}
function renderPage(index) {
    currentPage=index;
    resolution=pages[index];
    picker();
    if(resolution.checked) {
        all('#items input').forEach(box=>box.checked=resolution.checked.includes(Number(box.value)));
        selection();
    }
}
function updatePageControls(){
    $('page-count').textContent='Page '+resolution.page;
    $('back-page').disabled=currentPage===0;
    $('next-page').disabled=!resolution.next;
    $('message').textContent=(resolution.items.length?'Choose items on this page.':'No matching media on this page.')+
        (resolution.skipped?' '+resolution.skipped+' unavailable posts.':'')+
        (resolution.limited?' This is the last available page.':'');
}
async function loadPage(next) {
    const id=++generation;
    stage('Reading profile…','Looking for public posts.');
    try{
        const result=await api('profiles/browse','POST',{...browseInput,next});
        if(!active(id))return;
        pages.push(result);
        renderPage(pages.length-1);
    }catch(error){
        if(active(id))fail(error,()=>pages.length?renderPage(currentPage):offerProfile());
        if(active(id) && pages.length) $('retry').textContent='Back to posts';
    }
}
$('browse-profile').onclick=()=>{
    pages=[];
    browseInput={url:input.value.trim(),selection:document.querySelector('[data-selection][aria-pressed=true]').dataset.selection,
        watermark:$('watermark').value,rights_confirmed:true};
    document.querySelector('input[name="post-format"][value="'+delivery('profile')+'"]').checked=true;
    loadPage();
};
$('back-page').onclick=()=>{ rememberSelection(); renderPage(currentPage-1); };
$('next-page').onclick=()=>{
    rememberSelection();
    if(pages[currentPage+1])renderPage(currentPage+1);
    else loadPage(resolution.next);
};

function toast(text) {
    clearTimeout(toastTimer);
    $('job-toast').textContent=text;
    $('job-toast').hidden=false;
    toastTimer=setTimeout(()=>$('job-toast').hidden=true,8500);
}
function trackJob(id){
    tracked.add(id);
    scheduleHistory();
}
function scheduleHistory(){
    clearTimeout(historyTimer);
    historyTimer=setTimeout(refreshHistory,5000);
}
function reopen(row) {
    $('history').close();
    const id=++generation;
    download=row.kind==='downloads'?row.id:null;
    profileId=download?null:row.id;
    stage('Opening download…','Checking the latest status.');
    modal.showModal();
    if(download)watch(id);else checkProfile(id);
}
async function retryDownload(jobId) {
    const id=++generation;
    stage('Retrying…','Checking the source again.');
    try{
        const job=await api('downloads/'+jobId+'/retry','POST',{});
        trackJob(job.id);
        if(active(id)){download=job.id; watch(id);}
    }catch(error){
        if(active(id)) fail(error,()=>{ modal.close(); input.focus(); });
        if(active(id)) $('retry').textContent='Return to link box';
    }
}
function drawHistory(rows) {
    const list=$('history-list');
    const scroll=list.scrollTop;
    list.replaceChildren();
    $('history-note').textContent=rows.length?'':'No recent downloads in this session.';
    for(const row of rows) {
        const entry=document.createElement('div');
        const view=document.createElement('button');
        const detail=document.createElement('small');
        const remove=document.createElement('button');
        view.textContent=nameOf(row.platform)+(row.kind==='profiles'?' profile':'')+' · '+row.status;
        detail.textContent=({file:'File',files:'Separate files',zip:'ZIP archive'}[row.format]||row.format)+
            ' · '+new Date(row.created_at).toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'})+
            ' · Expires in '+Math.max(0,Math.ceil((Date.parse(row.expires_at)-Date.now())/60000))+' min';
        view.append(detail);
        view.onclick=()=>reopen(row);
        remove.textContent=['processing','queued'].includes(row.status)?'Cancel':'Delete';
        remove.onclick=async()=>{
            if(!confirm('Remove this job and all of its files?'))return;
            remove.disabled=true;
            try{
                await api(row.kind+'/'+row.id,'DELETE');
                tracked.delete(row.id);
                await refreshHistory();
            }catch(error){$('history-note').textContent=error.message;remove.disabled=false;}
        };
        entry.append(view,remove);
        list.append(entry);
    }
    list.scrollTop=scroll;
}
async function refreshHistory(){
    if(historyLoading)return;
    historyLoading=true;
    try {
        const rows=await api('history');
        const activeRows=rows.filter(row=>['queued','processing'].includes(row.status));
        $('task-count').textContent=activeRows.length;
        $('task-count').hidden=!activeRows.length;
        for(const row of rows){
            if(activeRows.includes(row))tracked.add(row.id);
            else if(tracked.delete(row.id)) {
                const title=nameOf(row.platform)+' · '+({partial:'Some files ready',completed:'Download ready',failed:'Download failed'}[row.status]||row.status);
                if(!modal.open && !$('history').open)toast(title+' · View downloads');
                if(document.hidden && window.Notification?.permission==='granted'){
                    try { new Notification(title,{tag:row.id}); }catch{}
                }
            }
        }
        if($('history').open)drawHistory(rows);
        if(activeRows.length)scheduleHistory();
    }catch(error){
        $('history-note').textContent=error.message;
        if(tracked.size)scheduleHistory();
    }finally{historyLoading=false;}
}
function openHistory(){
    $('job-toast').hidden=true;
    $('history').showModal();
    if (!historyLoading) refreshHistory();
}
$('background').onclick=()=>{modal.close();toast('Preparing in background · View downloads');};
$('open-history').onclick=$('job-toast').onclick=openHistory;
$('refresh-history').onclick=refreshHistory;
$('notify-me').hidden=!window.Notification || !isSecureContext;
function notificationStatus(){
    $('notify-me').textContent={granted:'Notifications enabled',denied:'Notifications blocked',default:'Enable notifications'}[window.Notification?.permission]||'Notifications unavailable';
    $('notify-me').disabled=window.Notification?.permission!=='default';
}
$('notify-me').onclick=async()=>{await Notification.requestPermission();notificationStatus();};
notificationStatus();
document.addEventListener('visibilitychange',()=>{if(!document.hidden)refreshHistory();});
refreshHistory();
