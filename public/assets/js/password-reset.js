(function () {
    'use strict';
    var field = document.getElementById('reset-token');
    var form = document.getElementById('password-reset-form');
    var status = document.getElementById('reset-link-status');
    if (!field || !form) return;
    var button = form.querySelector('button[type="submit"]');

    var token = window.location.hash.length > 1 ? window.location.hash.slice(1) : '';
    if (/^[a-f0-9]{64}$/i.test(token)) {
        field.value = token.toLowerCase();
        if (button) button.disabled = false;
        if (status) status.textContent = 'Reset link loaded. Choose a new password to continue.';
    } else if (status) {
        status.textContent = 'Open the reset link from the same browser to load its secure token.';
    }

    if (window.history && window.history.replaceState && window.location.hash) {
        window.history.replaceState(null, document.title, window.location.pathname);
    }

    // Keep the token in this page only so a validation error does not discard it.
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        if (!button || button.disabled || !/^[a-f0-9]{64}$/i.test(field.value)) return;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        try {
            var response = await fetch(form.action, {
                method: 'POST',
                headers: {Accept: 'application/json'},
                body: new FormData(form),
                credentials: 'same-origin',
                cache: 'no-store'
            });
            if (response.redirected || (response.headers.get('Content-Type') || '').indexOf('application/json') === -1) {
                throw new Error('Unexpected response');
            }
            var result = await response.json();
            if (response.ok && result.redirect === '/login') {
                field.value = '';
                window.location.assign('/login');
                return;
            }
            if (status) status.textContent = typeof result.error === 'string'
                ? result.error : 'The password could not be changed. Try again.';
        } catch (error) {
            if (status) status.textContent = 'The request could not be completed. Try again, or reopen your reset link if this page has expired.';
        } finally {
            button.disabled = field.value === '';
            button.removeAttribute('aria-busy');
        }
    });
}());
