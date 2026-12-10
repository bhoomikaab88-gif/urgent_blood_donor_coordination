let pollTimerId = null;

window.initRegistryUI = function initRegistryUI() {
    if (pollTimerId !== null) {
        clearInterval(pollTimerId);
        pollTimerId = null;
    }

    // 1. Toggle donor-only fields during registration
    const roleSelect = document.getElementById('register-role');
    const donorFields = document.getElementById('donor-fields');
    if (roleSelect && donorFields) {
        const syncRoleFields = () => {
            const isDonor = roleSelect.value === 'donor';
            donorFields.classList.toggle('hidden', !isDonor);
            donorFields.querySelectorAll('input, select').forEach((el) => {
                if (el.dataset.requiredForDonor === '1') {
                    el.required = isDonor;
                }
            });
        };
        roleSelect.addEventListener('change', syncRoleFields);
        syncRoleFields();
    }

    // 2. Demo account quick-fill buttons on login page
    document.querySelectorAll('[data-demo-email]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const emailInput = document.getElementById('login-email');
            const passInput = document.getElementById('login-password');
            if (emailInput && passInput) {
                emailInput.value = btn.dataset.demoEmail || '';
                passInput.value = btn.dataset.demoPassword || 'Demo@1234';
                emailInput.focus();
            }
        });
    });

    // 3. Client-side validation + double-submit prevention
    document.querySelectorAll('form').forEach((form) => {
        form.addEventListener('submit', (e) => {
            if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) {
                e.preventDefault();
                return;
            }
            if (!form.checkValidity()) {
                return;
            }
            const submitBtns = form.querySelectorAll('button[type="submit"]');
            submitBtns.forEach((btn) => {
                if (btn.dataset.submitted === '1') {
                    e.preventDefault();
                    return;
                }
                btn.dataset.submitted = '1';
                btn.disabled = true;
                if (btn.dataset.loadingText) {
                    btn.textContent = btn.dataset.loadingText;
                }
            });
        });
    });

    // 4. Lightweight state polling on dashboard to detect external updates
    const stateMarker = document.getElementById('dashboard-state-marker');
    if (stateMarker) {
        const initialSignature = stateMarker.dataset.signature || '';
        const pollIntervalMs = 10000;
        pollTimerId = setInterval(async () => {
            try {
                const res = await fetch('/api/state.php', {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                });
                if (!res.ok) return;
                const data = await res.json();
                if (data.signature && initialSignature && data.signature !== initialSignature) {
                    const banner = document.getElementById('live-update-banner');
                    if (banner) {
                        banner.classList.remove('hidden');
                    }
                }
            } catch (_) {
                // Ignore transient offline errors
            }
        }, pollIntervalMs);
    }
};

document.addEventListener('DOMContentLoaded', () => {
    window.initRegistryUI();
});
