@props(['title' => 'Docs', 'description' => null])
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} — Lifna Docs</title>
    @if ($description)
        <meta name="description" content="{{ $description }}">
    @endif
    @php $pages = app(\App\Services\MarketingPages::class); @endphp
    @unless ($pages->isCanonicalHost(request()->getHost()))
        <meta name="robots" content="noindex, nofollow">
    @endunless
    <link rel="canonical" href="{{ $pages->canonical(request()->getPathInfo()) }}">
    <x-lifna::theme-script />
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    @vite('resources/css/app.css')
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <style>
        .docs-prose pre {
            background: #0f172a;
            border: 1px solid #1e293b;
            border-radius: 0.75rem;
            color: #e2e8f0;
        }

        .docs-prose pre code {
            background: transparent;
            border-radius: 0;
            color: inherit;
            padding: 0;
        }

        .docs-prose pre code::before,
        .docs-prose pre code::after {
            content: none;
        }
    </style>
</head>

<body class="text-fg antialiased bg-canvas">
    <header class="sticky top-0 z-40 border-b border-line bg-surface/90 backdrop-blur-xl">
        <div class="mx-auto flex h-16 max-w-7xl items-center gap-4 px-5 sm:px-6 lg:px-8">
            <a href="{{ route('docs.index') }}" class="flex items-center gap-2">
                <x-application-logo markClass="w-8 h-8 rounded-lg" textClass="text-xl font-semibold text-fg" />
                <span class="hidden rounded-full border border-line px-2 py-0.5 text-xs font-semibold text-fg-muted sm:inline-flex">Docs</span>
            </a>
            <nav class="hidden items-center gap-5 text-sm font-medium text-fg-muted md:flex">
                <a href="{{ route('docs.index') }}" class="hover:text-fg">Home</a>
                <a href="{{ route('docs.guides.index') }}" class="hover:text-fg">Guides</a>
                <a href="{{ route('docs.setting-up-a-site') }}" class="hover:text-fg">Setup</a>
                <a href="{{ route('docs.php') }}" class="hover:text-fg">PHP</a>
                <a href="{{ route('pricing') }}" class="hover:text-fg">Pricing</a>
            </nav>
            <div class="ml-auto hidden min-w-0 max-w-sm flex-1 lg:block">
                @unless (request()->routeIs('docs.guides.*'))
                    @include('support.help._search', [
                        'query' => '',
                        'placeholder' => 'Search the guides',
                        'searchId' => 'docs-search',
                        'compact' => true,
                    ])
                @endunless
            </div>
            <div class="ml-auto flex items-center gap-2 lg:ml-0">
                @auth
                    <a href="{{ route('sites.index') }}" class="whitespace-nowrap px-2 py-2 text-sm font-semibold text-fg-muted hover:text-fg">Your sites</a>
                @else
                    <a href="{{ route('login') }}" class="whitespace-nowrap px-2 py-2 text-sm font-semibold text-fg-muted hover:text-fg">Sign in</a>
                    <a href="{{ route('register') }}"
                        class="whitespace-nowrap rounded-lg bg-accent-solid px-3 py-2 text-sm font-semibold text-accent-on shadow-sm hover:bg-accent-solid-hover"><span
                            class="sm:hidden">Sign up</span><span class="max-sm:hidden">Create an account</span></a>
                @endauth
            </div>
        </div>
    </header>

    <main>
        {{ $slot }}
    </main>

    <footer class="border-t border-line bg-surface px-5 py-10 sm:px-6 lg:px-8">
        <div class="mx-auto flex max-w-7xl flex-col gap-6 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <div class="flex items-center gap-2">
                    <x-application-logo markClass="w-7 h-7 rounded-lg" textClass="text-lg font-semibold text-fg" />
                </div>
                <p class="mt-2 text-sm text-fg-muted">Drupal hosting docs for teams that want calmer deploys.</p>
            </div>
            <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-fg-muted">
                <a href="{{ route('privacy') }}" class="hover:text-fg">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-fg">Terms</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-fg">Subprocessors</a>
                <a href="{{ route('support.create') }}" class="hover:text-fg">Support</a>
            </div>
        </div>
    </footer>
    <x-lifna::behaviours />
</body>

</html>
