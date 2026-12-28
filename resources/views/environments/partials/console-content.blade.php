{{-- The live console where this install has the shell broker; otherwise one command at a time, which every server can run. --}}
@if ($liveConsole)
    <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-fg-muted">Opens a terminal in {{ $env->label() }}'s container. Every session is recorded in the activity log.</p>
        <x-lifna::button type="button" icon="lucide:terminal" data-shell-open data-start-url="{{ route('environments.shell-start', [$site->slug, $env->slug]) }}"
            data-env-name="{{ $env->label() }}" data-is-prod="{{ $env->isProduction() ? '1' : '0' }}">Open console</x-lifna::button>
    </div>
@else
    <form class="space-y-3" data-console data-run-url="{{ route('environments.console-run', [$site->slug, $env->slug]) }}"
        data-production="{{ $env->isProduction() ? '1' : '0' }}">
        <div class="flex flex-wrap items-center gap-2">
            <span class="mr-1 text-xs font-medium text-fg-muted">Common commands:</span>
            @foreach (['drush status', 'drush cr', 'drush updb -y', 'drush config:status', 'composer outdated --direct'] as $command)
                <x-lifna::button type="button" size="sm" variant="secondary" class="font-mono"
                    data-console-fill="{{ $command }}">{{ $command }}</x-lifna::button>
            @endforeach
        </div>
        <div class="flex items-start gap-2 max-sm:flex-col">
            <label for="console-command" class="sr-only">Command</label>
            <div
                class="flex w-full min-w-0 flex-1 items-start rounded-card bg-terminal font-mono text-sm leading-6 ring-1 ring-terminal-line focus-within:ring-2 focus-within:ring-accent">
                <span class="select-none py-1 pl-3 text-terminal-muted" aria-hidden="true">$</span>
                <textarea id="console-command" rows="1" maxlength="{{ \App\Services\ConsoleCommandService::MAX_COMMAND_LENGTH }}" required spellcheck="false"
                    autocomplete="off" autocapitalize="off" placeholder="drush status" aria-describedby="console-help"
                    class="block w-full resize-y border-0 bg-transparent px-2 py-1 font-mono text-sm leading-6 text-terminal-fg caret-terminal-fg placeholder:text-terminal-muted focus:outline-none focus:ring-0"></textarea>
            </div>
            <x-lifna::button type="submit" icon="lucide:play" data-console-run>Run</x-lifna::button>
        </div>
        <p id="console-help" class="text-xs text-fg-muted">
            Runs in {{ $env->label() }}'s project folder, one command at a time, for up to 15 minutes. It can't answer questions, so add <code
                class="whitespace-nowrap font-mono">-y</code> where a command asks. The command is recorded in the activity log, without its output.
        </p>
        <p class="text-xs text-fg-muted empty:hidden" role="status" aria-live="polite" data-console-status></p>
    </form>
    <x-lifna::log-viewer id="console-result" class="mt-3" :log="null" source="Output" filename="command-output.txt" maxHeight="max-h-[50vh]"
        emptyMessage="No command run yet." highlight="none" :wrap="false" />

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
            const status = form.querySelector('[data-console-status]');
            const dialog = document.getElementById('console-confirm');
            const show = (text, state) => window.lifnaLog.set('console-result', text, state);
            const headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            };
            const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

            async function run() {
                const command = input.value.trim();
                if (!command || runButton.disabled) return;
                runButton.disabled = true;
                status.textContent = 'Starting…';
                show('Waiting for the server…', 'streaming');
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
                    const started = await response.json();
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
                            status.textContent = result.status === 'pending' ? (result.waiting_for || 'Waiting for the server…') : 'Running…';
                        } else {
                            const time = result.duration_seconds === null ? '' : ' after ' + result.duration_seconds + ' s';
                            status.textContent = (result.success ? 'Finished' : 'Failed' + (result.exit_code === null ? '' : ' with exit code ' + result
                                    .exit_code)) +
                                time + (result.truncated ? '. The output was cut short.' : '');
                            show(result.output || '(no output)', 'ready');
                            break;
                        }
                        await wait(2000);
                    }
                } catch (error) {
                    status.textContent = 'Failed';
                    show(error.message, 'ready');
                } finally {
                    runButton.disabled = false;
                }
            }

            form.addEventListener('submit', event => {
                event.preventDefault();
                if (!input.value.trim() || runButton.disabled) return;
                if (!dialog) {
                    run();
                    return;
                }
                dialog.querySelector('[data-console-confirm-command]').textContent = input.value.trim();
                window.lifnaOpenDialog('console-confirm', runButton);
            });
            input.addEventListener('keydown', event => {
                if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
                    event.preventDefault();
                    form.requestSubmit();
                }
            });
            form.addEventListener('click', event => {
                const fill = event.target.closest('[data-console-fill]');
                if (!fill) return;
                input.value = fill.dataset.consoleFill;
                input.focus();
            });
            dialog?.querySelector('[data-console-cancel]').addEventListener('click', () => dialog.close());
            dialog?.querySelector('[data-console-confirm]').addEventListener('click', () => {
                dialog.close();
                run();
            });
        })();
    </script>
@endif
