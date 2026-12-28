{{-- One command at a time, for servers without the shell broker behind the live console (see shell-modal). --}}
<x-lifna::dialog id="console-dialog" :title="'Console: ' . $env->label()" class="h-[min(48rem,calc(100dvh-2rem))] !max-w-5xl">
    <form class="flex h-full min-h-72 flex-col gap-3" data-console data-run-url="{{ route('environments.console-run', [$site->slug, $env->slug]) }}"
        data-production="{{ $env->isProduction() ? '1' : '0' }}">
        <div class="-mx-1 flex shrink-0 items-center gap-2 overflow-x-auto p-1">
            <span class="mr-1 shrink-0 text-xs font-medium text-fg-muted">Common commands:</span>
            @foreach (['drush status', 'drush cr', 'drush updb -y', 'drush config:status', 'composer outdated --direct'] as $command)
                <x-lifna::button type="button" size="sm" variant="secondary" class="shrink-0 font-mono"
                    data-console-fill="{{ $command }}">{{ $command }}</x-lifna::button>
            @endforeach
        </div>

        <div
            class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-card bg-terminal font-mono text-[13px] leading-6 text-terminal-fg ring-1 ring-terminal-line [color-scheme:dark] focus-within:ring-2 focus-within:ring-accent">
            <div class="flex min-h-10 shrink-0 items-center justify-between gap-2 border-b border-terminal-line bg-terminal-header py-1 pl-4 pr-2 text-xs">
                <span class="flex min-w-0 items-center gap-2">
                    <span @class([
                        'h-2 w-2 shrink-0 rounded-full',
                        'bg-terminal-error' => $env->isProduction(),
                        'bg-terminal-success' => !$env->isProduction(),
                    ]) aria-hidden="true"></span>
                    <span class="truncate text-terminal-muted">{{ $env->isProduction() ? 'Live site' : $site->name . ' / ' . $env->label() }}</span>
                </span>
                <span class="flex shrink-0 items-center" data-console-tools hidden>
                    @foreach (['copy' => ['Copy', 'lucide:copy'], 'download' => ['Download', 'lucide:download'], 'clear' => ['Clear', 'lucide:eraser']] as $tool => [$toolLabel, $toolIcon])
                        <button type="button" data-console-{{ $tool }}
                            class="flex h-7 items-center gap-1.5 rounded-control px-2 text-terminal-muted hover:bg-terminal-line hover:text-terminal-fg focus-visible:outline focus-visible:outline-2 focus-visible:outline-accent">
                            <iconify-icon icon="{{ $toolIcon }}" aria-hidden="true"></iconify-icon><span>{{ $toolLabel }}</span>
                        </button>
                    @endforeach
                </span>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto px-4 py-3 focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-accent"
                tabindex="0" role="log" aria-label="Commands and their output" data-console-screen>
                <p class="text-terminal-muted" data-console-intro>Type a command and press Enter. Commands start in the project folder.</p>
                <div data-console-entries></div>
                <div class="flex items-start gap-2">
                    <label for="console-command" class="sr-only">Command</label>
                    <span class="select-none text-terminal-success" aria-hidden="true">$</span>
                    <textarea id="console-command" rows="1" maxlength="{{ \App\Services\ConsoleCommandService::MAX_COMMAND_LENGTH }}" required autofocus spellcheck="false"
                        autocomplete="off" autocapitalize="off" aria-describedby="console-help"
                        class="block min-w-0 flex-1 resize-none overflow-hidden border-0 bg-transparent p-0 font-mono text-base leading-6 text-terminal-fg caret-terminal-fg focus:outline-none focus:ring-0 sm:text-[13px] sm:leading-6"></textarea>
                </div>
            </div>
        </div>

        <div class="flex shrink-0 items-center justify-between gap-4">
            <p id="console-help" class="text-xs text-fg-muted">
                One command at a time, for up to 15 minutes. It can't answer questions, so add <code class="whitespace-nowrap font-mono">-y</code> where a
                command asks. The activity log records the command, not its output.
            </p>
            <x-lifna::button type="submit" icon="lucide:play" class="shrink-0" data-console-run>Run</x-lifna::button>
        </div>
    </form>
</x-lifna::dialog>

@if ($env->isProduction())
    <x-lifna::dialog id="console-confirm" title="Run this on Production?" size="sm">
        <p class="text-fg-muted">It runs on the live site and can affect visitors straight away.</p>
        <p class="mt-3 break-all rounded-md bg-subtle px-3 py-2 font-mono text-xs text-fg" data-console-confirm-command></p>
        <x-slot:footer>
            <x-lifna::button variant="secondary" type="button" data-console-cancel data-lifna-initial-focus>Cancel</x-lifna::button>
            <x-lifna::button variant="danger" type="button" data-console-confirm>Run on Production</x-lifna::button>
        </x-slot:footer>
    </x-lifna::dialog>
@endif

<script>
    (function() {
        const form = document.querySelector('[data-console]');
        const input = document.getElementById('console-command');
        const runButton = form.querySelector('[data-console-run]');
        const screen = form.querySelector('[data-console-screen]');
        const entries = form.querySelector('[data-console-entries]');
        const tools = form.querySelector('[data-console-tools]');
        const intro = form.querySelector('[data-console-intro]');
        const confirmDialog = document.getElementById('console-confirm');
        const headers = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
        };
        const history = [];
        let historyAt = 0;
        let draft = '';
        let running = false;

        const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
        const toBottom = () => screen.scrollTop = screen.scrollHeight;
        const fitInput = () => {
            input.style.height = 'auto';
            input.style.height = input.scrollHeight + 'px';
        };
        const setInput = value => {
            input.value = value;
            fitInput();
            input.focus();
            input.setSelectionRange(value.length, value.length);
        };
        const line = (text, tone) => {
            const row = document.createElement('div');
            row.className = 'min-h-6 whitespace-pre-wrap [overflow-wrap:anywhere] ' + (tone || '');
            row.textContent = text;
            return row;
        };
        const toneOf = text => /\[error\]|^\s*(PHP )?(fatal )?error\b/i.test(text) ? 'text-terminal-error' :
            /\[warning\]|^\s*warning\b/i.test(text) ? 'text-terminal-warning' :
            /\[(success|ok)\]/i.test(text) ? 'text-terminal-success' : '';
        // Some tools send colour codes even without a terminal, and they would show as stray characters.
        const clean = text => text.replace(/\x1b\[[0-9;?]*[A-Za-z]/g, '').replace(/\r\n/g, '\n').replace(/\n+$/, '');

        function addEntry(command) {
            const entry = document.createElement('div');
            entry.className = 'mb-4';
            const prompt = line('', 'font-semibold');
            const sign = document.createElement('span');
            sign.className = 'select-none font-normal text-terminal-success';
            sign.textContent = '$ ';
            prompt.append(sign, command);
            const output = document.createElement('div');
            const status = line('Starting…', 'text-terminal-muted');
            entry.append(prompt, output, status);
            entries.append(entry);
            intro.hidden = true;
            tools.hidden = false;
            toBottom();
            return {
                print: text => output.append(...text.split('\n').map(part => line(part, toneOf(part)))),
                status: (text, tone) => {
                    // Rewriting the same words would make screen readers repeat them on every poll.
                    if (status.textContent !== text) status.textContent = text;
                    status.className = 'min-h-6 ' + (tone || 'text-terminal-muted');
                },
            };
        }

        async function run() {
            const command = input.value.trim();
            if (!command || running) return;
            running = true;
            runButton.disabled = true;
            if (history[history.length - 1] !== command) history.push(command);
            historyAt = history.length;
            draft = '';
            setInput('');
            const entry = addEntry(command);
            try {
                const response = await fetch(form.dataset.runUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers,
                    body: JSON.stringify({
                        command,
                        confirm_production: form.dataset.production === '1'
                    }),
                });
                const started = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(started.message || 'The command could not be started.');

                let misses = 0;
                for (;;) {
                    let result = null;
                    try {
                        const poll = await fetch(started.result_url, {
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers
                        });
                        if (poll.ok) result = await poll.json();
                    } catch (error) {
                        // A dropped poll doesn't stop the command, so ask again.
                    }
                    if (!result) {
                        if (++misses >= 10) throw new Error(
                            'Lost contact while the command was running. It may still finish. Check the activity log for how it ended.');
                    } else if (result.running) {
                        misses = 0;
                        entry.status(result.status === 'pending' ? (result.waiting_for || 'Waiting for the server…') : 'Running…');
                    } else {
                        const time = result.duration_seconds === null ? '' : ' after ' + result.duration_seconds + ' s';
                        entry.print(clean(result.output) || '(no output)');
                        entry.status((result.success ? 'Finished' : 'Failed' + (result.exit_code === null ? '' : ' with exit code ' + result
                                .exit_code)) +
                            time + (result.truncated ? '. The output was cut short.' : ''), result.success ? '' : 'text-terminal-error');
                        break;
                    }
                    await wait(2000);
                }
            } catch (error) {
                entry.print(error.message);
                entry.status('Failed', 'text-terminal-error');
            } finally {
                running = false;
                runButton.disabled = false;
                toBottom();
            }
        }

        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!input.value.trim() || running) return;
            if (!confirmDialog) {
                run();
                return;
            }
            confirmDialog.querySelector('[data-console-confirm-command]').textContent = input.value.trim();
            window.lifnaOpenDialog('console-confirm', input);
        });
        input.addEventListener('input', fitInput);
        input.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                form.requestSubmit();
                return;
            }
            // In a command of several lines the arrows move between its lines.
            if (!['ArrowUp', 'ArrowDown'].includes(event.key) || input.value.includes('\n')) return;
            const next = historyAt + (event.key === 'ArrowUp' ? -1 : 1);
            if (next < 0 || next > history.length) return;
            event.preventDefault();
            if (historyAt === history.length) draft = input.value;
            historyAt = next;
            setInput(next === history.length ? draft : history[next]);
        });
        screen.addEventListener('click', event => {
            // Clicking anywhere in a terminal puts you at the prompt, unless you are selecting output.
            if (event.target !== input && window.getSelection().isCollapsed) input.focus({
                preventScroll: true
            });
        });
        form.addEventListener('click', event => {
            const fill = event.target.closest('[data-console-fill]');
            if (fill) setInput(fill.dataset.consoleFill);
        });

        form.querySelector('[data-console-clear]').addEventListener('click', () => {
            // The running command keeps its place, so its output still has somewhere to go.
            [...entries.children].slice(0, running ? -1 : undefined).forEach(entry => entry.remove());
            tools.hidden = !entries.childElementCount;
            intro.hidden = !tools.hidden;
            input.focus();
        });
        form.querySelector('[data-console-copy]').addEventListener('click', async event => {
            const label = event.currentTarget.querySelector('span');
            try {
                await navigator.clipboard.writeText(entries.innerText.trim());
                label.textContent = 'Copied';
            } catch (error) {
                label.textContent = 'Could not copy';
            }
            setTimeout(() => label.textContent = 'Copy', 1500);
        });
        form.querySelector('[data-console-download]').addEventListener('click', () => {
            const link = document.createElement('a');
            link.href = URL.createObjectURL(new Blob([entries.innerText.trim() + '\n'], {
                type: 'text/plain'
            }));
            link.download = 'console-output.txt';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        });

        confirmDialog?.querySelector('[data-console-cancel]').addEventListener('click', () => confirmDialog.close());
        confirmDialog?.querySelector('[data-console-confirm]').addEventListener('click', () => {
            confirmDialog.close();
            run();
        });
    })();
</script>
