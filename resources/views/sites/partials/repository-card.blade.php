@php
    $connectedRepository = filled($site->git_remote_url)
        ? preg_replace(['#^https?://(www\.)?github\.com/#i', '#\.git$#'], '', \App\Services\TenantGitMirror::remoteUrl($site))
        : null;
    $productionBranch = $site->environments->firstWhere('type', 'production')?->branch ?: $site->git_default_branch;
    $connecting = $repository['connecting'];
@endphp
<x-card :level="2" id="repository" class="scroll-mt-6" title="Repository" subtitle="The Git repository this site deploys from.">
    @if ($connectedRepository)
        <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 text-sm">
            <div class="flex items-center justify-between gap-4 px-4 py-3">
                <dt class="text-slate-500">GitHub</dt>
                <dd class="min-w-0 truncate">
                    @if ($site->git_provider === 'github')
                        <a href="https://github.com/{{ $connectedRepository }}" target="_blank" rel="noopener"
                            class="inline-flex items-center gap-1.5 font-medium text-slate-900 hover:text-purple-700">
                            <iconify-icon icon="lucide:github"></iconify-icon>{{ $connectedRepository }}
                        </a>
                    @else
                        <span class="font-medium text-slate-900">{{ $connectedRepository }}</span>
                    @endif
                </dd>
            </div>
            <div class="flex items-center justify-between gap-4 px-4 py-3">
                <dt class="text-slate-500">Production branch</dt>
                <dd><x-badge tone="purple">{{ $productionBranch }}</x-badge></dd>
            </div>
        </dl>
    @elseif ($connecting)
        <div class="flex items-start gap-3 rounded-xl border border-purple-200 bg-purple-50 px-4 py-3 text-sm text-purple-900" data-repository-connecting>
            <iconify-icon icon="lucide:loader-circle" class="mt-0.5 animate-spin"></iconify-icon>
            <div>
                <p class="font-semibold">Connecting {{ $connecting->metadata['repository'] ?? 'the repository' }}</p>
                <p class="mt-0.5 text-xs text-purple-800">{{ $connecting->message }}</p>
            </div>
        </div>
        <script>
            setTimeout(() => window.location.reload(), 5000);
        </script>
    @elseif ($repository['refusal'])
        <p class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">{{ $repository['refusal'] }}</p>
    @else
        <div class="space-y-4">
            <p class="text-sm text-slate-600">
                This site isn't connected to a repository, so its code only lives on Lifna. Connect a GitHub repository to keep the code in Git
                and deploy when you push.
            </p>

            @if ($repository['last_failure'])
                <p class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    The last attempt didn't work, and the site is unchanged: {{ $repository['last_failure'] }}
                </p>
            @endif

            @if (auth()->user()->hasGithubConnection())
                <form method="POST" action="{{ route('sites.repository.connect', $site->slug) }}" class="space-y-4">
                    @csrf
                    <label class="block">
                        <span class="mb-1 block text-xs font-medium text-slate-600">GitHub repository</span>
                        <input type="text" name="github_repository" list="repository-choices" required autocomplete="off"
                            value="{{ old('github_repository') }}" placeholder="owner/repository"
                            class="block w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-purple-700 focus:ring-purple-700">
                        <datalist id="repository-choices">
                            @foreach ($repository['choices'] as $choice)
                                <option value="{{ $choice['full_name'] }}">{{ $choice['private'] ? 'Private' : 'Public' }}</option>
                            @endforeach
                        </datalist>
                        @error('github_repository')
                            <span class="mt-1 block text-xs text-red-600">{{ $message }}</span>
                        @enderror
                        @if ($repository['error'])
                            <span class="mt-1 block text-xs text-amber-700">{{ $repository['error'] }}</span>
                        @endif
                        @if ($repository['install_url'])
                            <span class="mt-1 block text-xs text-slate-500">
                                Lifna can only use repositories its GitHub App is installed on.
                                <a href="{{ $repository['install_url'] }}" class="font-medium text-slate-900 underline">Install it on a repository</a>
                                if yours isn't listed.
                            </span>
                        @endif
                    </label>

                    <ul class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">
                        <li class="flex gap-2">
                            <iconify-icon icon="lucide:archive" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                            <span><strong class="font-semibold text-slate-800">First:</strong> every environment is backed up and the backup verified.
                                If any backup fails, or anything later goes wrong, the site is left exactly as it was. Deploys wait until it is done.</span>
                        </li>
                        <li class="flex gap-2">
                            <iconify-icon icon="lucide:upload" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                            <span><strong class="font-semibold text-slate-800">Empty repository:</strong> Lifna pushes this site's current code to it,
                                so nothing on the site changes. Dependencies, uploaded files, the database and settings files are left out, and nothing is
                                pushed if the code or its history holds anything that looks like a key, token or password.</span>
                        </li>
                        <li class="flex gap-2">
                            <iconify-icon icon="lucide:git-pull-request-arrow" class="mt-0.5 flex-shrink-0 text-slate-400"></iconify-icon>
                            <span><strong class="font-semibold text-slate-800">Repository with code:</strong> the next deploy of each environment
                                replaces the site's code with the repository's. Uploaded files and the database stay as they are.</span>
                        </li>
                    </ul>

                    <x-button variant="primary" size="sm" icon="lucide:git-branch">Connect repository</x-button>
                </form>
            @else
                <div class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm text-slate-600">Connect your GitHub account to choose a repository.</p>
                    @if (config('lifna.github.client_id') && config('lifna.github.client_secret'))
                        <x-button :href="route('github.connect', ['return_to' => 'sites.settings', 'site' => $site->slug])" variant="secondary" icon="lucide:github" class="whitespace-nowrap">
                            Connect GitHub
                        </x-button>
                    @else
                        <span class="text-xs font-medium text-amber-700">GitHub is not configured.</span>
                    @endif
                </div>
            @endif
        </div>
    @endif
</x-card>
