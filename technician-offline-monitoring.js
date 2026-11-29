(function () {
    const offline = window.TechnicianOffline;
    const form = document.getElementById('monitoringForm');
    const modal = document.getElementById('monitoringModal');
    if (!offline || !form || !modal) return;

    const technician = window.PCAA_TECHNICIAN;
    const statusBar = document.createElement('div');
    statusBar.id = 'technicianOfflineStatus';
    statusBar.setAttribute('role', 'status');
    statusBar.setAttribute('aria-live', 'polite');
    statusBar.style.cssText = 'position:fixed;top:0;left:0;right:0;z-index:2000;padding:8px 14px;background:#1b4332;color:#fff;display:flex;gap:12px;align-items:center;justify-content:space-between;font-size:14px;';
    const barButtonStyle = 'border:1px solid #fff;background:transparent;color:#fff;border-radius:4px;padding:3px 9px;';
    statusBar.innerHTML = '<span></span><div style="display:flex;gap:8px;">'
        + '<button type="button" data-role="sync" style="' + barButtonStyle + '">Sync now</button>'
        + '<button type="button" data-role="discard" style="' + barButtonStyle + 'display:none;">Discard rejected</button>'
        + '</div>';
    document.body.prepend(statusBar);

    const statusText = statusBar.querySelector('span');
    const syncButton = statusBar.querySelector('[data-role="sync"]');
    const discardButton = statusBar.querySelector('[data-role="discard"]');
    let restoringDraft = false;
    let autosaveTimer;
    let syncing = false;
    let lastSyncError = '';
    let lastSyncSuccess = false;
    let syncAgain = false;
    let retryTimer;
    const RETRY_MS = 15000;

    /* Styled notification. Sits above the modal layer, so it is seen even while a
     * modal is still fading out. */
    function showToast(type, title, message) {
        const colors = {
            success: { bg: '#ecfdf3', border: '#1b4332', accent: '#1b7f4b', icon: '\u2705' },
            info: { bg: '#eff6ff', border: '#1d4ed8', accent: '#1d4ed8', icon: '\uD83D\uDCBE' },
            warning: { bg: '#fffbeb', border: '#b45309', accent: '#b45309', icon: '\u26A0\uFE0F' }
        }[type] || {};
        let holder = document.getElementById('technicianToastHolder');
        if (!holder) {
            holder = document.createElement('div');
            holder.id = 'technicianToastHolder';
            holder.style.cssText = 'position:fixed;top:56px;left:50%;transform:translateX(-50%);z-index:3000;width:min(92vw,440px);display:flex;flex-direction:column;gap:10px;pointer-events:none;';
            document.body.appendChild(holder);
        }
        const toast = document.createElement('div');
        toast.setAttribute('role', type === 'warning' ? 'alert' : 'status');
        toast.style.cssText = 'pointer-events:auto;display:flex;gap:12px;align-items:flex-start;padding:14px 16px;border-radius:12px;'
            + 'background:' + colors.bg + ';border:1px solid ' + colors.border + '33;border-left:6px solid ' + colors.accent + ';'
            + 'box-shadow:0 10px 28px rgba(0,0,0,.22);color:#1f2937;opacity:0;transform:translateY(-12px);'
            + 'transition:opacity .25s ease,transform .25s ease;';
        const icon = document.createElement('div');
        icon.textContent = colors.icon;
        icon.style.cssText = 'font-size:26px;line-height:1;';
        const body = document.createElement('div');
        body.style.cssText = 'flex:1;min-width:0;';
        const heading = document.createElement('div');
        heading.textContent = title;
        heading.style.cssText = 'font-weight:700;color:' + colors.accent + ';';
        const text = document.createElement('div');
        text.textContent = message;
        text.style.cssText = 'font-size:14px;margin-top:2px;';
        body.append(heading, text);
        const close = document.createElement('button');
        close.type = 'button';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '\u00D7';
        close.style.cssText = 'border:0;background:transparent;font-size:22px;line-height:1;color:#6b7280;cursor:pointer;padding:0 2px;';
        toast.append(icon, body, close);
        holder.appendChild(toast);
        const dismiss = () => {
            toast.style.opacity = '0';
            toast.style.transform = 'translateY(-12px)';
            setTimeout(() => toast.remove(), 300);
        };
        close.addEventListener('click', dismiss);
        requestAnimationFrame(() => { toast.style.opacity = '1'; toast.style.transform = 'translateY(0)'; });
        setTimeout(dismiss, type === 'warning' ? 9000 : 6000);
    }

    function closeMonitoringModal() {
        const instance = window.bootstrap?.Modal?.getOrCreateInstance(modal);
        if (instance) {
            instance.hide();
            return;
        }
        modal.classList.remove('show');
        modal.style.display = 'none';
        modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
        document.body.style.removeProperty('overflow');
        document.body.style.removeProperty('padding-right');
        document.querySelectorAll('.modal-backdrop').forEach(backdrop => backdrop.remove());
    }

    /* Never awaited. navigator.serviceWorker.ready never settles when no service
     * worker controls this page, which used to freeze the submit before the modal
     * closed and before the first upload attempt. */
    function registerBackgroundSync() {
        if (!('serviceWorker' in navigator) || !('SyncManager' in window)) return;
        navigator.serviceWorker.getRegistration()
            .then(registration => registration && registration.sync.register('technician-monitoring-sync'))
            .catch(() => { /* the page-level sync and retry timer still upload it */ });
    }

    function reportKey() {
        const scheduleId = form.elements.schedule_id?.value;
        const farmerId = form.elements.farmer_id?.value;
        return scheduleId && farmerId
            ? `${technician.id}:${scheduleId}:${farmerId}`
            : '';
    }

    function updateStatus(pendingCount, rejected = []) {
        statusText.textContent = '';
        if (lastSyncError) {
            statusText.textContent = `${pendingCount} ${pendingCount === 1 ? 'report' : 'reports'} waiting to sync. ${lastSyncError}`;
        } else if (!navigator.onLine) {
            statusText.textContent = `${pendingCount} ${pendingCount === 1 ? 'report' : 'reports'} waiting to sync. Offline: reports and drafts are saved on this device.`;
        } else if (pendingCount > 0) {
            statusText.textContent = `${pendingCount} ${pendingCount === 1 ? 'report' : 'reports'} saved on this device. Sync now to upload ${pendingCount === 1 ? 'it' : 'them'}.`;
        } else if (lastSyncSuccess) {
            statusText.textContent = 'Monitoring report synchronized successfully.';
        }
        if (rejected.length) {
            const codes = Array.from(new Set(rejected.map(report => report.rejection.code))).join(', ');
            const note = rejected.length === 1
                ? `1 report was rejected by the server (${codes}) and is kept on this device.`
                : `${rejected.length} reports were rejected by the server (${codes}) and are kept on this device.`;
            statusText.textContent = (statusText.textContent ? statusText.textContent + ' ' : '') + note;
        }
        discardButton.style.display = rejected.length ? '' : 'none';
        statusBar.style.display = statusText.textContent ? 'flex' : 'none';
    }

    function entryValue(entries, name) {
        return entries.find(([entryName]) => entryName === name)?.[1] ?? '';
    }

    function findScheduleButton(scheduleId) {
        return Array.from(document.querySelectorAll('[data-bs-target="#monitoringModal"][data-scheduleid]'))
            .find(item => item.getAttribute('data-scheduleid') === String(scheduleId));
    }

    /* The Reschedule Visit control sits in the same row/card as the Report button.
     * Once a report is saved or submitted for that visit it must not be offered. */
    function scheduleCard(button) {
        return button.closest('.schedule-card-wrapper') || button.closest('.card') || button.parentElement;
    }

    function findRescheduleControls(button) {
        const card = scheduleCard(button);
        return card ? Array.from(card.querySelectorAll('[data-bs-target="#rescheduleModal"]')) : [];
    }

    /* Once the server has accepted the report, the card must show it without a reload. */
    function markCardSubmitted(button) {
        const card = scheduleCard(button);
        if (!card) return;
        const scheduleBadge = card.querySelector('[data-role="schedule-status-badge"]');
        if (scheduleBadge) {
            scheduleBadge.textContent = 'Schedule: Completed';
            scheduleBadge.className = 'badge bg-success ms-1';
        }
        const reportBadge = card.querySelector('[data-role="report-status-badge"]');
        if (reportBadge) {
            reportBadge.textContent = 'Report: Submitted';
            reportBadge.className = 'badge bg-success ms-1';
        }
    }

    function hideRescheduleControls(button) {
        for (const control of findRescheduleControls(button)) {
            if (control.dataset.hiddenByReport === undefined) {
                control.dataset.hiddenByReport = control.style.display || '';
            }
            control.style.display = 'none';
        }
    }

    function showRescheduleControls(button) {
        for (const control of findRescheduleControls(button)) {
            if (control.dataset.hiddenByReport === undefined) continue;
            control.style.display = control.dataset.hiddenByReport;
            delete control.dataset.hiddenByReport;
        }
    }

    /* The number beside "Schedules" in the sidebar counts visits still waiting for a
     * report. Take one off as soon as a report is saved for a visit, and give it back
     * if that report is rejected. The badge is hidden, not removed, at zero. */
    function adjustScheduleNavBadge(delta) {
        const wrap = document.getElementById('scheduleNavBadgeWrap');
        if (!wrap) return;
        const badge = wrap.querySelector('.nav-badge, .badge') || wrap.firstElementChild;
        if (!badge) return;
        const current = parseInt(badge.textContent.trim(), 10);
        if (Number.isNaN(current)) return;
        const next = Math.max(0, current + delta);
        badge.textContent = String(next);
        badge.style.display = next === 0 ? 'none' : '';
    }

    function markScheduleSaved(scheduleId, label) {
        const button = findScheduleButton(scheduleId);
        if (!button) return;
        if (button.dataset.originalLabel === undefined) button.dataset.originalLabel = button.textContent;
        button.disabled = true;
        button.textContent = label;
        hideRescheduleControls(button);
        if (button.dataset.navCounted === undefined) {
            button.dataset.navCounted = '1';
            adjustScheduleNavBadge(-1);
        }
        if (label === 'Report submitted') markCardSubmitted(button);
    }

    /* Gives the visit's button back when its saved report did not go through, so the
     * technician can open the report again without reloading the page. */
    function reopenSchedule(scheduleId) {
        const button = findScheduleButton(scheduleId);
        if (!button) return;
        button.disabled = false;
        if (button.dataset.originalLabel !== undefined) button.textContent = button.dataset.originalLabel;
        showRescheduleControls(button);
        if (button.dataset.navCounted !== undefined) {
            delete button.dataset.navCounted;
            adjustScheduleNavBadge(1);
        }
    }

    function applyReportToBatch(batch, report) {
        const died = parseInt(entryValue(report.entries, 'dead') || '0', 10) || 0;
        const visitDate = entryValue(report.entries, 'visit_date');
        batch.dead_so_far = (parseInt(batch.dead_so_far || '0', 10) || 0) + died;
        batch.visit_count = (parseInt(batch.visit_count || '0', 10) || 0) + 1;
        batch.next_visit_number = (parseInt(batch.next_visit_number || '1', 10) || 1) + 1;
        if (!batch.first_monitored && visitDate) batch.first_monitored = visitDate;
        batch.previous_visit_date = visitDate || batch.previous_visit_date;
        const breakdown = entryValue(report.entries, 'height_breakdown_data');
        if (breakdown) batch.previous_groups = JSON.parse(breakdown);
    }

    function applyReportToScheduleButtons(report) {
        const farmerId = String(entryValue(report.entries, 'farmer_id'));
        const batchId = String(entryValue(report.entries, 'batch_id'));
        const buttons = Array.from(document.querySelectorAll('[data-bs-target="#monitoringModal"][data-farmerid][data-batches]'))
            .filter(button => button.getAttribute('data-farmerid') === farmerId);
        for (const button of buttons) {
            const batches = JSON.parse(button.getAttribute('data-batches') || '[]');
            const batch = batches.find(item => String(item.batch_id) === batchId);
            if (!batch) continue;
            applyReportToBatch(batch, report);
            button.setAttribute('data-batches', JSON.stringify(batches));
        }
    }

    async function applyQueuedBatchUpdates() {
        const farmerId = String(form.elements.farmer_id?.value || '');
        if (!farmerId) return;
        const queue = (await offline.all('queue'))
            .filter(report => String(report.technicianId) === String(technician.id) && !report.rejection)
            .sort((left, right) => left.createdAt - right.createdAt);
        const batchSelect = document.getElementById('modal_batch_id');

        for (const option of Array.from(batchSelect?.options || [])) {
            if (!option.dataset.batch) continue;
            const batch = JSON.parse(option.dataset.batch);
            const batchId = String(batch.batch_id ?? '');
            const pending = queue.filter(report =>
                String(entryValue(report.entries, 'farmer_id')) === farmerId
                && String(entryValue(report.entries, 'batch_id')) === batchId
            );
            if (!pending.length) continue;

            pending.forEach(report => applyReportToBatch(batch, report));
            option.dataset.batch = JSON.stringify(batch);
        }

        if (batchSelect?.value && typeof applySelectedMonitoringBatch === 'function') {
            applySelectedMonitoringBatch();
        }
    }

    function currentBreakdown() {
        return Array.from(document.querySelectorAll('#heightBreakdownContainer .height-group-row')).map((row, index) => ({
            group_name: row.dataset.groupName || row.querySelector('.height-group-name')?.value.trim() || `Group ${index + 1}`,
            quantity: row.querySelector('.height-qty')?.value || '0',
            height: row.querySelector('.height-value')?.value || '',
            leaf_count: row.querySelector('.height-leaf-count')?.value || '',
            leaf_color: row.querySelector('.height-leaf-color')?.value || '',
            pests: row.querySelector('.height-pests')?.value || ''
        })).filter(item => item.quantity !== '0' || item.height || item.leaf_count || item.leaf_color || item.pests);
    }

    function makeFormEntries() {
        const rows = currentBreakdown();
        const breakdownField = form.elements.height_breakdown_data;
        if (breakdownField) breakdownField.value = JSON.stringify(rows);
        const entries = [];
        for (const [name, value] of new FormData(form).entries()) {
            if (value instanceof File && value.size === 0) continue;
            entries.push([name, value]);
        }
        return entries;
    }

    async function saveDraft() {
        const key = reportKey();
        if (!key || restoringDraft) return;
        await offline.put('drafts', {
            key,
            technicianId: technician.id,
            savedAt: Date.now(),
            entries: makeFormEntries()
        });
    }

    function scheduleAutosave() {
        if (restoringDraft) return;
        clearTimeout(autosaveTimer);
        autosaveTimer = setTimeout(() => {
            saveDraft().catch(error => {
                lastSyncError = 'Draft could not be saved locally: ' + error.message;
                statusText.textContent = lastSyncError;
            });
        }, 250);
    }

    modal.addEventListener('show.bs.modal', () => {
        const visitDate = form.elements.visit_date;
        if (visitDate && !visitDate.value) {
            visitDate.value = new Intl.DateTimeFormat('sv-SE', {
                timeZone: 'Asia/Manila',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hourCycle: 'h23'
            }).format(new Date()).replace(' ', 'T');
        }
    });

    function setNamedValue(name, value, index) {
        const elements = Array.from(form.elements).filter(element => element.name === name);
        const element = elements[index];
        if (!element) return;
        if (element.type === 'checkbox' || element.type === 'radio') {
            element.checked = String(element.value) === String(value);
        } else {
            element.value = value;
        }
    }

    async function restoreDraft() {
        const key = reportKey();
        if (!key) return;
        const draft = await offline.get('drafts', key);
        if (!draft) return;

        restoringDraft = true;
        try {
            const batchSelect = document.getElementById('modal_batch_id');
            const savedBatch = draft.entries.find(([name]) => name === 'batch_id');
            if (batchSelect && savedBatch) {
                batchSelect.value = savedBatch[1];
                batchSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }

            const repeatedIndexes = new Map();
            const imageFiles = [];
            for (const [name, value] of draft.entries) {
                if (name === 'height_breakdown_data' || name === 'batch_id' || name.startsWith('height_group_')) continue;
                if (name === 'monitoring_images[]') {
                    if (value instanceof File && value.size > 0) imageFiles.push(value);
                    continue;
                }
                const index = repeatedIndexes.get(name) || 0;
                setNamedValue(name, value, index);
                repeatedIndexes.set(name, index + 1);
            }

            const breakdownJson = draft.entries.find(([name]) => name === 'height_breakdown_data')?.[1];
            if (breakdownJson) {
                const groups = JSON.parse(breakdownJson);
                if (typeof populateHeightBreakdown === 'function') {
                    populateHeightBreakdown('', '', 0, groups, false);
                }
                const rows = Array.from(document.querySelectorAll('#heightBreakdownContainer .height-group-row'));
                groups.forEach((group, index) => {
                    const row = rows[index];
                    if (!row) return;
                    row.dataset.groupName = group.group_name || `Group ${index + 1}`;
                    row.querySelector('.height-group-name').value = group.group_name || `Group ${index + 1}`;
                    row.querySelector('.height-qty').value = group.quantity ?? '';
                    row.querySelector('.height-value').value = group.height ?? '';
                    row.querySelector('.height-leaf-count').value = group.leaf_count ?? '';
                    row.querySelector('.height-leaf-color').value = group.leaf_color || '';
                    row.querySelector('.height-pests').value = group.pests || '';
                });
            }

            if (typeof recalculateMonitoringAvailability === 'function') {
                recalculateMonitoringAvailability();
            }
            if (imageFiles.length && document.getElementById('imageInput')) {
                const transfer = new DataTransfer();
                imageFiles.forEach(file => transfer.items.add(file));
                const input = document.getElementById('imageInput');
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            }
        } finally {
            restoringDraft = false;
        }
    }

    function createSyncId() {
        if (crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, character => {
            const random = crypto.getRandomValues(new Uint8Array(1))[0] & 15;
            return (character === 'x' ? random : (random & 3) | 8).toString(16);
        });
    }

    /* A report the server has read and refused (figures that do not fit, a visit
     * that is already reported...) is refused again on every retry. It stays on the
     * device, marked, and is skipped so it cannot hold back the reports behind it. */
    async function setAsideRejected(report, code) {
        await offline.put('queue', Object.assign({}, report, { rejection: { code, at: Date.now() } }));
        const scheduleId = entryValue(report.entries, 'schedule_id');
        if (code === 'already_reported') markScheduleSaved(scheduleId, 'Report submitted');
        else {
            reopenSchedule(scheduleId);
            showToast('warning', 'Report was rejected', 'The server did not accept this report (' + code + '). Open the visit and check the figures, then submit again.');
        }
    }

    async function syncQueue() {
        /* A request made while another sync is running used to be dropped, leaving
         * the new report waiting until the page was refreshed. Run again after. */
        if (syncing) { syncAgain = true; return; }
        if (!navigator.onLine) return;
        syncing = true;
        lastSyncError = '';
        lastSyncSuccess = false;
        try {
            const queue = (await offline.all('queue'))
                .filter(report => String(report.technicianId) === String(technician.id) && !report.rejection)
                .sort((left, right) => left.createdAt - right.createdAt);
            let syncedCount = 0;

            for (const report of queue) {
                const data = new FormData();
                for (const [name, value] of report.entries) {
                    if (value instanceof Blob) {
                        data.append(name, value, value.name || 'monitoring-photo');
                    } else {
                        data.append(name, value);
                    }
                }
                data.set('_offline_sync_id', report.syncId);

                const controller = new AbortController();
                const timer = setTimeout(() => controller.abort(), 90000);
                let response;
                try {
                    response = await fetch(form.action, {
                        method: 'POST',
                        body: data,
                        credentials: 'same-origin',
                        redirect: 'follow',
                        signal: controller.signal
                    });
                } catch (error) {
                    if (error.name === 'AbortError') {
                        throw new Error('The server took too long to respond. The report remains on this device; try Sync now again.');
                    }
                    throw error;
                } finally {
                    clearTimeout(timer);
                }
                let result;
                try {
                    result = await response.json();
                } catch (error) {
                    const responseUrl = new URL(response.url);
                    if (response.redirected && /login\.php$/.test(responseUrl.pathname)) {
                        throw new Error('Sign in online again before synchronizing reports.');
                    }
                    const failure = responseUrl.searchParams.get('status_update')
                        || (responseUrl.searchParams.get('photos_failed') === 'too_large' ? 'photos_too_large' : '');
                    if (failure) {
                        await setAsideRejected(report, failure);
                        continue;
                    }
                    throw new Error('The server response could not be verified. The report remains on this device.');
                }
                if (!response.ok || !result.success) {
                    if (result.permanent) {
                        await setAsideRejected(report, result.code || 'rejected');
                        continue;
                    }
                    throw new Error(result.message || 'The server did not accept a saved report.');
                }

                await offline.remove('queue', report.syncId);
                await offline.remove('drafts', report.draftKey);
                applyReportToScheduleButtons(report);
                markScheduleSaved(entryValue(report.entries, 'schedule_id'), 'Report submitted');
                syncedCount++;
            }

            if (syncedCount > 0) {
                lastSyncSuccess = true;
                showToast('success', 'Report submitted!',
                    syncedCount === 1
                        ? 'The monitoring report was submitted successfully.'
                        : syncedCount + ' monitoring reports were submitted successfully.');
                try {
                    const schedulesUrl = new URL('technician_schedules.php', location.href);
                    const response = await fetch(schedulesUrl, { credentials: 'same-origin' });
                    await offline.cachePage(schedulesUrl.href, response, technician.id);
                } catch (error) {
                    lastSyncError = 'Reports synchronized, but the offline schedule copy could not be refreshed: ' + error.message;
                }
            }
        } catch (error) {
            lastSyncError = error.message;
            showToast('warning', 'Report not uploaded yet', error.message + ' It stays on this device and will retry automatically.');
        } finally {
            syncing = false;
            let pendingLeft = 0;
            try {
                pendingLeft = await refreshStatus();
            } catch (error) {
                lastSyncError = 'Offline report status could not be loaded: ' + error.message;
                statusText.textContent = lastSyncError;
            }
            clearTimeout(retryTimer);
            if (syncAgain) {
                syncAgain = false;
                setTimeout(syncQueue, 0);
            } else if (pendingLeft > 0) {
                /* Failed or still pending: try again by itself, no refresh needed. */
                retryTimer = setTimeout(syncQueue, RETRY_MS);
            }
        }
    }

    async function refreshStatus() {
        const mine = (await offline.all('queue'))
            .filter(report => String(report.technicianId) === String(technician.id));
        const pending = mine.filter(report => !report.rejection);
        const rejected = mine.filter(report => report.rejection);
        updateStatus(pending.length, rejected);
        syncButton.disabled = syncing || !navigator.onLine || pending.length === 0;
        syncButton.style.display = pending.length === 0 ? 'none' : '';
        return pending.length;
    }

    form.addEventListener('input', scheduleAutosave);
    form.addEventListener('change', scheduleAutosave);

    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        event.preventDefault();
        (async () => {
            await saveDraft();
            const key = reportKey();
            if (!key) throw new Error('The monitoring schedule is missing. Reopen the report and try again.');

            /* One report per visit. A second Submit for the same schedule would be
             * queued as a separate report and counted again by the server. A report
             * the server already refused is replaced by the corrected one. */
            const scheduleValue = String(form.elements.schedule_id.value);
            const sameVisit = (await offline.all('queue')).filter(report =>
                String(report.technicianId) === String(technician.id)
                && String(entryValue(report.entries, 'schedule_id')) === scheduleValue);
            if (sameVisit.some(report => !report.rejection)) {
                throw new Error('A report for this visit is already saved on this device. Use Sync now to upload it.');
            }
            for (const previous of sameVisit) await offline.remove('queue', previous.syncId);

            const syncId = createSyncId();
            await offline.put('queue', {
                syncId,
                draftKey: key,
                technicianId: technician.id,
                createdAt: Date.now(),
                entries: makeFormEntries()
            });
            await offline.remove('drafts', key);
            lastSyncSuccess = false;
            markScheduleSaved(form.elements.schedule_id.value, 'Report saved on device');
            registerBackgroundSync();
            closeMonitoringModal();
            if (!navigator.onLine) {
                showToast('info', 'Report saved on this device', 'You are offline. It will upload automatically once you are back online.');
            }
            await refreshStatus();
            await syncQueue();
        })().catch(error => {
            lastSyncError = 'Report was not queued: ' + error.message;
            statusText.textContent = lastSyncError;
            showToast('warning', 'Report was not saved', error.message);
        });
    });

    modal.addEventListener('shown.bs.modal', () => {
        applyQueuedBatchUpdates().then(restoreDraft).catch(error => {
            lastSyncError = 'Saved draft could not be restored: ' + error.message;
            statusText.textContent = lastSyncError;
        });
    });
    syncButton.addEventListener('click', syncQueue);
    discardButton.addEventListener('click', async () => {
        try {
            const rejected = (await offline.all('queue'))
                .filter(report => String(report.technicianId) === String(technician.id) && report.rejection);
            if (!rejected.length) return;
            const label = rejected.length === 1 ? 'report' : 'reports';
            if (!confirm(`Discard ${rejected.length} rejected ${label} from this device? ${rejected.length === 1 ? 'It is' : 'They are'} not saved on the server, and this cannot be undone.`)) return;
            for (const report of rejected) {
                await offline.remove('queue', report.syncId);
                if (report.rejection.code !== 'already_reported') reopenSchedule(entryValue(report.entries, 'schedule_id'));
            }
            lastSyncError = '';
            await refreshStatus();
        } catch (error) {
            lastSyncError = 'Rejected reports could not be discarded: ' + error.message;
            statusText.textContent = lastSyncError;
        }
    });
    window.addEventListener('online', syncQueue);
    window.addEventListener('offline', () => {
        refreshStatus().catch(error => {
            lastSyncError = 'Offline report status could not be loaded: ' + error.message;
            statusText.textContent = lastSyncError;
        });
    });

    (async () => {
        try {
            if (navigator.onLine) {
                const response = await fetch(location.href, { credentials: 'same-origin' });
                await offline.cachePage(location.href, response, technician.id);
                const session = await offline.get('state', 'activeSession');
                if (session?.scheduleCacheRefreshError) {
                    delete session.scheduleCacheRefreshError;
                    await offline.put('state', session);
                }
            }
            const session = await offline.get('state', 'activeSession');
            if (session?.scheduleCacheRefreshError) {
                lastSyncError = 'The latest reports synced, but schedules may be out of date: ' + session.scheduleCacheRefreshError;
            }
            const queue = (await offline.all('queue'))
                .filter(report => String(report.technicianId) === String(technician.id));
            queue.filter(report => !report.rejection).forEach(report => markScheduleSaved(entryValue(report.entries, 'schedule_id'), 'Report saved on device'));
            await refreshStatus();
            await syncQueue();
        } catch (error) {
            lastSyncError = 'Offline storage could not be prepared: ' + error.message;
            statusText.textContent = lastSyncError;
        }
    })();
})();