<x-app-layout title="Connect an AI assistant">
    <x-page-header title="Connect an AI assistant" subtitle="Let an AI tool work with your Lifna sites on your behalf." />

    <div class="max-w-xl">
        @if ($error)
            <x-card>
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:circle-x" class="text-2xl text-danger-fg"></iconify-icon>
                    <div>
                        <p class="text-sm font-semibold text-fg">This connection request can't be used.</p>
                        <p class="text-sm text-fg-muted mt-1">{{ $error }}</p>
                    </div>
                </div>
            </x-card>
        @else
            <form method="POST" action="{{ route('mcp.oauth.authorize.decide') }}">
                @csrf
                @foreach ($params as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach

                <x-card title="Allow {{ $client->name }} to access Lifna?" subtitle="Only continue if you just added Lifna to this AI app yourself.">
                    <dl class="space-y-2 text-sm mb-5">
                        <div class="flex justify-between gap-4">
                            <dt class="text-fg-muted">App</dt>
                            <dd class="font-medium text-fg text-right">{{ $client->name }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-fg-muted">Sends you back to</dt>
                            <dd class="font-mono text-fg text-right break-all">{{ $redirectHost }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-fg-muted">Signed in as</dt>
                            <dd class="font-medium text-fg text-right">{{ auth()->user()->email }}</dd>
                        </div>
                    </dl>

                    <fieldset class="mb-5">
                        <legend class="text-sm font-semibold text-fg mb-2">What it can do</legend>
                        <div class="space-y-2 text-sm">
                            <label class="flex items-start gap-2 text-fg-muted">
                                <input type="checkbox" checked disabled class="mt-0.5 rounded border-line-control text-fg-subtle">
                                <input type="hidden" name="scopes[]" value="mcp:read">
                                <span><span class="font-medium text-fg">Read</span> sites, environments, deployments, backups, logs and activity.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" name="scopes[]" value="mcp:write" @checked(in_array('mcp:write', $requestedScopes))
                                    class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                <span><span class="font-medium text-fg">Deploy and maintain:</span> deploy, take backups, clear caches, purge the
                                    CDN.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" name="scopes[]" value="mcp:exec" @checked(in_array('mcp:exec', $requestedScopes))
                                    class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                                <span><span class="font-medium text-fg">Run Drush</span> from a fixed list of safe commands.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" name="scopes[]" value="mcp:previews" @checked(in_array('mcp:previews', $requestedScopes))
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="font-medium text-slate-900">Preview its pull requests</span>: build a preview when it opens a pull request,
                                    and start that preview again. Never deploys or touches production.</span>
                            </label>
                        </div>
                    </fieldset>

                    <fieldset class="mb-5">
                        <legend class="text-sm font-semibold text-fg mb-2">Which sites</legend>
                        <div class="space-y-2 text-sm">
                            <label class="flex items-center gap-2">
                                <input type="radio" name="site_mode" value="all" @checked(old('site_mode', 'all') === 'all')
                                    class="border-line-control text-accent-fg focus:ring-accent">
                                <span>All my sites, including ones I add later</span>
                            </label>
                            <label class="flex items-center gap-2">
                                <input type="radio" name="site_mode" value="selected" @checked(old('site_mode') === 'selected')
                                    class="border-line-control text-accent-fg focus:ring-accent">
                                <span>Only the sites ticked below</span>
                            </label>
                        </div>
                        <div class="mt-3 ml-6 space-y-1 max-h-48 overflow-y-auto">
                            @forelse ($sites as $site)
                                <label class="flex items-center gap-2 text-sm">
                                    <input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked(in_array($site->id, old('site_ids', [])))
                                        class="rounded border-line-control text-accent-fg focus:ring-accent">
                                    <span>{{ $site->name }} <span class="text-fg-subtle font-mono">{{ $site->slug }}</span></span>
                                </label>
                            @empty
                                <p class="text-sm text-fg-muted">You don't have any sites yet.</p>
                            @endforelse
                        </div>
                        <div class="mt-3 text-sm">
                            @if ($teams->isNotEmpty())
                                <label class="flex items-center gap-2">
                                    <input type="radio" name="site_mode" value="team" @checked(old('site_mode') === 'team')
                                        class="border-line-control text-accent-fg focus:ring-accent">
                                    <span>Every site in a team:</span>
                                    <x-lifna::select name="team_id" aria-label="Team" data-consent-team>
                                        @foreach ($teams as $team)
                                            <option value="{{ $team->id }}" @selected((int) old('team_id') === $team->id)>{{ $team->name }}</option>
                                        @endforeach
                                    </x-lifna::select>
                                </label>
                            @endif
                        </div>
                        @error('team_id')
                            <p class="text-sm text-danger-fg mt-2">{{ $message }}</p>
                        @enderror
                        @error('site_ids')
                            <p class="text-sm text-danger-fg mt-2">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset class="mb-5">
                        <legend class="text-sm font-semibold text-fg mb-2">Production</legend>
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="allow_production" value="1"
                                class="mt-0.5 rounded border-line-control text-accent-fg focus:ring-accent">
                            <span>Allow changes on production environments. Each one still needs your confirmation in the AI app before it runs. Without this,
                                production is read-only.</span>
                        </label>
                    </fieldset>

                    <p class="text-sm text-fg-muted mb-5">
                        It never sees passwords, environment variable values, database credentials or Git tokens, and every action is shown in the site's
                        activity.
                        You can disconnect it at any time from your account settings.
                    </p>

                    <div class="flex gap-3">
                        <x-button name="decision" value="approve" icon="lucide:check">Allow</x-button>
                        <x-button name="decision" value="deny" variant="secondary" icon="lucide:x">Deny</x-button>
                    </div>
                </x-card>
            </form>
        @endif
    </div>
</x-app-layout>
