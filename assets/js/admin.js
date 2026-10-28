(() => {
    'use strict';
    const panel = document.querySelector('#cwv-public-dns');
    if (!panel) return;
    panel.hidden = false;
    const checking = panel.querySelector('[data-dns-checking]');
    const failed = panel.querySelector('[data-dns-failed]');
    const playground = panel.querySelector('[data-dns-playground]');
    const unknown = panel.querySelector('[data-dns-unknown]');
    const check = async () => {
        checking.hidden = false;
        failed.hidden = true;
        playground.hidden = true;
        unknown.hidden = true;
        const controller = new AbortController();
        const deadline = setTimeout(() => controller.abort(), 10000);
        try {
            const response = await fetch(smoothCWV.ajax, {
                method: 'POST', credentials: 'same-origin', signal: controller.signal,
                body: new URLSearchParams({action: 'smooth_cwv_public_dns', nonce: panel.dataset.nonce})
            });
            if (!response.ok) throw new Error('DNS check unavailable');
            const result = await response.json();
            if (!result.success || ![true, false, null].includes(result.data?.public_dns)) throw new Error('Invalid DNS result');
            playground.hidden = result.data.playground !== true;
            failed.hidden = !playground.hidden || result.data.public_dns !== false;
            unknown.hidden = result.data.public_dns !== null;
        } catch {
            unknown.hidden = false;
        } finally {
            clearTimeout(deadline);
            checking.hidden = true;
        }
    };
    check();
})();

(() => {
    'use strict';
    document.querySelectorAll('.smooth-cwv-picker').forEach(picker => {
        const input = picker.querySelector('[role="combobox"]');
        const target = picker.querySelector('[name="target"]');
        const list = picker.querySelector('[role="listbox"]');
        const status = picker.querySelector('[role="status"]');
        let items = [];
        let selectedUrl = status.textContent;
        let active = -1;
        let timer;
        let controller;
        let sequence = 0;
        const close = () => {
            clearTimeout(timer);
            controller?.abort();
            sequence++;
            list.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            active = -1;
            status.textContent = target.value ? selectedUrl : smoothCWV.selectPage;
        };
        const highlight = index => {
            active = index;
            [...list.children].forEach((option, i) => option.setAttribute('aria-selected', String(i === index)));
            input.setAttribute('aria-activedescendant', list.children[index].id);
            list.children[index].scrollIntoView({block: 'nearest'});
        };
        const choose = index => {
            const item = items[index];
            if (!item) return;
            input.value = item.label;
            target.value = item.id;
            selectedUrl = item.url;
            input.setCustomValidity('');
            close();
            status.textContent = item.url;
        };
        const search = async term => {
            controller?.abort();
            controller = new AbortController();
            const request = controller;
            const current = ++sequence;
            const deadline = setTimeout(() => request.abort(), 10000);
            status.textContent = smoothCWV.searching;
            try {
                const body = new URLSearchParams({action: 'smooth_cwv_search', nonce: smoothCWV.searchNonce, term});
                const response = await fetch(smoothCWV.ajax, {method: 'POST', credentials: 'same-origin', body, signal: request.signal});
                if (!response.ok) throw new Error('Search unavailable');
                const result = await response.json();
                if (!result.success || !Array.isArray(result.data)) throw new Error('Invalid results');
                if (current !== sequence || document.activeElement !== input) return;
                items = result.data;
                active = -1;
                input.removeAttribute('aria-activedescendant');
                list.replaceChildren();
                items.forEach((item, index) => {
                    const option = document.createElement('li');
                    option.id = `cwv-option-${index}`;
                    option.setAttribute('role', 'option');
                    option.setAttribute('aria-selected', 'false');
                    const label = document.createElement('strong');
                    label.textContent = item.label;
                    const url = document.createElement('span');
                    url.textContent = item.url;
                    option.append(label, url);
                    option.addEventListener('pointerdown', event => event.preventDefault());
                    option.addEventListener('click', () => choose(index));
                    list.append(option);
                });
                list.hidden = items.length === 0;
                input.setAttribute('aria-expanded', String(items.length > 0));
                status.textContent = items.length ? smoothCWV.selectPage : smoothCWV.noResults;
            } catch {
                if (current === sequence) {
                    list.hidden = true;
                    input.setAttribute('aria-expanded', 'false');
                    status.textContent = smoothCWV.searchError;
                }
            } finally { clearTimeout(deadline); }
        };
        input.addEventListener('input', () => {
            close();
            target.value = '';
            input.setCustomValidity(smoothCWV.selectPage);
            status.textContent = smoothCWV.searching;
            timer = setTimeout(() => search(input.value.trim()), 250);
        });
        input.addEventListener('focus', () => search(target.value ? '' : input.value.trim()));
        input.addEventListener('blur', close);
        input.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Escape') { close(); return; }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (list.hidden) { search(target.value ? '' : input.value.trim()); return; }
                highlight(active < 0 ? (event.key === 'ArrowDown' ? 0 : items.length - 1) : (active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length);
            }
            if (event.key === 'Enter' && !list.hidden) {
                event.preventDefault();
                if (active >= 0) choose(active);
            }
        });
        picker.closest('form').addEventListener('submit', event => {
            if (!target.value) {
                event.preventDefault();
                input.setCustomValidity(smoothCWV.selectPage);
                input.reportValidity();
            }
        });
    });
    const pagesForm = document.querySelector('#cwv-pages');
    if (pagesForm) {
        const confirmation = pagesForm.querySelector('[name="confirm_delete_pages"]');
        pagesForm.querySelector('#current-page-selector')?.addEventListener('keydown', event => {
            if (event.key !== 'Enter') return;
            event.preventDefault();
            const url = new URL(pagesForm.action);
            url.searchParams.set('paged', event.currentTarget.value);
            window.location.assign(url);
        });
        pagesForm.addEventListener('submit', event => {
            confirmation.value = '';
            if (event.defaultPrevented) return;
            const bottom = event.submitter?.id === 'doaction2';
            pagesForm.querySelector('[name="bulk_source"]').value = bottom ? 'bottom' : 'top';
            const operation = pagesForm.querySelector(bottom ? '[name="action2"]' : '[name="action"]').value;
            if (!['run_tests', 'delete'].includes(operation)) return;
            // Core handles an empty selection; the server validates it as well.
            if (!pagesForm.querySelector('[name="page_ids[]"]:checked')) return;
            if (operation === 'delete') {
                if (!window.confirm(pagesForm.dataset.deleteConfirm)) { event.preventDefault(); return; }
                confirmation.value = '1';
            }
            if (event.submitter) { event.submitter.disabled = true; event.submitter.setAttribute('aria-busy', 'true'); }
        });
    }
    document.querySelectorAll('.smooth-cwv-form').forEach(form => {
        form.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            if (form.dataset.confirm) {
                const confirmation = form.querySelector('[name="confirm_clear_logs"]');
                if (confirmation) confirmation.value = '';
                if (!window.confirm(form.dataset.confirm)) { event.preventDefault(); return; }
                if (confirmation) confirmation.value = '1';
            }
            const button = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
            if (button) { button.disabled = true; button.setAttribute('aria-busy', 'true'); }
        });
    });
    const active = [...document.querySelectorAll('[data-report-id]')].filter(row => ['queued', 'running'].includes(row.dataset.status));
    if (!active.length) return;
    let failures = 0;
    const showStopped = () => {
        const notice = document.createElement('div');
        notice.className = 'notice notice-warning inline';
        notice.setAttribute('role', 'status');
        const text = document.createElement('p');
        text.textContent = smoothCWV.pollError;
        notice.append(text);
        document.querySelector('.smooth-cwv-pages, .smooth-cwv-table-scroll')?.before(notice);
    };
    const poll = async () => {
        if (document.hidden) { setTimeout(poll, 5000); return; }
        const body = new URLSearchParams({action: 'smooth_cwv_status', nonce: smoothCWV.nonce});
        active.forEach(row => body.append('ids[]', row.dataset.reportId));
        try {
            const response = await fetch(smoothCWV.ajax, {method: 'POST', credentials: 'same-origin', body});
            if (response.status === 403) { showStopped(); return; }
            if (!response.ok) throw new Error('Status request failed');
            const result = await response.json();
            if (!result.success) throw new Error('Status unavailable');
            failures = 0;
            if (active.some(row => result.data[row.dataset.reportId] && result.data[row.dataset.reportId] !== row.dataset.status)) {
                // Preserve selected bulk actions and a URL the administrator is editing.
                const input = document.querySelector('#cwv-url');
                const selected = pagesForm?.querySelector('[name="page_ids[]"]:checked');
                if (!selected && (!input || input.value === input.defaultValue)) { window.location.reload(); return; }
            }
        } catch { failures++; }
        if (failures < 5) setTimeout(poll, 5000);
        else showStopped();
    };
    setTimeout(poll, 5000);
})();

(() => {
    const privacy = document.querySelector('#cwv-privacy');
    const button = document.querySelector('#cwv-guest');
    const status = document.querySelector('#cwv-auth-status');
    if (!privacy || !button || !status) return;
    let busy = false;
    privacy.addEventListener('change', () => { button.disabled = busy || !privacy.checked; });
    button.addEventListener('click', async () => {
        if (!privacy.checked || busy) return;
        busy = true;
        button.disabled = true;
        status.textContent = smoothCWV.authWaiting;
        const request = async (step) => {
            const response = await fetch(smoothCWV.ajax, {
                method: 'POST', credentials: 'same-origin', signal: AbortSignal.timeout(35000),
                body: new URLSearchParams({action: 'smooth_cwv_guest', nonce: smoothCWV.authNonce, step, privacy: '1'})
            });
            const result = await response.json();
            if (!response.ok || !result.success) throw new Error(result.data?.message || smoothCWV.authError);
            return result.data;
        };
        try {
            await request('start');
            for (let attempt = 0; attempt < 30; attempt++) {
                const result = await request('poll');
                if (result.connected) { location.reload(); return; }
                await new Promise(resolve => setTimeout(resolve, 2000));
            }
            throw new Error(smoothCWV.authError);
        } catch (error) {
            status.textContent = error.message || smoothCWV.authError;
            busy = false;
            button.disabled = !privacy.checked;
        }
    });
})();
