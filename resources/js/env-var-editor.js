const escapeHtml = text => String(text).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);

export const MASK = '••••••••';

const LINE = /^(\s*)(export\s+)?([A-Za-z_][A-Za-z0-9_]*)(\s*=)(.*)$/;

export function parseKey(line) {
    const match = line.match(LINE);
    return match ? match[3] : null;
}

export function highlightLine(line) {
    if (line.trimStart().startsWith('#')) {
        return `<span class="italic text-terminal-muted">${escapeHtml(line)}</span>`;
    }
    const match = line.match(LINE);
    if (!match) {
        return escapeHtml(line);
    }
    const [, indent, exported, key, equals, value] = match;
    const masked = value.trim() === MASK;
    const quoted = /^\s*["']/.test(value);
    const tone = masked ? 'text-terminal-muted' : (quoted ? 'text-sky-300' : 'text-emerald-300');

    return escapeHtml(indent)
        + (exported ? `<span class="text-pink-400">${escapeHtml(exported)}</span>` : '')
        + `<span class="text-amber-300">${escapeHtml(key)}</span>`
        + `<span class="text-terminal-muted">${escapeHtml(equals)}</span>`
        + `<span class="${tone}">${escapeHtml(value)}</span>`;
}

/** Swap each masked value for the real one, leaving every line the person has already changed alone. */
export function revealText(text, values) {
    return text.split('\n').map(line => {
        const match = line.match(LINE);
        if (!match || match[5].trim() !== MASK || !(match[3] in values)) return line;
        return `${match[1]}${match[2] ?? ''}${match[3]}${match[4]}${quoteIfNeeded(values[match[3]])}`;
    }).join('\n');
}

function quoteIfNeeded(value) {
    return /^[A-Za-z0-9_./:@%+,-]*$/.test(value) ? value : `"${value.replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n/g, '\\n')}"`;
}

const listNames = names => (names.length <= 2 ? names.join(' and ') : `${names.slice(0, 2).join(', ')} and ${names.length - 2} more`);

function noteFor(key, inheritedFrom, overriddenIn) {
    if (key && inheritedFrom[key]) return `overrides ${inheritedFrom[key] === 'project' ? 'site-wide' : inheritedFrom[key]}`;
    if (key && overriddenIn[key]) return `overridden in ${listNames(overriddenIn[key])}`;
    return null;
}

export function setUpEnvEditor(form) {
    const textarea = form.querySelector('[data-env-text]');
    const rows = form.querySelector('[data-env-rows]');
    const errorsBox = form.querySelector('[data-env-errors]');
    const status = form.querySelector('[data-env-status]');
    const reviewButton = form.querySelector('[data-env-review]');
    const resetButton = form.querySelector('[data-env-reset]');
    const panel = form.querySelector('[data-env-review-panel]');
    const list = form.querySelector('[data-env-review-list]');
    const confirmRow = form.querySelector('[data-env-confirm-row]');
    const confirm = form.querySelector('[data-env-confirm]');
    const confirmText = form.querySelector('[data-env-confirm-text]');
    const save = form.querySelector('[data-env-save]');
    const toggles = Array.from(form.querySelectorAll('[data-env-sharing-toggle]'));
    const toast = document.getElementById('env-var-toast');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const inheritedFrom = JSON.parse(form.dataset.inheritedFrom || '{}');
    const overriddenIn = JSON.parse(form.dataset.overriddenIn || '{}');
    const scopeName = form.dataset.scopeName || 'this environment';
    const togglesInitial = toggles.map(t => t.checked);

    let initial = textarea.value;
    let errorLines = new Map();
    let plan = null;
    let previewTimer = null;
    let previewSeq = 0;
    let submitting = false;
    let revealed = false;

    const flash = message => {
        if (!toast) return;
        toast.textContent = message;
        toast.classList.remove('hidden');
        setTimeout(() => toast.classList.add('hidden'), 3000);
    };

    const render = () => {
        const lines = textarea.value.split('\n');
        const caretLine = document.activeElement === textarea ? textarea.value.slice(0, textarea.selectionStart).split('\n').length - 1 : -1;
        const reserve = lines.some((line, i) => errorLines.has(i + 1) || noteFor(parseKey(line), inheritedFrom, overriddenIn));
        textarea.classList.toggle('sm:pr-48', reserve);
        rows.innerHTML = lines.map((line, i) => {
            const error = errorLines.get(i + 1);
            const note = error ?? noteFor(parseKey(line), inheritedFrom, overriddenIn);
            const gutter = error ? 'text-red-300 bg-danger-solid/20' : (i === caretLine ? 'text-terminal-fg' : 'text-terminal-muted');
            return `<div class="relative flex ${i === caretLine ? 'bg-white/5' : ''}" data-env-line="${i + 1}">`
                + `<span class="w-12 shrink-0 select-none pr-4 text-right ${gutter}">${i + 1}</span>`
                + `<span class="min-w-0 flex-1 whitespace-pre-wrap break-words px-4 ${reserve ? 'sm:pr-48' : ''}">${highlightLine(line) || '&#8203;'}</span>`
                + (note ? `<span class="pointer-events-none absolute right-3 top-0 hidden max-w-44 truncate font-sans text-xs leading-6 sm:block ${error ? 'text-red-300' : 'text-amber-300'}"># ${escapeHtml(note)}</span>` : '')
                + '</div>';
        }).join('');
    };

    const textDirty = () => textarea.value !== initial;
    const togglesDirty = () => toggles.some((t, i) => t.checked !== togglesInitial[i]);
    const changeCount = () => (plan && textDirty() ? plan.added.length + plan.changed.length + plan.removed.length : 0);

    const updateState = () => {
        const dirty = (textDirty() && changeCount() > 0) || togglesDirty();
        const hasErrors = errorLines.size > 0;
        reviewButton.disabled = !dirty || hasErrors;
        resetButton.hidden = !textDirty() && !togglesDirty();
        status.textContent = hasErrors
            ? `Fix ${errorLines.size === 1 ? '1 line' : `${errorLines.size} lines`} first`
            : (dirty ? `${changeCount() + (togglesDirty() ? 1 : 0)} unsaved ${changeCount() + (togglesDirty() ? 1 : 0) === 1 ? 'change' : 'changes'}` : 'No unsaved changes');
        if (!dirty || hasErrors) hideReview();
    };

    const renderErrors = () => {
        if (!plan || plan.errors.length === 0) {
            errorsBox.classList.add('hidden');
            errorsBox.innerHTML = '';
            return;
        }
        errorsBox.innerHTML = '<ul class="space-y-0.5">' + plan.errors
            .map(e => `<li><span class="font-mono text-xs">Line ${e.line}</span> ${escapeHtml(e.message)}</li>`).join('') + '</ul>';
        errorsBox.classList.remove('hidden');
    };

    const runPreview = async () => {
        const seq = ++previewSeq;
        if (!textDirty()) {
            plan = null;
            errorLines = new Map();
            render();
            renderErrors();
            updateState();
            return;
        }
        try {
            const resp = await fetch(form.dataset.previewUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ env_text: textarea.value, replace: true }),
            });
            if (!resp.ok) throw new Error(`check failed (${resp.status})`);
            const result = await resp.json();
            if (seq !== previewSeq) return;
            plan = result;
            errorLines = new Map(result.errors.map(e => [e.line, e.message]));
            render();
            renderErrors();
            updateState();
        } catch (e) {
            if (seq === previewSeq) flash(`Could not check the variables: ${e.message}`);
        }
    };

    const onChange = () => {
        render();
        clearTimeout(previewTimer);
        previewTimer = setTimeout(runPreview, 250);
        reviewButton.disabled = true;
        resetButton.hidden = !textDirty() && !togglesDirty();
        hideReview(); // the list describes the text as it was, so it must not be confirmed for newer text
    };

    function hideReview() {
        panel.classList.add('hidden');
        reviewButton.hidden = false;
    }

    const showReview = () => {
        const tones = {
            added: ['bg-success-soft text-success-fg border-success-line', 'Add'],
            changed: ['bg-info-soft text-info-fg border-info-line', 'Change'],
            removed: ['bg-danger-soft text-danger-fg border-danger-line', 'Remove'],
        };
        const items = [];
        if (plan && textDirty()) {
            ['added', 'changed', 'removed'].forEach(bucket => plan[bucket].forEach(item => {
                const [tone, label] = tones[bucket];
                items.push(`<li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5 ${bucket === 'removed' ? 'bg-danger-soft/40' : ''}" data-env-review-item="${bucket}">`
                    + `<span class="min-w-0"><span class="block break-all font-mono text-xs text-fg">${escapeHtml(item.key)}</span>`
                    + (item.note ? `<span class="block text-xs text-fg-muted">${escapeHtml(item.note)}</span>` : '') + '</span>'
                    + `<span class="inline-flex h-5 items-center rounded-full border px-2 text-xs font-medium ${tone}">${label}</span></li>`);
            }));
        }
        toggles.forEach((t, i) => {
            if (t.checked !== togglesInitial[i]) {
                const label = t.closest('label')?.querySelector('.text-sm')?.textContent.trim() ?? 'sharing';
                items.push(`<li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2.5"><span class="text-sm text-fg">Share with ${escapeHtml(label.charAt(0).toLowerCase() + label.slice(1))}</span>`
                    + `<span class="inline-flex h-5 items-center rounded-full border px-2 text-xs font-medium bg-subtle text-fg-muted border-line">${t.checked ? 'Turn on' : 'Turn off'}</span></li>`);
            }
        });
        list.innerHTML = items.join('');
        const removed = plan && textDirty() ? plan.removed.map(item => item.key) : [];
        confirmRow.classList.toggle('hidden', removed.length === 0);
        confirmRow.classList.toggle('flex', removed.length > 0);
        confirm.checked = false;
        confirm.required = removed.length > 0;
        confirmText.textContent = `Yes, remove ${listNames(removed)} from ${scopeName}`;
        panel.classList.remove('hidden');
        reviewButton.hidden = true;
        panel.focus();
    };

    const loadValues = async () => {
        const resp = await fetch(form.dataset.exportUrl, { headers: { Accept: 'application/json' } });
        if (!resp.ok) throw new Error(`failed (${resp.status})`);
        return (await resp.json()).values ?? {};
    };

    textarea.addEventListener('input', onChange);
    ['keyup', 'click', 'focus', 'blur'].forEach(event => textarea.addEventListener(event, render));

    form.querySelector('[data-env-reveal]')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        if (revealed) return;
        button.disabled = true;
        try {
            const values = await loadValues();
            const wasDirty = textDirty();
            textarea.value = revealText(textarea.value, values);
            initial = revealText(initial, values);
            revealed = true;
            button.classList.add('hidden');
            if (wasDirty) onChange(); else render();
            flash('Values revealed. They are hidden again when you leave the page.');
        } catch (e) {
            button.disabled = false;
            flash(`Reveal ${e.message}`);
        }
    });

    form.querySelector('[data-env-download]')?.addEventListener('click', async () => {
        try {
            const values = await loadValues();
            const text = Object.entries(values).map(([key, value]) => `${key}=${quoteIfNeeded(value)}`).join('\n') + '\n';
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
            link.download = '.env';
            link.click();
            URL.revokeObjectURL(link.href);
        } catch (e) {
            flash(`Download ${e.message}`);
        }
    });

    document.querySelectorAll('[data-env-override]').forEach(button => button.addEventListener('click', () => {
        const key = button.dataset.envOverride;
        const existing = textarea.value.split('\n').findIndex(line => parseKey(line) === key);
        if (existing !== -1) {
            const end = textarea.value.split('\n').slice(0, existing + 1).join('\n').length;
            textarea.focus();
            textarea.setSelectionRange(end, end);
            return;
        }
        const prefix = textarea.value === '' || textarea.value.endsWith('\n') ? '' : '\n';
        textarea.value += `${prefix}${key}=`;
        textarea.focus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        onChange();
    }));

    document.querySelectorAll('[data-env-restore]').forEach(button => button.addEventListener('click', () => {
        const kept = textarea.value.split('\n').filter(line => parseKey(line) !== button.dataset.envRestore);
        textarea.value = kept.join('\n');
        button.disabled = true;
        textarea.focus();
        onChange();
    }));

    toggles.forEach(t => t.addEventListener('change', () => {
        hideReview();
        updateState();
    }));
    reviewButton.addEventListener('click', showReview);
    form.querySelector('[data-env-back]')?.addEventListener('click', () => {
        hideReview();
        textarea.focus();
    });
    resetButton.addEventListener('click', () => {
        textarea.value = initial;
        toggles.forEach((t, i) => { t.checked = togglesInitial[i]; });
        onChange();
    });

    form.addEventListener('submit', event => {
        if (confirm.required && !confirm.checked) {
            event.preventDefault();
            confirm.focus();
            flash('Tick the box to confirm the removals.');
            return;
        }
        submitting = true;
        save.disabled = true;
    });
    window.addEventListener('beforeunload', event => {
        if (!submitting && (textDirty() || togglesDirty())) event.preventDefault();
    });

    render();
    updateState();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-env-form]').forEach(setUpEnvEditor);
});
