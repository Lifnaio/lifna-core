function setUpDealForm(form) {
    const checked = name => form.querySelector(`[name="${name}"]:checked`)?.value;
    const target = form.querySelector('[data-deal-target]');

    const render = () => {
        const shown = [checked('target_type'), checked('kind'), form.querySelector('[data-deal-duration]')?.value];
        form.querySelectorAll('[data-deal-field]').forEach(field => {
            const visible = shown.includes(field.dataset.dealField);
            field.classList.toggle('hidden', !visible);
            field.querySelectorAll('input').forEach(input => { input.disabled = !visible; });
        });
        target?.setAttribute('list', `deal-${checked('target_type')}s`);
    };

    form.addEventListener('change', render);
    render();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-deal-form]').forEach(setUpDealForm);
});
