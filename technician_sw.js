/*
 * technician_sw.js
 * Place this file in the SAME folder as technician_login.php.
 * Bump CACHE_VERSION whenever you change the cached files.
 */
var CACHE_VERSION = 'v2';
var CACHE_NAME = 'pca-technician-' + CACHE_VERSION;

function abs(path) { return new URL(path, self.location).href; }

var LOGIN_URL = abs('technician_login.php');
var DASHBOARD_URL = abs('technician_dashboard.php');

var PRECACHE = [
    LOGIN_URL,
    abs('tech_bg.png'),
    abs('../logopca.png'),
    abs('../assets/js/technician-offline-credentials.js'),
    abs('technician_dashboard.css'),
    abs('../assets/js/technician-offline-auth.js')
];

function cacheable(response) {
    // Never cache redirects, errors or opaque responses
    return response && response.ok && !response.redirected && response.type === 'basic';
}

self.addEventListener('install', function (event) {
    event.waitUntil(
        caches.open(CACHE_NAME).then(function (cache) {
            return Promise.all(PRECACHE.map(function (url) {
                return fetch(new Request(url, { cache: 'reload', credentials: 'same-origin' }))
                    .then(function (res) { if (cacheable(res)) return cache.put(url, res); })
                    .catch(function () { /* one missing file must not break install */ });
            }));
        }).then(function () { return self.skipWaiting(); })
    );
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys().then(function (keys) {
            return Promise.all(keys
                .filter(function (k) { return k.indexOf('pca-technician-') === 0 && k !== CACHE_NAME; })
                .map(function (k) { return caches.delete(k); }));
        }).then(function () { return self.clients.claim(); })
    );
});

function offlinePage(message) {
    var html = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' +
        '<meta name="viewport" content="width=device-width, initial-scale=1.0">' +
        '<title>Offline | PCA</title></head>' +
        '<body style="font-family:Segoe UI,system-ui,sans-serif;background:#1b4332;color:#fff;' +
        'display:flex;min-height:100vh;align-items:center;justify-content:center;padding:24px;text-align:center">' +
        '<div><h2>You are offline</h2><p>' + message + '</p>' +
        '<p><a style="color:#8fce00" href="' + LOGIN_URL + '">Back to login</a></p></div></body></html>';
    return new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
}

// Network first (so online users always get fresh pages), cache as fallback.
function handleNavigation(request) {
    var ctrl = new AbortController();
    var timer = setTimeout(function () { ctrl.abort(); }, 5000);   // slow/"lie-fi" connections fall back to cache

    // redirect:'manual' lets the browser follow server redirects itself (e.g. dashboard -> login)
    return fetch(request.url, { credentials: 'same-origin', redirect: 'manual', signal: ctrl.signal })
        .then(function (res) {
            clearTimeout(timer);
            if (cacheable(res)) {
                var copy = res.clone();
                caches.open(CACHE_NAME).then(function (c) { c.put(request.url, copy); });
            }
            return res;
        })
        .catch(function () {
            clearTimeout(timer);
            return caches.match(request.url, { ignoreSearch: true }).then(function (hit) {
                if (hit) return hit;
                if (request.url.split('?')[0] === DASHBOARD_URL) {
                    return offlinePage('The dashboard has not been saved on this device yet. Open it once while online and it will be available offline.');
                }
                return caches.match(LOGIN_URL).then(function (login) {
                    return login || offlinePage('This page is not available offline.');
                });
            });
        });
}

// Static files: serve from cache instantly, refresh in the background.
function handleStatic(request) {
    return caches.match(request).then(function (hit) {
        var refresh = fetch(request).then(function (res) {
            if (cacheable(res)) {
                var copy = res.clone();
                caches.open(CACHE_NAME).then(function (c) { c.put(request, copy); });
            }
            return res;
        }).catch(function () { return hit; });
        return hit || refresh;
    });
}

var CDN_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com', 'cdn.jsdelivr.net'];

// Fonts/icons from CDNs: opaque responses are fine for <link>/@font-face, so cache them too.
function handleCdn(request) {
    return caches.match(request).then(function (hit) {
        var refresh = fetch(request).then(function (res) {
            if (res && (res.ok || res.type === 'opaque')) {
                var copy = res.clone();
                caches.open(CACHE_NAME).then(function (c) { c.put(request, copy); });
            }
            return res;
        }).catch(function () { return hit; });
        return hit || refresh;
    });
}

self.addEventListener('fetch', function (event) {
    var request = event.request;
    if (request.method !== 'GET') return;

    var url = new URL(request.url);
    if (url.origin !== self.location.origin) {
        if (CDN_HOSTS.indexOf(url.hostname) !== -1) event.respondWith(handleCdn(request));
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(handleNavigation(request));
        return;
    }

    if (['script', 'style', 'image', 'font'].indexOf(request.destination) !== -1) {
        event.respondWith(handleStatic(request));
    }
    // Everything else (data/API requests) goes straight to the network.
});