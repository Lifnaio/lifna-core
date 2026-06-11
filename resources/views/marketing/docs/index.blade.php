<x-docs-shell title="Lifna Developer Center" description="Docs, guides, and references for creating and managing Drupal sites on Lifna.">
    <section class="border-b border-slate-200 bg-white px-5 py-16 sm:px-6 lg:px-8">
        <div class="mx-auto grid max-w-7xl gap-10 lg:grid-cols-[1fr_420px] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Lifna Developer Center</p>
                <h1 class="mt-4 max-w-4xl text-5xl font-black tracking-tight text-slate-950 sm:text-6xl">Build and run Drupal sites on Lifna.</h1>
                <p class="mt-5 max-w-2xl text-lg leading-8 text-slate-600">
                    Guides for creating Drupal projects, importing Git repositories, managing environments, deploying branches, and preparing sites for
                    launch.
                </p>
                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ route('docs.setting-up-a-site') }}"
                        class="inline-flex items-center gap-2 rounded-lg bg-purple-700 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-purple-800">
                        Get started
                        <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                    </a>
                    <a href="{{ route('login') }}"
                        class="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
                        Open console
                    </a>
                </div>
            </div>
            <div class="rounded-xl border border-slate-200 bg-slate-950 p-5 font-mono text-sm text-slate-200 shadow-2xl shadow-slate-300/40">
                <div class="mb-4 flex items-center gap-2 text-xs text-slate-400">
                    <span class="h-2.5 w-2.5 rounded-full bg-red-400"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-amber-400"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-emerald-400"></span>
                    <span class="ml-2">lifna deploy</span>
                </div>
                <pre class="whitespace-pre-wrap leading-7"><code>$ lifna create site drupal-cms
✓ Production environment created
✓ Git repository connected
✓ Preview routes enabled
✓ Backups scheduled

https://project.lifna.io</code></pre>
            </div>
        </div>
    </section>

    <section class="px-5 py-12 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <div class="mb-6">
                <h2 class="text-2xl font-extrabold tracking-tight text-slate-950">Explore</h2>
                <p class="mt-1 text-sm text-slate-500">Jump into the topics that matter to you.</p>
            </div>
            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['lucide:rocket', 'Quick start', 'Create your first Drupal site and complete the initial setup.', route('docs.setting-up-a-site')],
                    ['lucide:server-cog', 'Supported runtimes', 'PHP, database, and Drupal project requirements.', route('docs.php')],
                    ['lucide:laptop', 'Run locally first', 'Prepare and test a Drupal repository before importing it.', route('docs.setting-up-a-site') . '#get-a-site-ready-locally'],
                    ['lucide:github', 'Git imports', 'Connect GitHub, import a repository, and deploy branches.', route('docs.setting-up-a-site') . '#connect-github-for-existing-projects'],
                    ['lucide:git-branch', 'Environments', 'Work with production, development, and preview environments.', route('docs.setting-up-a-site') . '#use-preview-environments'],
                    ['lucide:key-round', 'Environment variables', 'Add shared and environment-specific secrets safely.', route('docs.setting-up-a-site') . '#add-environment-variables'],
                    ['lucide:mail', 'Email delivery', 'Choose the platform relay or bring your own SMTP provider.', route('docs.setting-up-a-site') . '#set-up-email-delivery'],
                    ['lucide:shield-check', 'Access controls', 'Configure Redis, search visibility, and IP restrictions.', route('docs.setting-up-a-site') . '#configure-site-services'],
                    ['lucide:globe', 'Go live', 'Add DNS, warm certificates, and check launch readiness.', route('docs.setting-up-a-site') . '#go-live'],
                ] as [$icon, $title, $copy, $href])
                    <a href="{{ $href }}" class="group rounded-xl border border-slate-200 bg-white p-5 shadow-sm hover:border-purple-200 hover:shadow-md">
                        <div class="mb-4 flex h-10 w-10 items-center justify-center rounded-lg bg-purple-50 text-purple-700">
                            <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                        </div>
                        <h3 class="font-bold text-slate-950 group-hover:text-purple-700">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <section class="border-y border-slate-200 bg-white px-5 py-12 sm:px-6 lg:px-8">
        <div class="mx-auto grid max-w-7xl gap-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Deploy with Git</p>
                <h2 class="mt-3 text-3xl font-black tracking-tight text-slate-950">Connect a repository, push a branch, test safely.</h2>
                <p class="mt-4 text-base leading-7 text-slate-600">
                    Lifna maps Git branches to isolated Drupal environments so teams can review changes before production.
                </p>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach ([['1', 'Connect', 'Authorise GitHub and choose a repository.'], ['2', 'Deploy', 'Run Composer, Drupal updates, config import, and cache rebuild.'], ['3', 'Promote', 'Review in a preview or develop environment before production.']] as [$num, $title, $copy])
                    <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <div class="mb-4 flex h-8 w-8 items-center justify-center rounded-lg bg-purple-700 text-sm font-bold text-white">{{ $num }}</div>
                        <h3 class="font-bold text-slate-950">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>
</x-docs-shell>
