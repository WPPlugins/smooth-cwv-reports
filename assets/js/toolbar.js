(() => {
    const link = document.querySelector('#wp-admin-bar-smooth-cwv-run > a');
    if (!link) return;
    let busy = false;
    let queued = false;
    link.setAttribute('aria-live', 'polite');
    link.addEventListener('click', async (event) => {
        if (queued) return;
        event.preventDefault();
        if (busy) return;
        busy = true;
        link.textContent = smoothCWVToolbar.waiting;
        link.setAttribute('aria-disabled', 'true');
        try {
            const response = await fetch(smoothCWVToolbar.ajax, {
                method: 'POST', credentials: 'same-origin', signal: AbortSignal.timeout(15000),
                body: new URLSearchParams({action: 'smooth_cwv_run', nonce: smoothCWVToolbar.nonce, target: smoothCWVToolbar.target})
            });
            const data = await response.json();
            if (!response.ok || !data.success) throw new Error(data.data?.message || smoothCWVToolbar.error);
            queued = true;
            link.textContent = smoothCWVToolbar.queued;
        } catch (error) {
            // The link remains useful after a failure: its destination contains a standard POST form.
            queued = true;
            link.textContent = error.message || smoothCWVToolbar.error;
        } finally {
            busy = false;
            link.removeAttribute('aria-disabled');
        }
    });
})();
