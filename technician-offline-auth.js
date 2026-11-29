(function () {
    const offline = window.TechnicianOffline;
    const form = document.querySelector('form[action=""], form:not([action])');
    const usernameInput = document.querySelector('input[name="username"]');
    const passwordInput = document.querySelector('input[name="password"]');
    const status = document.getElementById('offlineLoginStatus');
    const iterations = 310000;

    function showStatus(message, isError) {
        if (!status) return;
        status.textContent = message;
        status.hidden = false;
        status.classList.toggle('error-msg', Boolean(isError));
    }

    function registerWorker() {
        if (!('serviceWorker' in navigator)) {
            showStatus('This browser does not support offline access. Sign in while online.', true);
            return;
        }
        navigator.serviceWorker.register('../service-worker.js').catch(() => {
            showStatus('Offline setup could not start. Sign in while online and check this device’s browser settings.', true);
        });
    }

    function deriveVerifier(password, salt, count) {
        const encoder = new TextEncoder();
        return crypto.subtle.importKey('raw', encoder.encode(password), 'PBKDF2', false, ['deriveBits'])
            .then(key => crypto.subtle.deriveBits({
                name: 'PBKDF2',
                salt,
                iterations: count,
                hash: 'SHA-256'
            }, key, 256))
            .then(bits => Array.from(new Uint8Array(bits), byte => byte.toString(16).padStart(2, '0')).join(''));
    }

    function toHex(bytes) {
        return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    }

    function fromHex(value) {
        return new Uint8Array(value.match(/.{2}/g).map(byte => parseInt(byte, 16)));
    }

    async function establishOfflineSession(account) {
        await offline.put('state', {
            key: 'activeSession',
            technicianId: account.technicianId,
            fullName: account.fullName,
            username: account.username,
            establishedAt: Date.now()
        });
        location.assign('technician_dashboard.php');
    }

    async function verifyOfflineCredentials(username, password) {
        if (!window.isSecureContext || !crypto.subtle) {
            throw new Error('Offline sign-in requires HTTPS or localhost on this device.');
        }
        const normalizedUsername = username.trim().toLowerCase();
        const account = await offline.get('accounts', normalizedUsername);
        if (!account) {
            throw new Error('This technician has not signed in online on this device yet.');
        }
        const verifier = await deriveVerifier(password, fromHex(account.salt), account.iterations);
        if (verifier !== account.verifier) {
            throw new Error('Invalid username or password.');
        }
        await establishOfflineSession(account);
    }

    if (!offline || !form || !usernameInput || !passwordInput) return;

    registerWorker();
    sessionStorage.removeItem('technicianOfflineEnrollment');

    form.addEventListener('submit', event => {
        event.preventDefault();
        const username = usernameInput.value.trim();
        const password = passwordInput.value;

        if (!navigator.onLine) {
            verifyOfflineCredentials(username, password).catch(error => showStatus(error.message, true));
            return;
        }

        if (!window.isSecureContext || !crypto.subtle) {
            form.submit();
            return;
        }

        const salt = crypto.getRandomValues(new Uint8Array(16));
        deriveVerifier(password, salt, iterations).then(async verifier => {
            sessionStorage.setItem('technicianOfflineEnrollment', JSON.stringify({
                username: username.toLowerCase(),
                salt: toHex(salt),
                verifier,
                iterations
            }));

            try {
                const response = await fetch(form.action || location.href, {
                    method: 'POST',
                    body: new FormData(form),
                    credentials: 'same-origin',
                    redirect: 'follow'
                });
                if (new URL(response.url).pathname.endsWith('/technician_dashboard.php')) {
                    location.assign(response.url);
                    return;
                }

                sessionStorage.removeItem('technicianOfflineEnrollment');
                const responseHtml = await response.text();
                const errorText = new DOMParser().parseFromString(responseHtml, 'text/html')
                    .querySelector('.error-msg')?.textContent?.trim();
                showStatus(errorText || 'Sign-in failed. Please check your credentials and try again.', true);
            } catch (error) {
                try {
                    await verifyOfflineCredentials(username, password);
                } catch (offlineError) {
                    sessionStorage.removeItem('technicianOfflineEnrollment');
                    showStatus(offlineError.message, true);
                }
            }
        }).catch(error => showStatus(error.message || 'Offline sign-in could not be prepared.', true));
    });
})();
