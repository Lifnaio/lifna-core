import { highlightLine } from './command-editor';

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 'es'}`;

export function workerPreview(type, values) {
    if (type === 'queue') {
        const queues = values.queues.split(/[\s,]+/).filter(Boolean);
        const limit = Number(values.time_limit) > 0 ? ` --time-limit=${Number(values.time_limit)}` : '';
        const command = (queues.length ? queues : ['<queue>']).map(queue => `drush queue:run ${queue}${limit}`).join(' && ');

        return { command, caption: `Runs again ${Number(values.sleep) || 0}s after it finishes, in ${plural(Math.max(1, Number(values.processes) || 1), 'process')}.` };
    }

    if (type === 'schedule') {
        const schedule = values.schedule.trim().replace(/\s+/g, ' ') || '* * * * *';

        return { command: `${schedule}  ${values.command.trim() || '<command>'}`, caption: 'Runs in the environment\'s container at these times (UTC).' };
    }

    return {
        command: values.command.trim() || '<command>',
        caption: `Kept running in ${plural(Math.max(1, Number(values.processes) || 1), 'process')}, and started again ${Number(values.sleep) || 0}s after it stops.`,
    };
}

function setUpWorkerForm(form) {
    const preview = form.querySelector('[data-worker-preview]');
    const caption = form.querySelector('[data-worker-preview-caption]');
    const input = name => form.querySelector(`[data-worker-input="${name}"]`);
    const type = () => form.querySelector('[data-worker-type]:checked')?.value ?? 'queue';

    const render = () => {
        const current = type();
        form.querySelectorAll('[data-worker-field]').forEach(field => {
            const shown = field.dataset.workerField.split(' ').includes(current);
            field.classList.toggle('hidden', !shown);
        });

        const values = Object.fromEntries(['queues', 'command', 'schedule', 'time_limit', 'sleep', 'processes'].map(name => [name, input(name)?.value ?? '']));
        const { command, caption: text } = workerPreview(current, values);
        if (preview) {
            if (current === 'schedule') {
                const [schedule, ...rest] = command.split('  ');
                preview.innerHTML = `<span class="text-purple-300">${schedule.replace(/[&<>"']/g, '')}</span>  ${highlightLine(rest.join('  '))}`;
            } else {
                preview.innerHTML = highlightLine(command);
            }
        }
        if (caption) {
            caption.textContent = text;
        }
    };

    form.addEventListener('input', render);
    form.addEventListener('change', render);
    form.querySelectorAll('[data-worker-preset]').forEach(button => {
        button.addEventListener('click', () => {
            if (input('command') && button.dataset.command) {
                input('command').value = button.dataset.command;
            }
            if (input('schedule') && button.dataset.schedule) {
                input('schedule').value = button.dataset.schedule;
            }
            const name = form.querySelector('[name="name"]');
            if (name && name.value.trim() === '') {
                name.value = button.textContent.trim().replace(/\s+/g, ' ').replace(/ (every|nightly).*$/, '');
            }
            render();
        });
    });

    render();
}

function setUpNewWorkerDialog(dialog) {
    const form = dialog.querySelector('[data-worker-form]');

    document.querySelectorAll('[data-worker-new-open]').forEach(button => {
        button.addEventListener('click', () => {
            const radio = form?.querySelector(`[data-worker-type][value="${button.dataset.type}"]`);
            if (radio && !radio.checked) {
                radio.checked = true;
                form.dispatchEvent(new Event('change'));
            }
            dialog.showModal();
        });
    });
    dialog.querySelectorAll('[data-worker-dialog-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('click', event => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
    if (dialog.dataset.openOnLoad === 'true') {
        dialog.showModal();
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-worker-form]').forEach(setUpWorkerForm);
    document.querySelectorAll('[data-worker-dialog]').forEach(setUpNewWorkerDialog);
});
