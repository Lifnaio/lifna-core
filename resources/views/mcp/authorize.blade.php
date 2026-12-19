<x-app-layout title="Connect an AI assistant">
    <x-page-header title="Connect an AI assistant" subtitle="Let an AI tool work with your Lifna sites on your behalf." icon="lucide:bot" />

    <div class="max-w-xl">
        @if ($error)
            <x-card>
                <div class="flex items-start gap-3">
                    <iconify-icon icon="lucide:circle-x" class="text-2xl text-red-600"></iconify-icon>
                    <div>
                        <p class="text-sm font-semibold text-slate-900">This connection request can't be used.</p>
                        <p class="text-sm text-slate-600 mt-1">{{ $error }}</p>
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
                            <dt class="text-slate-500">App</dt>
                            <dd class="font-medium text-slate-900 text-right">{{ $client->name }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Sends you back to</dt>
                            <dd class="font-mono text-slate-900 text-right break-all">{{ $redirectHost }}</dd>
                        </div>
                        <div class="flex justify-between gap-4">
                            <dt class="text-slate-500">Signed in as</dt>
                            <dd class="font-medium text-slate-900 text-right">{{ auth()->user()->email }}</dd>
                        </div>
                    </dl>

                    <fieldset class="mb-5">
                        <legend class="text-sm font-semibold text-slate-900 mb-2">What it can do</legend>
                        <div class="space-y-2 text-sm">
                            <label class="flex items-start gap-2 text-slate-500">
                                <input type="checkbox" checked disabled class="mt-0.5 rounded border-slate-300 text-slate-400">
                                <input type="hidden" name="scopes[]" value="mcp:read">
                                <span><span class="font-medium text-slate-900">Read</span> sites, environments, deployments, backups, logs and activity.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" name="scopes[]" value="mcp:write" @checked(in_array('mcp:write', $requestedScopes))
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="font-medium text-slate-900">Deploy and maintain:</span> deploy, take backups, clear caches, purge the
                                    CDN.</span>
                            </label>
                            <label class="flex items-start gap-2">
                                <input type="checkbox" name="scopes[]" value="mcp:exec" @checked(in_array('mcp:exec', $requestedScopes))
                                    class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span><span class="font-medium text-slate-900">Run Drush</span> from a fixed list of safe commands.</span>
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
                        <legend class="text-sm font-semibold text-slate-900 mb-2">Which sites</legend>
                        <div class="space-y-2 text-sm">
                            <label class="flex items-center gap-2">
                                <input type="radio" name="site_mode" value="all" @checked(old('site_mode', 'all') === 'all')
                                    class="border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span>All my sites, including ones I add later</span>
                            </label>
                            <label class="flex items-center gap-2">
                                <input type="radio" name="site_mode" value="selected" @checked(old('site_mode') === 'selected')
                                    class="border-slate-300 text-purple-700 focus:ring-purple-700">
                                <span>Only the sites ticked below</span>
                            </label>
                        </div>
                        <div class="mt-3 ml-6 space-y-1 max-h-48 overflow-y-auto">
                            @forelse ($sites as $site)
                                <label class="flex items-center gap-2 text-sm">
                                    <input type="checkbox" name="site_ids[]" value="{{ $site->id }}" @checked(in_array($site->id, old('site_ids', [])))
                                        class="rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                                    <span>{{ $site->name }} <span class="text-slate-400 font-mono">{{ $site->slug }}</span></span>
                                </label>
                            @empty
                                <p class="text-sm text-slate-500">You don't have any sites yet.</p>
                            @endforelse
                        </div>
                        <div class="mt-3 text-sm">
                            @if ($teams->isNotEmpty())
                                <label class="flex items-center gap-2">
                                    <input type="radio" name="site_mode" value="team" @checked(old('site_mode') === 'team')
                                        class="border-slate-300 text-purple-700 focus:ring-purple-700">
                                    <span>Every site in a team:</span>
                                    <select name="team_id" aria-label="Team" data-consent-team
                                        class="rounded-lg border-slate-300 py-1 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                                        @foreach ($teams as $team)
                                            <option value="{{ $team->id }}" @selected((int) old('team_id') === $team->id)>{{ $team->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                        </div>
                        @error('team_id')
                            <p class="text-sm text-red-600 mt-2">{{ $message }}</p>
                        @enderror
                        @error('site_ids')
                            <p class="text-sm text-red-600 mt-2">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset class="mb-5">
                        <legend class="text-sm font-semibold text-slate-900 mb-2">Production</legend>
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="allow_production" value="1"
                                class="mt-0.5 rounded border-slate-300 text-purple-700 focus:ring-purple-700">
                            <span>Allow changes on production environments. Each one still needs your confirmation in the AI app before it runs. Without this,
                                production is read-only.</span>
                        </label>
                    </fieldset>

                    <p class="text-sm text-slate-600 mb-5">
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
