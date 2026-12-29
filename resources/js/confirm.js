import './lib/tab-row.js';

// One shared dialog asks before any form marked data-confirm is sent, so nothing uses the browser's own pop-up.
import './confirm-name';

function ask({ title, message, label }) {
    const dialog = document.getElementById('ask-first');
    if (!dialog) {
        return Promise.resolve(true);
    }
    dialog.querySelector('#ask-first-title').textContent = title || 'Are you sure?';
    dialog.querySelector('#ask-first-message').textContent = message;
    dialog.querySelector('button[type="submit"]').textContent = label || 'Continue';

    return new Promise(resolve => {
        const form = dialog.querySelector('form');
        let agreed = false;
        const onSubmit = event => {
            event.preventDefault();
            event.stopImmediatePropagation();
            agreed = true;
            dialog.close();
        };
        form.addEventListener('submit', onSubmit);
        dialog.addEventListener('close', () => {
            form.removeEventListener('submit', onSubmit);
            resolve(agreed);
        }, { once: true });
        window.openConfirmModal('ask-first');
    });
}

window.lifnaAsk = ask;
document.addEventListener('submit', event => {
    const form = event.target;
    if (!form.dataset?.confirm || form.dataset.confirmed === 'true') {
        return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    const submitter = event.submitter;
    ask({ title: form.dataset.confirmTitle, message: form.dataset.confirm, label: form.dataset.confirmLabel }).then(agreed => {
        if (!agreed) {
            return;
        }
        form.dataset.confirmed = 'true';
        form.requestSubmit(submitter?.isConnected ? submitter : undefined);
        delete form.dataset.confirmed;
    });
}, true);
