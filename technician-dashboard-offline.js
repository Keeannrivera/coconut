(async function () {
    const offline = window.TechnicianOffline;
    const technician = window.PCAA_TECHNICIAN;
    const banner = document.getElementById('technicianOfflinePreparation');
    if (!offline || !technician) return;

    // Declared here (outside the try blocks) so it is visible to both of them.
    let session;

    try {
        if (navigator.serviceWorker) {
            navigator.serviceWorker.register('../service-worker.js').catch(error => {
                if (banner) {
                    banner.hidden = false;
                    banner.textContent = 'Offline setup failed: ' + error.message;
                }
            });
        }

        const previousState = await offline.get('state', 'activeSession');
        session = {
            key: 'activeSession',
            technicianId: technician.id,
            fullName: technician.name,
            username: '',
            scheduleCacheRefreshError: previousState?.scheduleCacheRefreshError || ''
        };
        if (session.scheduleCacheRefreshError && banner) {
            banner.hidden = false;
            banner.textContent = 'The latest monitoring reports synced, but the saved schedules could not be refreshed: ' + session.scheduleCacheRefreshError;
        }

        const pendingEnrollment = sessionStorage.getItem('technicianOfflineEnrollment');
        if (pendingEnrollment) {
            try {
                const enrollment = JSON.parse(pendingEnrollment);
                const account = {
                    username: enrollment.username,
                    technicianId: technician.id,
                    fullName: technician.name,
                    salt: enrollment.salt,
                    verifier: enrollment.verifier,
                    iterations: enrollment.iterations
                };
                await offline.put('accounts', account);
                session.username = account.username;
            } finally {
                sessionStorage.removeItem('technicianOfflineEnrollment');
            }
        } else {
            const accounts = await offline.all('accounts');
            const account = accounts.find(item => String(item.technicianId) === String(technician.id));
            if (account) {
                session.username = account.username;
            } else if (banner) {
                banner.hidden = false;
                banner.textContent = 'Offline sign-in is not available for this account on this device. Sign in online using a secure connection to enable it.';
            }
        }
        await offline.put('state', session);
    } catch (error) {
        if (banner) {
            banner.hidden = false;
            banner.textContent = 'Offline account setup failed: ' + error.message;
        }
        return;
    }

    if (!navigator.onLine) {
        if (banner) {
            banner.hidden = false;
            banner.textContent = 'Offline mode: cached technician screens and saved reports are available on this device.';
        }
        return;
    }

    try {
        const dashboardResponse = await fetch(location.href, { credentials: 'same-origin' });
        await offline.cachePage(location.href, dashboardResponse, technician.id);

        const schedulesUrl = new URL('technician_schedules.php', location.href);
        const schedulesResponse = await fetch(schedulesUrl, { credentials: 'same-origin' });
        await offline.cachePage(schedulesUrl.href, schedulesResponse, technician.id);

        const cache = await caches.open(offline.pageCacheName);
        const assets = [
            'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css',
            'https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css'
        ];
        for (const asset of assets) {
            const response = await fetch(asset, { mode: 'cors' });
            if (!response.ok) throw new Error('An offline style could not be saved: ' + asset);
            await cache.put(asset, response);
        }

        delete session.scheduleCacheRefreshError;
        await offline.put('state', session);

        if (banner) {
            banner.hidden = true;
            banner.textContent = '';
        }
    } catch (error) {
        if (banner) {
            banner.hidden = false;
            banner.textContent = 'This device could not prepare all monitoring screens for offline use: ' + error.message;
        }
    }
})();