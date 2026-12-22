const TOKEN = /(\s+)|("(?:[^"\\]|\\.)*"?|'[^']*'?)|(&&|\|\||[|;]|>>?|<)|(\$\{?[A-Za-z_][A-Za-z0-9_]*\}?)|([^\s"'|;&<>$]+|\$)/g;

const escapeHtml = text => text.replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);

export function highlightLine(line) {
    if (line.trimStart().startsWith('#')) {
        return `<span class="italic text-terminal-muted">${escapeHtml(line)}</span>`;
    }

    let html = '';
    let expectCommand = true;
    for (const match of line.matchAll(TOKEN)) {
        const [text, space, string, operator, variable, word] = match;
        if (space !== undefined) {
            html += text;
        } else if (string !== undefined) {
            html += `<span class="text-sky-300">${escapeHtml(text)}</span>`;
            expectCommand = false;
        } else if (operator !== undefined) {
            html += `<span class="text-terminal-fg">${escapeHtml(text)}</span>`;
            expectCommand = true;
        } else if (variable !== undefined) {
            html += `<span class="text-violet-300">${escapeHtml(text)}</span>`;
            expectCommand = false;
        } else if (word !== undefined && expectCommand && /^[A-Za-z_][A-Za-z0-9_]*=/.test(word)) {
            html += `<span class="text-violet-300">${escapeHtml(text)}</span>`;
        } else if (word !== undefined && expectCommand) {
            html += `<span class="text-amber-300">${escapeHtml(text)}</span>`;
            expectCommand = false;
        } else if (word !== undefined && word.startsWith('-')) {
            html += `<span class="text-pink-400">${escapeHtml(text)}</span>`;
        } else {
            html += `<span class="text-emerald-300">${escapeHtml(text)}</span>`;
        }
    }

    return html;
}

function setUpEditor(root, onChange) {
    const textarea = root.querySelector('textarea');
    const rows = root.querySelector('[data-command-rows]');
    const restore = document.querySelector(`[data-command-restore="${root.dataset.commandEditor}"]`);
    const badge = document.querySelector(`[data-command-badge="${root.dataset.commandEditor}"]`);
    const initial = textarea.value;
    const fallback = root.dataset.default ?? '';

    const render = () => {
        const lines = textarea.value.split('\n');
        const caretLine = document.activeElement === textarea ? textarea.value.slice(0, textarea.selectionStart).split('\n').length - 1 : -1;
        rows.innerHTML = lines
            .map((line, i) => {
                const active = i === caretLine;
                return `<div class="flex ${active ? 'bg-surface/5' : ''}">`
                    + `<span class="w-12 shrink-0 select-none pr-4 text-right ${active ? 'text-terminal-fg' : 'text-terminal-muted'}">${i + 1}</span>`
                    + `<span class="min-w-0 flex-1 whitespace-pre-wrap break-words px-4">${highlightLine(line) || '&#8203;'}</span>`
                    + '</div>';
            })
            .join('');

        const isDefault = textarea.value.replace(/\s+$/gm, '').trim() === fallback;
        restore?.classList.toggle('hidden', isDefault || textarea.readOnly);
        if (badge) {
            badge.textContent = isDefault ? 'Lifna default' : 'Custom';
            badge.classList.toggle('bg-subtle', isDefault);
            badge.classList.toggle('text-fg-muted', isDefault);
            badge.classList.toggle('bg-accent-soft', !isDefault);
            badge.classList.toggle('text-accent-fg', !isDefault);
        }
    };

    textarea.addEventListener('input', () => {
        render();
        onChange();
    });
    ['keyup', 'click', 'focus', 'blur'].forEach(event => textarea.addEventListener(event, render));
    textarea.addEventListener('keydown', event => {
        if (event.key === 'Tab' && !event.shiftKey && !textarea.readOnly) {
            event.preventDefault();
            textarea.setRangeText('    ', textarea.selectionStart, textarea.selectionEnd, 'end');
            textarea.dispatchEvent(new Event('input'));
        }
        if (event.key === 's' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            textarea.form?.requestSubmit();
        }
    });
    restore?.addEventListener('click', () => {
        textarea.value = fallback;
        textarea.dispatchEvent(new Event('input'));
        textarea.focus();
    });

    render();

    return {
        dirty: () => textarea.value !== initial,
        reset: () => {
            textarea.value = initial;
            render();
        },
    };
}

function setUpTabs(container) {
    const tabs = Array.from(container.querySelectorAll('[data-command-tab]'));
    const select = tab => {
        tabs.forEach(other => {
            const selected = other === tab;
            other.setAttribute('aria-selected', selected ? 'true' : 'false');
            other.tabIndex = selected ? 0 : -1;
            container.querySelector(`[data-command-panel="${other.dataset.commandTab}"]`)?.classList.toggle('hidden', !selected);
        });
    };

    tabs.forEach((tab, i) => {
        tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
        tab.addEventListener('click', () => select(tab));
        tab.addEventListener('keydown', event => {
            const step = { ArrowRight: 1, ArrowLeft: -1 }[event.key];
            if (step) {
                event.preventDefault();
                const next = tabs[(i + step + tabs.length) % tabs.length];
                select(next);
                next.focus();
            }
        });
    });
}

export function setUpCommandEditors(form) {
    form.querySelectorAll('[data-command-tabs]').forEach(setUpTabs);
    const bar = form.querySelector('[data-command-unsaved]');
    const count = form.querySelector('[data-command-unsaved-count]');
    let submitting = false;
    let editors = [];

    const runnable = type => {
        const textarea = form.querySelector(`[data-command-panel="${type}"] textarea`);
        return textarea ? textarea.value.split('\n').filter(line => line.trim() !== '' && !line.trim().startsWith('#')).length : 0;
    };
    const choices = [...new Set(Array.from(form.querySelectorAll('[data-command-choice]')).map(radio => radio.dataset.commandChoice))];
    const inheritsNow = key => form.querySelector(`[data-command-choice="${key}"][value="1"]`)?.checked ?? false;
    const update = () => {
        choices.forEach(key => {
            const inheriting = inheritsNow(key);
            form.querySelectorAll(`[data-command-inherited="${key}"]`).forEach(el => el.classList.toggle('hidden', !inheriting));
            form.querySelector(`[data-command-own="${key}"]`)?.classList.toggle('hidden', inheriting);
            form.querySelector(`[data-command-use-inherited="${key}"]`)?.classList.toggle('hidden', inheriting);
            form.querySelectorAll(`[data-command-choice-badge="${key}"] [data-when]`).forEach(badge => {
                badge.classList.toggle('hidden', (badge.dataset.when === 'inherit') !== inheriting);
            });
        });
        form.querySelectorAll('[data-command-inherit]').forEach(box => {
            form.querySelector(`[data-command-inherited="${box.dataset.commandInherit}"]`)?.classList.toggle('hidden', !box.checked);
            form.querySelector(`[data-command-own="${box.dataset.commandInherit}"]`)?.classList.toggle('hidden', box.checked);
        });
        form.querySelectorAll('[data-command-tab-count]').forEach(count => {
            const type = count.dataset.commandTabCount;
            const n = runnable(form.querySelector(`[data-command-inherit="${type}"]`)?.checked ? 'production' : type);
            count.textContent = n;
            count.classList.toggle('hidden', n === 0);
        });

        const dirty = editors.filter(editor => editor.dirty()).length;
        bar?.classList.toggle('hidden', dirty === 0);
        bar?.classList.toggle('flex', dirty > 0);
        if (count) {
            count.textContent = bar || dirty > 0 ? `${dirty} unsaved ${dirty === 1 ? 'change' : 'changes'}` : 'Saved commands apply from the next release.';
        }
    };

    editors = Array.from(form.querySelectorAll('[data-command-editor]')).map(root => setUpEditor(root, update));
    form.querySelectorAll('[data-command-inherit]').forEach(box => {
        const initial = box.checked;
        box.addEventListener('change', update);
        editors.push({
            dirty: () => box.checked !== initial,
            reset: () => {
                box.checked = initial;
            },
        });
    });
    choices.forEach(key => {
        const initial = inheritsNow(key);
        form.querySelectorAll(`[data-command-choice="${key}"]`).forEach(radio => radio.addEventListener('change', update));
        form.querySelector(`[data-command-use-inherited="${key}"]`)?.addEventListener('click', () => {
            const radio = form.querySelector(`[data-command-choice="${key}"][value="1"]`);
            radio.checked = true;
            update();
            radio.focus();
        });
        editors.push({
            dirty: () => inheritsNow(key) !== initial,
            reset: () => {
                const radio = form.querySelector(`[data-command-choice="${key}"][value="${initial ? 1 : 0}"]`);
                if (radio) radio.checked = true;
            },
        });
    });
    form.querySelectorAll('[data-command-tab-link]').forEach(link => link.addEventListener('click', () => {
        form.querySelector(`[data-command-tab="${link.dataset.commandTabLink}"]`)?.click();
    }));
    form.querySelector('[data-command-reset]')?.addEventListener('click', () => {
        editors.forEach(editor => editor.reset());
        update();
    });
    form.addEventListener('submit', () => {
        submitting = true;
    });
    window.addEventListener('beforeunload', event => {
        if (!submitting && editors.some(editor => editor.dirty())) {
            event.preventDefault();
        }
    });
    update();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-command-form]').forEach(setUpCommandEditors);
});
