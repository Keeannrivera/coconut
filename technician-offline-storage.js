(function () {
    const databaseName = 'pcaa-technician-offline';
    const databaseVersion = 1;
    const pageCacheName = 'pcaa-technician-pages-v1';

    function openDatabase() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open(databaseName, databaseVersion);
            request.onupgradeneeded = () => {
                const database = request.result;
                database.createObjectStore('accounts', { keyPath: 'username' });
                database.createObjectStore('state', { keyPath: 'key' });
                database.createObjectStore('drafts', { keyPath: 'key' });
                database.createObjectStore('queue', { keyPath: 'syncId' });
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error || new Error('Unable to open offline storage.'));
        });
    }

    async function requestStore(storeName, mode, operation) {
        const database = await openDatabase();
        return new Promise((resolve, reject) => {
            const transaction = database.transaction(storeName, mode);
            const request = operation(transaction.objectStore(storeName));
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error || new Error('Unable to access offline storage.'));
            transaction.oncomplete = () => database.close();
            transaction.onerror = () => reject(transaction.error || new Error('Offline storage transaction failed.'));
            transaction.onabort = () => reject(transaction.error || new Error('Offline storage transaction was cancelled.'));
        });
    }

    async function cachePage(url, response, technicianId) {
        if (!response || !response.ok || new URL(response.url).pathname !== new URL(url).pathname) {
            throw new Error('The page could not be prepared for offline use.');
        }
        const cache = await caches.open(pageCacheName);
        const cacheUrl = new URL(url);
        cacheUrl.search = '';
        cacheUrl.searchParams.set('__offline_technician', String(technicianId));
        await cache.put(cacheUrl.href, response);
    }

    document.addEventListener('click', event => {
        const target = event.target instanceof Element ? event.target : event.target.parentElement;
        const link = target?.closest('a[href*="technician_logout.php"]');
        if (!link) return;
        event.preventDefault();
        (async () => {
            await requestStore('state', 'readwrite', objectStore => objectStore.delete('activeSession'));
            location.assign(navigator.onLine ? link.href : 'technician_login.php');
        })().catch(error => {
            alert('Could not end the offline session: ' + error.message);
        });
    });

    window.TechnicianOffline = {
        openDatabase,
        get: (store, key) => requestStore(store, 'readonly', objectStore => objectStore.get(key)),
        put: (store, value) => requestStore(store, 'readwrite', objectStore => objectStore.put(value)),
        remove: (store, key) => requestStore(store, 'readwrite', objectStore => objectStore.delete(key)),
        all: store => requestStore(store, 'readonly', objectStore => objectStore.getAll()),
        cachePage,
        pageCacheName
    };
})();
