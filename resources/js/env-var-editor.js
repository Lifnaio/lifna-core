const escapeHtml = text => String(text).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);

const LINE = /^(\s*)(export\s+)?([A-Za-z_][A-Za-z0-9_]*)(\s*=)(.*)$/;

export function parseKey(line) {
    const match = line.match(LINE);
    return match ? match[3] : null;
}

export function highlightLine(line) {
    if (line.trimStart().startsWith('#')) {
        return `<span class="italic text-fg-muted">${escapeHtml(line)}</span>`;
    }
    const match = line.match(LINE);
    if (!match) {
        return escapeHtml(line);
    }
    const [, indent, exported, key, equals, value] = match;
    const quoted = /^\s*["']/.test(value);

    return escapeHtml(indent)
        + (exported ? `<span class="text-pink-400">${escapeHtml(exported)}</span>` : '')
        + `<span class="text-amber-300">${escapeHtml(key)}</span>`
        + `<span class="text-fg-muted">${escapeHtml(equals)}</span>`
        + `<span class="${quoted ? 'text-sky-300' : 'text-emerald-300'}">${escapeHtml(value)}</span>`;
}

const listNames = names => (names.length <= 2 ? names.join(' and ') : `${names.slice(0, 2).join(', ')} and ${names.length - 2} more`);

function flagsFor(key, inheritedFrom, overriddenIn) {
    const flags = [];
    if (key && inheritedFrom[key]) {
        flags.push(`<span class="rounded-full bg-accent-solid/20 px-2 font-sans text-[11px] leading-5 text-purple-200" data-env-flag="override">overrides ${escapeHtml(inheritedFrom[key])}</span>`);
    }
    if (key && overriddenIn[key]) {
        flags.push(`<span class="rounded-full bg-slate-700/80 px-2 font-sans text-[11px] leading-5 text-slate-300" data-env-flag="overridden">overridden in ${escapeHtml(listNames(overriddenIn[key]))}</span>`);
    }

    return flags;
}

export function setUpEnvEditor(form) {
    const textarea = form.querySelector('[data-env-text]');
    const rows = form.querySelector('[data-env-rows]');
    const replace = form.querySelector('[data-env-replace]');
    const locked = form.querySelector('[data-env-locked]');
    const errorsBox = form.querySelector('[data-env-errors]');
    const bar = form.querySelector('[data-env-unsaved]');
    const barText = form.querySelector('[data-env-unsaved-text]');
    const barIcon = form.querySelector('[data-env-unsaved-icon]');
    const save = form.querySelector('[data-env-save]');
    const hint = form.querySelector('[data-env-hint-text]');
    const sharing = form.querySelector('[data-env-sharing-toggle]');
    const toast = document.getElementById('env-var-toast');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
    const inheritedFrom = JSON.parse(form.dataset.inheritedFrom || '{}');
    const overriddenIn = JSON.parse(form.dataset.overriddenIn || '{}');
    const sharingInitial = sharing?.checked;

    let initial = textarea.value;
    let errorLines = new Map();
    let plan = null;
    let previewTimer = null;
    let previewSeq = 0;
    let submitting = false;

    const flash = message => {
        if (!toast) return;
        toast.textContent = message;
        toast.classList.remove('hidden');
        setTimeout(() => toast.classList.add('hidden'), 2500);
    };

    const render = () => {
        const lines = textarea.value.split('\n');
        // Flags sit in a reserved right-hand column so they never cover a value; textarea and rows must wrap identically.
        const reserve = lines.some((line, i) => errorLines.has(i + 1) || flagsFor(parseKey(line), inheritedFrom, overriddenIn).length > 0);
        textarea.classList.toggle('sm:pr-44', reserve);
        const caretLine = document.activeElement === textarea ? textarea.value.slice(0, textarea.selectionStart).split('\n').length - 1 : -1;
        rows.innerHTML = lines
            .map((line, i) => {
                const active = i === caretLine;
                const error = errorLines.get(i + 1);
                const flags = flagsFor(parseKey(line), inheritedFrom, overriddenIn);
                if (error) {
                    flags.unshift(`<span class="rounded-full bg-danger-solid/20 px-2 font-sans text-[11px] leading-5 text-red-200">${escapeHtml(error)}</span>`);
                }
                const gutter = error ? 'text-red-300 bg-danger-solid/20' : (active ? 'text-slate-200' : 'text-fg-muted');
                const marker = flags.length && !error && inheritedFrom[parseKey(line)] ? 'shadow-[inset_2px_0_0_theme(colors.purple.400)]' : '';

                return `<div class="relative flex ${active ? 'bg-surface/5' : ''}" data-env-line="${i + 1}">`
                    + `<span class="w-12 shrink-0 select-none pr-4 text-right ${gutter} ${marker}">${i + 1}</span>`
                    + `<span class="min-w-0 flex-1 whitespace-pre-wrap break-all px-4 ${reserve ? 'sm:pr-44' : ''}">${highlightLine(line) || '&#8203;'}</span>`
                    + (flags.length ? `<span class="pointer-events-none absolute right-3 top-0 hidden flex-wrap justify-end gap-1.5 sm:flex sm:max-w-44">${flags.join('')}</span>` : '')
                    + '</div>';
            })
            .join('');
    };

    const sharingDirty = () => sharing !== null && sharing.checked !== sharingInitial;
    const textDirty = () => textarea.value !== initial;

    const updateBar = () => {
        const dirty = textDirty() || sharingDirty();
        bar.classList.toggle('hidden', !dirty);
        bar.classList.toggle('flex', dirty);
        if (!dirty) return;

        const hasErrors = errorLines.size > 0;
        const parts = [];
        if (plan && textDirty()) {
            ['added', 'changed', 'removed'].forEach(bucket => {
                if (plan[bucket].length) parts.push(`${plan[bucket].length} ${bucket}`);
            });
        }
        if (sharingDirty()) parts.push(sharing.checked ? 'sharing on' : 'sharing off');

        barText.textContent = hasErrors
            ? `Fix ${errorLines.size === 1 ? '1 line' : `${errorLines.size} lines`} before saving`
            : (parts.length ? parts.join(', ') : 'Unsaved changes');
        barIcon.setAttribute('icon', hasErrors ? 'lucide:circle-x' : 'lucide:circle-alert');
        barIcon.classList.toggle('text-danger', hasErrors);
        barIcon.classList.toggle('text-warning', !hasErrors);
        save.disabled = hasErrors;
    };

    const renderErrors = () => {
        if (!plan || plan.errors.length === 0) {
            errorsBox.classList.add('hidden');
            errorsBox.innerHTML = '';
            return;
        }
        errorsBox.innerHTML = '<ul class="space-y-0.5">' + plan.errors
            .map(e => `<li><span class="font-mono text-xs">Line ${e.line}</span> ${escapeHtml(e.message)}</li>`)
            .join('') + '</ul>';
        errorsBox.classList.remove('hidden');
    };

    const runPreview = async () => {
        const seq = ++previewSeq;
        if (!textDirty()) {
            plan = null;
            errorLines = new Map();
            render();
            renderErrors();
            updateBar();
            return;
        }
        try {
            const resp = await fetch(form.dataset.previewUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ env_text: textarea.value, replace: replace.value === '1' }),
            });
            if (!resp.ok) throw new Error(`check failed (${resp.status})`);
            const result = await resp.json();
            if (seq !== previewSeq) return;
            plan = result;
            errorLines = new Map(result.errors.map(e => [e.line, e.message]));
            render();
            renderErrors();
            updateBar();
        } catch (e) {
            if (seq === previewSeq) flash(`Could not check the variables: ${e.message}`);
        }
    };

    const onChange = () => {
        render();
        updateBar();
        clearTimeout(previewTimer);
        previewTimer = setTimeout(runPreview, 300);
    };

    const unlock = (text, replaceAll) => {
        textarea.value = text;
        initial = text;
        replace.value = replaceAll ? '1' : '0';
        locked?.remove();
        if (hint) {
            hint.textContent = replaceAll ? 'Deleting a line removes that variable.' : 'New lines are added to what is already set.';
        }
        render();
        updateBar();
    };

    textarea.addEventListener('input', onChange);
    ['keyup', 'click', 'focus', 'blur'].forEach(event => textarea.addEventListener(event, render));
    textarea.addEventListener('keydown', event => {
        if (event.key === 's' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            if (!save.disabled) form.requestSubmit();
        }
    });

    form.querySelector('[data-env-reveal]')?.addEventListener('click', async event => {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            const resp = await fetch(form.dataset.exportUrl, { headers: { Accept: 'application/json' } });
            if (!resp.ok) throw new Error(`reveal failed (${resp.status})`);
            unlock((await resp.json()).text, true);
            textarea.focus();
        } catch (e) {
            button.disabled = false;
            flash(`Reveal failed: ${e.message}`);
        }
    });
    form.querySelector('[data-env-skip]')?.addEventListener('click', () => {
        unlock('', false);
        textarea.focus();
    });

    form.querySelectorAll('[data-env-override]').forEach(button => button.addEventListener('click', () => {
        if (form.contains(locked) && locked.isConnected) unlock('', false);
        const key = button.dataset.envOverride;
        const prefix = textarea.value === '' || textarea.value.endsWith('\n') ? '' : '\n';
        textarea.value += `${prefix}${key}=`;
        textarea.focus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        onChange();
    }));

    sharing?.addEventListener('change', () => {
        form.querySelector('[data-env-sharing-on]')?.classList.toggle('hidden', !sharing.checked);
        form.querySelector('[data-env-sharing-off]')?.classList.toggle('hidden', sharing.checked);
        updateBar();
    });

    form.querySelector('[data-env-reset]')?.addEventListener('click', () => {
        textarea.value = initial;
        if (sharing) {
            sharing.checked = sharingInitial;
            sharing.dispatchEvent(new Event('change'));
        }
        onChange();
    });

    form.addEventListener('submit', event => {
        if (save.disabled) {
            event.preventDefault();
            return;
        }
        submitting = true;
    });
    window.addEventListener('beforeunload', event => {
        if (!submitting && (textDirty() || sharingDirty())) event.preventDefault();
    });

    render();
    updateBar();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-env-form]').forEach(setUpEnvEditor);
});
