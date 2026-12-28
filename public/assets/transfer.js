'use strict';

// The same job can mint a fresh five-minute link while its prepared file exists.
function controlledSave(link, file, jobId) {
    if (!file.bytes || (!window.showSaveFilePicker && file.bytes > 64 * 1024 ** 2)) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'controlled-save';
    button.textContent = 'Save with pause & resume';
    button.onclick = () => saveInChunks(file, jobId);
    link.after(button);
}

async function saveInChunks(file, jobId) {
    const dialog = $('transfer'), pause = $('pause-save'), info = $('save-info'), bar = $('save-bar');
    const chunks = [];
    let stream, controller, resume, paused = false, cancelled = false;
    let offset = 0, url = file.file_url, elapsed = 0, failures = 0;
    if (window.showSaveFilePicker) {
        try {
            const handle = await window.showSaveFilePicker({suggestedName: file.filename});
            stream = await handle.createWritable();
        } catch (error) {
            if (error.name !== 'AbortError') toast('Use the regular save button for this device.');
            return;
        }
    }
    const report = () => {
        const speed = Math.round(offset / Math.max(.01, elapsed / 1000));
        info.textContent = (paused ? 'Paused · ' : '') + bytes(offset) + ' of ' + bytes(file.bytes) +
            (speed && !paused ? ' · ' + bytes(speed) + '/s · ' + Math.ceil((file.bytes-offset)/speed) + 's left' : '');
    };
    const toggle = () => {
        paused = !paused;
        pause.textContent = paused ? 'Resume' : 'Pause';
        if (!paused) resume?.();
        report();
    };
    pause.onclick = toggle;
    pause.hidden = false;
    pause.textContent = 'Pause';
    $('stop-save').textContent = 'Cancel transfer';
    $('save-name').textContent = file.filename;
    bar.max = file.bytes;
    bar.value = 0;
    dialog.onclose = () => { cancelled = true; controller?.abort(); resume?.(); };
    dialog.showModal();
    report();
    try {
        while (offset < file.bytes) {
            if (paused) await new Promise(resolve => { resume = resolve; });
            if (cancelled) return;
            // Finish the current block on pause, so its bytes never need to be requested twice.
            const end = Math.min(offset + 4 * 1024 ** 2, file.bytes) - 1;
            const started = performance.now();
            controller = new AbortController();
            const options = {headers:{Range:'bytes='+offset+'-'+end},signal:controller.signal,cache:'no-store'};
            let block;
            try {
                let response = await fetch(url, options);
                if (response.status === 403) {
                    const job = await api('downloads/'+jobId);
                    url = (file.position ? job.files.find(item=>item.position===file.position) : job)?.file_url;
                    if (!url) throw new Error('This download has expired.');
                    response = await fetch(url, options);
                }
                if (response.status === 429) throw new Error('Transfer limit reached. Try again later.');
                const range = 'bytes '+offset+'-'+end+'/'+file.bytes;
                if (!(response.status === 206 && response.headers.get('Content-Range') === range) &&
                    !(response.status === 200 && offset === 0 && end+1 === file.bytes)) {
                    await response.body?.cancel();
                    throw new Error('File unavailable. Reopen Downloads to check the link.');
                }
                block = await response.arrayBuffer();
                if (block.byteLength !== end - offset + 1) throw new TypeError('Interrupted');
                failures = 0;
            } catch (err) {
                if (cancelled) return;
                if (!(err instanceof TypeError)) throw err;
                if (++failures <= 2) {
                    info.textContent = 'Connection interrupted. Retrying…';
                    await new Promise(resolve=>setTimeout(resolve, 700 * failures));
                } else {
                    if (!paused) toggle();
                    info.textContent = 'Connection interrupted. Resume to continue from '+bytes(offset)+'.';
                    failures = 0;
                }
                continue;
            }
            if (cancelled) return;
            if (stream) await stream.write(block); else chunks.push(block);
            elapsed += performance.now() - started;
            offset = end + 1;
            bar.value = offset;
            report();
        }
        if (cancelled) return;
        if (stream) {
            await stream.close();
            stream = null;
        } else {
            const anchor = document.createElement('a');
            anchor.download = file.filename;
            anchor.href = URL.createObjectURL(new Blob(chunks));
            anchor.click();
            setTimeout(()=>URL.revokeObjectURL(anchor.href), 60000);
        }
        info.textContent = 'Transfer complete · ' + bytes(offset);
    } catch (error) {
        if (!cancelled) info.textContent = error.message;
    } finally {
        if (stream) await stream.abort().catch(()=>{});
        if (!cancelled) {
            pause.hidden = true;
            $('stop-save').textContent = 'Close';
        }
    }
}
