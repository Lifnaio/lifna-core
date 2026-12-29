// Keeps the delete button off until the name shown is typed out. The server checks the name again.
const squish = (text) => text.trim().replace(/\s+/g, ' ');

document.querySelectorAll('[data-confirm-name]').forEach((input) => {
    const submit = input.form?.querySelector('[type="submit"]');
    if (!submit) return;

    const update = () => {
        submit.disabled = squish(input.value) !== squish(input.dataset.confirmName);
    };

    input.addEventListener('input', update);
    input.closest('dialog')?.addEventListener('close', () => {
        input.value = '';
        update();
    });
    update();
});
