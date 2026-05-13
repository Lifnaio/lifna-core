<!DOCTYPE html>
<html lang="en" class="scroll-smooth">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lifna — Simple Drupal hosting that keeps itself up to date</title>
    <meta name="description" content="Lifna is simple Drupal hosting with safe test environments, security updates, backups, and agency-friendly workflows.">
    <x-favicon />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=forms,typography"></script>
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'sans-serif']
                    },
                    colors: {
                        purple: {
                            50: '#faf5ff',
                            100: '#f3e8ff',
                            200: '#e9d5ff',
                            300: '#d8b4fe',
                            400: '#c084fc',
                            500: '#a855f7',
                            600: '#9333ea',
                            700: '#6D28D9',
                            800: '#5b21b6',
                            900: '#4c1d95',
                            950: '#2e1065'
                        }
                    }
                }
            }
        }
    </script>
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F8FAFC;
        }
    </style>
</head>

<body class="text-slate-900 antialiased">

    <nav class="fixed inset-x-0 top-0 z-50 border-b border-white/10 bg-[#080F24]/80 backdrop-blur-xl">
        <div class="mx-auto flex h-16 max-w-7xl items-center justify-between px-5 sm:px-6 lg:px-8">
            <a href="{{ route('welcome') }}" class="flex items-center gap-2">
                <x-application-logo markClass="w-9 h-9 rounded-lg" textClass="text-xl font-extrabold text-white" />
            </a>
            <div class="hidden items-center gap-7 text-sm font-medium text-slate-300 md:flex">
                <a href="#features" class="hover:text-white">Features</a>
                <a href="#how" class="hover:text-white">How it works</a>
                <a href="#pricing" class="hover:text-white">Pricing</a>
                <a href="#agency" class="hover:text-white">Agencies</a>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ route('login') }}" class="px-3 py-2 text-sm font-semibold text-slate-300 hover:text-white">Sign in</a>
                <a href="{{ route('interest.create') }}"
                    class="rounded-2xl bg-white px-4 py-2 text-sm font-semibold text-purple-900 shadow-sm hover:bg-purple-50">Register interest</a>
            </div>
        </div>
    </nav>

    <main>
        <section class="relative overflow-hidden bg-[#080F24] px-5 pb-20 pt-32 text-white sm:px-6 lg:px-8">
            <div class="absolute inset-x-0 top-0 h-80 bg-[radial-gradient(circle_at_50%_0%,rgba(109,40,217,0.45),transparent_55%)]"></div>
            <div class="relative mx-auto grid max-w-7xl items-center gap-12 lg:grid-cols-[1.02fr_0.98fr]">
                <div>
                    <div
                        class="mb-6 inline-flex items-center gap-2 rounded-full border border-white/10 bg-white/5 px-3 py-1 text-xs font-medium text-purple-100">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-400"></span>
                        Early access for Drupal teams and agencies
                    </div>
                    <h1 class="max-w-4xl text-5xl font-black leading-[1.02] tracking-tight sm:text-6xl lg:text-7xl">
                        Simple Drupal hosting that keeps itself up to date.
                    </h1>
                    <p class="mt-6 max-w-2xl text-lg leading-8 text-slate-300">
                        Launch Drupal CMS sites, test changes safely, and keep security updates moving without wrestling with servers.
                    </p>
                    <div class="mt-9 flex flex-col gap-3 sm:flex-row">
                        <a href="{{ route('interest.create') }}"
                            class="inline-flex items-center justify-center gap-2 rounded-2xl bg-purple-700 px-6 py-3.5 text-base font-semibold text-white shadow-lg shadow-purple-950/40 hover:bg-purple-600">
                            Register interest
                            <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                        </a>
                        <a href="#features"
                            class="inline-flex items-center justify-center rounded-2xl border border-white/15 px-6 py-3.5 text-base font-semibold text-white hover:bg-white/10">
                            View features
                        </a>
                    </div>
                </div>

                <div class="rounded-[2rem] border border-white/10 bg-white/[0.04] p-3 shadow-2xl shadow-purple-950/40">
                    <div class="rounded-[1.5rem] bg-slate-50 p-4 text-slate-900">
                        <div class="mb-4 flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <x-logo markClass="w-10 h-10 rounded-lg" textClass="text-lg font-extrabold text-slate-950" />
                            </div>
                            <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-700">Healthy</span>
                        </div>
                        <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                            <div class="mb-4 flex items-start justify-between gap-4">
                                <div>
                                    <p class="text-xs font-semibold uppercase tracking-wider text-slate-400">Environment</p>
                                    <h2 class="mt-1 text-2xl font-bold">main</h2>
                                    <p class="mt-1 text-sm text-purple-700">project.lifna.io</p>
                                </div>
                                <span class="rounded-full bg-purple-100 px-3 py-1 text-xs font-semibold text-purple-700">Production</span>
                            </div>
                            <div class="h-2 overflow-hidden rounded-full bg-slate-100">
                                <div class="h-full w-4/5 rounded-full bg-purple-700"></div>
                            </div>
                            <div class="mt-4 grid grid-cols-4 gap-2 text-center text-xs text-slate-500">
                                <span class="font-semibold text-purple-700">composer</span>
                                <span class="font-semibold text-purple-700">updb</span>
                                <span>cim</span>
                                <span>cr</span>
                            </div>
                        </div>
                        <div class="mt-4 grid gap-3 sm:grid-cols-2">
                            @foreach ([['lucide:shield-check', 'Security update ready'], ['lucide:archive', 'Daily backup complete'], ['lucide:git-branch', 'Develop env active'], ['lucide:activity', 'Monitoring calm']] as [$icon, $label])
                                <div class="rounded-2xl border border-slate-200 bg-white p-3 text-sm font-medium shadow-sm">
                                    <iconify-icon icon="{{ $icon }}" class="mr-1 text-purple-700"></iconify-icon>
                                    {{ $label }}
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section id="features" class="bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-7xl">
                <div class="mb-12 max-w-2xl">
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Features</p>
                    <h2 class="mt-3 text-4xl font-black tracking-tight text-slate-950">Built for Drupal sites that need to stay alive.</h2>
                </div>
                <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                    @foreach ([['lucide:rocket', 'Drupal CMS in minutes', 'Spin up a Drupal CMS project with sensible defaults and a clean live URL.'], ['lucide:git-branch', 'Live and test environments', 'Use production, develop, and preview environments to test changes safely.'], ['lucide:shield-check', 'Safe security updates', 'Lifna checks Drupal updates, prepares them, and lets you approve before deploy.'], ['lucide:archive', 'Daily backups', 'Automated daily backups and pre-deploy backups give every change a recovery path.'], ['lucide:activity', 'Basic monitoring', 'Track health, usage, deploys, and storage without opening a server console.'], ['lucide:building-2', 'Agency billing support', 'Host client sites, add markup, and let clients pay directly.']] as [$icon, $title, $copy])
                        <div class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm shadow-slate-200/70">
                            <div class="mb-4 flex h-11 w-11 items-center justify-center rounded-2xl bg-purple-100 text-purple-700">
                                <iconify-icon icon="{{ $icon }}" class="text-xl"></iconify-icon>
                            </div>
                            <h3 class="text-lg font-bold text-slate-950">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="how" class="bg-white px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-6xl">
                <div class="mb-12 text-center">
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">How it works</p>
                    <h2 class="mt-3 text-4xl font-black tracking-tight text-slate-950">From project to production, without drama.</h2>
                </div>
                <div class="grid gap-4 md:grid-cols-4">
                    @foreach ([['Create a project', 'Start from Drupal CMS or connect an existing repository.'], ['Test safely', 'Use develop and preview environments before touching production.'], ['Add your domain', 'Point DNS at Lifna and move the site onto its real address.'], ['Stay updated', 'Security updates, backups, and deploy logs keep the site moving.']] as $index => [$title, $copy])
                        <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5">
                            <div class="mb-5 flex h-10 w-10 items-center justify-center rounded-2xl bg-purple-700 text-sm font-bold text-white">
                                {{ $index + 1 }}</div>
                            <h3 class="font-bold text-slate-950">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-600">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="pricing" class="bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto grid max-w-6xl items-center gap-8 lg:grid-cols-[0.85fr_1.15fr]">
                <div>
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-700">Pricing</p>
                    <h2 class="mt-3 text-4xl font-black tracking-tight text-slate-950">Simple pricing for the MVP.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-600">Start in development, go live when ready, and keep the price predictable.</p>
                </div>
                <div class="grid gap-4 md:grid-cols-2">
                    <div class="rounded-2xl border border-slate-200 bg-white p-7 shadow-sm">
                        <p class="text-sm font-bold text-slate-500">Free dev period</p>
                        <p class="mt-3 text-4xl font-black text-slate-950">Free</p>
                        <p class="mt-2 text-sm text-slate-600">Build and test before going live.</p>
                        <ul class="mt-6 space-y-3 text-sm text-slate-700">
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Drupal CMS project</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Lifna preview URL</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Deploy logs and backups</li>
                        </ul>
                    </div>
                    <div class="rounded-2xl border-2 border-purple-700 bg-white p-7 shadow-xl shadow-purple-900/10">
                        <p class="text-sm font-bold text-purple-700">Live site</p>
                        <p class="mt-3 text-4xl font-black text-slate-950">£25<span class="text-lg font-semibold text-slate-500">/month</span></p>
                        <p class="mt-2 text-sm text-slate-600">Per live site, with 20k visits/month included.</p>
                        <ul class="mt-6 space-y-3 text-sm text-slate-700">
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Custom domain</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Live and test environments</li>
                            <li><iconify-icon icon="lucide:check" class="text-emerald-600"></iconify-icon> Security updates and daily backups</li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <section id="agency" class="bg-white px-5 py-24 sm:px-6 lg:px-8">
            <div
                class="mx-auto grid max-w-6xl gap-8 rounded-[2rem] border border-slate-200 bg-slate-950 p-8 text-white shadow-2xl shadow-slate-300/30 lg:grid-cols-[0.9fr_1.1fr] lg:p-12">
                <div>
                    <p class="text-sm font-bold uppercase tracking-wider text-purple-300">For agencies</p>
                    <h2 class="mt-3 text-4xl font-black tracking-tight">Host client Drupal sites with less busywork.</h2>
                    <p class="mt-4 text-base leading-7 text-slate-300">Lifna keeps the operational pieces calm: environments, updates, backups, billing, and
                        client-ready hosting.</p>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    @foreach ([['Host multiple client sites', 'One dashboard for the Drupal sites you manage.'], ['Add markup', 'Set client-facing pricing over the base Lifna cost.'], ['Clients can pay directly', 'Billing can flow through Lifna while your markup accrues.']] as [$title, $copy])
                        <div class="rounded-2xl border border-white/10 bg-white/5 p-5">
                            <h3 class="font-bold">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-slate-300">{{ $copy }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        <section id="interest" class="bg-slate-50 px-5 py-24 sm:px-6 lg:px-8">
            <div class="mx-auto max-w-3xl rounded-[2rem] border border-slate-200 bg-white p-8 text-center shadow-sm shadow-slate-200/70">
                <x-logo class="justify-center" markClass="w-12 h-12 rounded-lg" textClass="text-2xl font-black text-slate-950" />
                <h2 class="mt-6 text-4xl font-black tracking-tight text-slate-950">Register interest in Lifna early access.</h2>
                <p class="mx-auto mt-4 max-w-xl text-base leading-7 text-slate-600">We’re opening Lifna carefully for Drupal site owners and agencies who want
                    simple hosting, safe deploys, and calmer updates.</p>
                <a href="{{ route('interest.create') }}"
                    class="mt-8 inline-flex items-center justify-center gap-2 rounded-2xl bg-purple-700 px-6 py-3.5 text-base font-semibold text-white shadow-lg shadow-purple-900/20 hover:bg-purple-800">
                    Register interest
                    <iconify-icon icon="lucide:arrow-right"></iconify-icon>
                </a>
            </div>
        </section>
    </main>

    <footer class="bg-[#080F24] px-5 py-10 text-sm text-slate-400 sm:px-6 lg:px-8">
        <div class="mx-auto flex max-w-7xl flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <x-logo markClass="w-8 h-8 rounded-lg" textClass="font-bold text-white" />
                <span>Simple Drupal hosting.</span>
            </div>
            <div class="flex flex-wrap gap-5">
                <a href="{{ route('privacy') }}" class="hover:text-white">Privacy</a>
                <a href="{{ route('terms') }}" class="hover:text-white">Terms</a>
                <a href="{{ route('dpa') }}" class="hover:text-white">DPA</a>
                <a href="{{ route('cookies') }}" class="hover:text-white">Cookies</a>
                <a href="{{ route('subprocessors') }}" class="hover:text-white">Subprocessors</a>
            </div>
        </div>
    </footer>

</body>

</html>
