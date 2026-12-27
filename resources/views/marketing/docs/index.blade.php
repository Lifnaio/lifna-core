<x-docs-shell title="Lifna Developer Center" description="Docs, guides, and references for creating and managing Drupal sites on Lifna.">
    <section class="border-b border-line bg-surface px-5 py-16 sm:px-6 lg:px-8">
        <div class="mx-auto grid max-w-7xl gap-10 lg:grid-cols-[1fr_420px] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase tracking-wider text-accent-fg">Lifna Developer Center</p>
                <h1 class="mt-4 max-w-4xl text-5xl font-black tracking-tight text-fg sm:text-6xl">Build and run Drupal sites on Lifna.</h1>
                <p class="mt-5 max-w-2xl text-lg leading-8 text-fg-muted">
                    Guides for creating Drupal projects, importing Git repositories, managing environments, deploying branches, and preparing sites for
                    launch.
                </p>
                <div class="mt-8 flex flex-wrap gap-3">
                    <a href="{{ route('docs.setting-up-a-site') }}"
                        class="inline-flex items-center gap-2 rounded-lg bg-accent-solid px-4 py-2.5 text-sm font-semibold text-accent-on shadow-sm hover:bg-accent-solid-hover">
                        Get started
                        <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                    </a>
                    <a href="{{ route('login') }}"
                        class="inline-flex items-center gap-2 rounded-lg border border-line bg-surface px-4 py-2.5 text-sm font-semibold text-fg-muted hover:bg-subtle">
                        Open console
                    </a>
                </div>
            </div>
            <div class="rounded-xl border border-line bg-slate-950 p-5 font-mono text-sm text-slate-200 shadow-2xl shadow-slate-300/40">
                <div class="mb-4 flex items-center gap-2 text-xs text-fg-subtle">
                    <span class="h-2.5 w-2.5 rounded-full bg-danger"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-warning"></span>
                    <span class="h-2.5 w-2.5 rounded-full bg-success"></span>
                    <span class="ml-2 text-slate-300">lifna</span>
                </div>
                <pre class="whitespace-pre-wrap leading-7"><code>$ lifna login
$ lifna sites
$ lifna drush acme.main status
$ lifna db pull acme.main</code></pre>
            </div>
        </div>
    </section>

    <section class="px-5 py-12 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <div class="mb-6">
                <h2 class="text-2xl font-extrabold tracking-tight text-fg">Explore</h2>
                <p class="mt-1 text-sm text-fg-muted">Jump into the topics that matter to you.</p>
            </div>
            <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                @foreach ([
        ['lucide:rocket', 'Quick start', 'Create your first Drupal site and complete the initial setup.', route('docs.guides.show', 'create-a-site')],
        ['lucide:server-cog', 'Supported runtimes', 'PHP, database, and Drupal project requirements.', route('docs.php')],
        ['lucide:laptop', 'Run locally first', 'Prepare and test a Drupal repository before importing it.', route('docs.setting-up-a-site') . '#get-a-site-ready-locally'],
        ['lucide:github', 'Git imports', 'Connect GitHub, import a repository, and deploy branches.', route('docs.setting-up-a-site') . '#connect-github-for-existing-projects'],
        ['lucide:git-branch', 'Environments', 'Work with production, development, and preview environments.', route('docs.setting-up-a-site') . '#use-preview-environments'],
        ['lucide:key-round', 'Environment variables', 'Add shared and environment-specific secrets safely.', route('docs.setting-up-a-site') . '#add-environment-variables'],
        ['lucide:mail', 'Email delivery', 'Use the Lifna relay with Drupal, or bring your own SMTP provider when needed.', route('docs.setting-up-a-site') . '#set-up-email-delivery'],
        ['lucide:shield-check', 'Access controls', 'Configure Valkey, Meilisearch, RabbitMQ, search visibility, and IP restrictions.', route('docs.setting-up-a-site') . '#configure-site-services'],
        ['lucide:globe', 'Go live', 'Add DNS, warm certificates, and check launch readiness.', route('docs.setting-up-a-site') . '#go-live'],
    ] as [$icon, $title, $copy, $href])
                    <a href="{{ $href }}" class="group rounded-xl border border-line bg-surface p-5 shadow-sm hover:border-accent-line hover:shadow-md">
                        <div class="mb-4 flex h-10 w-10 items-center justify-center rounded-lg bg-accent-soft text-accent-fg">
                            <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                        </div>
                        <h3 class="font-bold text-fg group-hover:text-accent-fg">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-fg-muted">{{ $copy }}</p>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <section class="px-5 pb-12 sm:px-6 lg:px-8">
        <div class="mx-auto max-w-7xl">
            <div class="mb-6">
                <h2 class="text-2xl font-extrabold tracking-tight text-fg">Guides</h2>
                <p class="mt-1 text-sm text-fg-muted">Step-by-step help with each part of Lifna.</p>
            </div>
            @include('support.help._categories', ['categories' => app(\App\Services\Support\HelpArticles::class)->byCategory()])
        </div>
    </section>

    <section class="border-y border-line bg-surface px-5 py-12 sm:px-6 lg:px-8">
        <div class="mx-auto grid max-w-7xl gap-8 lg:grid-cols-[0.9fr_1.1fr] lg:items-center">
            <div>
                <p class="text-sm font-bold uppercase tracking-wider text-accent-fg">Deploy with Git</p>
                <h2 class="mt-3 text-3xl font-black tracking-tight text-fg">Connect a repository, push a branch, test safely.</h2>
                <p class="mt-4 text-base leading-7 text-fg-muted">
                    Lifna maps Git branches to isolated Drupal environments so teams can review changes before production.
                </p>
            </div>
            <div class="grid gap-3 sm:grid-cols-3">
                @foreach ([['1', 'Connect', 'Authorise GitHub and choose a repository.'], ['2', 'Deploy', 'Run Composer, Drupal updates, config import, and cache rebuild.'], ['3', 'Promote', 'Review in a preview or develop environment before production.']] as [$num, $title, $copy])
                    <div class="rounded-xl border border-line bg-subtle p-4">
                        <div class="mb-4 flex h-8 w-8 items-center justify-center rounded-lg bg-accent-solid text-sm font-bold text-accent-on">
                            {{ $num }}
                        </div>
                        <h3 class="font-bold text-fg">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-fg-muted">{{ $copy }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>
</x-docs-shell>
