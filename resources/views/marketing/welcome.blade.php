<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lifna — Simple Drupal hosting that keeps itself up to date</title>
    <meta name="description" content="Lifna is a simple Drupal hosting platform for small sites. EU-hosted, automatic security updates, branch previews, and agency reseller billing.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com?plugins=typography"></script>
    <script src="https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js" defer></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'sans-serif'] },
                    colors: {
                        purple: { 50:'#faf5ff',100:'#f3e8ff',200:'#e9d5ff',300:'#d8b4fe',400:'#c084fc',500:'#a855f7',600:'#9333ea',700:'#6D28D9',800:'#5b21b6',900:'#4c1d95',950:'#3b0764' }
                    }
                }
            }
        }
    </script>
    <style>body{font-family:'Inter',sans-serif;background:#F8FAFC;}</style>
</head>
<body>

{{-- Nav --}}
<nav class="fixed top-0 left-0 right-0 z-50 bg-white/85 backdrop-blur-md border-b border-slate-200">
    <div class="max-w-6xl mx-auto px-6 h-16 flex items-center justify-between">
        <a href="{{ route('welcome') }}" class="flex items-center gap-2">
            <div class="w-8 h-8 bg-purple-700 rounded-lg flex items-center justify-center">
                <span class="text-white font-bold text-sm">L</span>
            </div>
            <span class="text-xl font-bold text-slate-900">Lifna</span>
        </a>
        <div class="hidden md:flex items-center gap-6 text-sm font-medium text-slate-600">
            <a href="#features" class="hover:text-slate-900 transition-colors">Features</a>
            <a href="#how-it-works" class="hover:text-slate-900 transition-colors">How it works</a>
            <a href="#pricing" class="hover:text-slate-900 transition-colors">Pricing</a>
            <a href="#comparison" class="hover:text-slate-900 transition-colors">Compare</a>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ route('login') }}" class="text-sm font-medium text-slate-600 hover:text-slate-900 px-2">Sign in</a>
            <a href="{{ route('register') }}" class="px-4 py-2 bg-purple-700 hover:bg-purple-800 text-white text-sm font-semibold rounded-lg shadow-sm transition-colors">Start free</a>
        </div>
    </div>
</nav>

{{-- Hero --}}
<section class="pt-32 pb-24 px-6 bg-gradient-to-br from-purple-950 via-purple-900 to-purple-700 text-white overflow-hidden">
    <div class="max-w-4xl mx-auto text-center relative">
        <div class="inline-flex items-center gap-2 px-3 py-1 bg-white/10 rounded-full text-xs font-medium mb-8 backdrop-blur-sm">
            <span class="w-1.5 h-1.5 bg-emerald-400 rounded-full animate-pulse"></span>
            EU-hosted · GDPR-aware · Drupal-first
        </div>
        <h1 class="text-5xl sm:text-6xl font-extrabold tracking-tight mb-6 leading-[1.05]">
            Simple Drupal hosting<br>
            <span class="text-purple-300">that keeps itself up to date</span>
        </h1>
        <p class="text-lg text-purple-200 max-w-2xl mx-auto mb-10 leading-relaxed">
            Create Drupal CMS sites in minutes. Safe automatic security updates. Branch preview environments. Agency reseller billing. All on EU infrastructure.
        </p>
        <div class="flex flex-col sm:flex-row items-center justify-center gap-3">
            <a href="{{ route('register') }}"
               class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-3.5 bg-white text-purple-900 text-base font-semibold rounded-xl hover:bg-purple-50 transition-colors shadow-xl">
                Start free — no card required
                <iconify-icon icon="lucide:arrow-right"></iconify-icon>
            </a>
            <a href="#pricing" class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-8 py-3.5 border border-white/30 text-white text-base font-semibold rounded-xl hover:bg-white/10 transition-colors">
                View pricing
            </a>
        </div>
        <p class="mt-6 text-sm text-purple-300">Free for 60 days. £25/month when you go live.</p>
    </div>
</section>

{{-- Features --}}
<section id="features" class="py-24 px-6 bg-white">
    <div class="max-w-6xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl sm:text-4xl font-extrabold text-slate-900 mb-3">Everything you need for small Drupal sites</h2>
            <p class="text-lg text-slate-500 max-w-2xl mx-auto">Built specifically for Drupal — no generic hosting, no complicated configuration.</p>
        </div>
        @php $features = [
            ['lucide:rocket',        'Drupal CMS in minutes',         'Create a fully-configured Drupal site with best-practice defaults. No server setup, no infrastructure knowledge.'],
            ['lucide:git-branch',    'Live & test environments',      'Every site gets a main/live environment and a develop/test environment. Deploy safely before going live.'],
            ['lucide:git-fork',      'Branch preview environments',   'Create preview environments from any Git branch. Up to 5 per site. Perfect for feature reviews.'],
            ['lucide:shield-check',  'Automatic security updates',    'Lifna checks for Drupal core and module security updates weekly. Review and approve before deploying.'],
            ['lucide:archive',       'Daily backups',                 'Automated daily backups with 30-day retention. Manual backups before any deploy. Restore with one click.'],
            ['lucide:line-chart',    'Basic monitoring',              'Track visits, storage, bandwidth, and uptime. Warnings at 80% so you never get caught off guard.'],
            ['lucide:building-2',    'Agency reseller billing',       'Set client-facing prices. Lifna collects from clients, keeps £25, accrues your markup as monthly payouts.'],
            ['lucide:earth',         'EU-hosted, GDPR-aware',         'Hosted in the European Union. Account deletion, data export, consent tracking, and retention policies built in.'],
            ['lucide:laptop',        'DDEV-friendly',                 'Download a DB dump and files archive to spin up a local DDEV environment in minutes.'],
        ]; @endphp
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            @foreach($features as [$icon, $title, $desc])
            <div class="bg-slate-50 rounded-2xl p-6 hover:bg-purple-50 hover:shadow-sm transition-all">
                <div class="w-10 h-10 rounded-xl bg-purple-700 flex items-center justify-center mb-3">
                    <iconify-icon icon="{{ $icon }}" class="text-white text-lg"></iconify-icon>
                </div>
                <h3 class="text-base font-semibold text-slate-900 mb-1">{{ $title }}</h3>
                <p class="text-sm text-slate-600 leading-relaxed">{{ $desc }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- How it works --}}
<section id="how-it-works" class="py-24 px-6 bg-slate-50">
    <div class="max-w-5xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl font-extrabold text-slate-900">Get your Drupal site live in 4 steps</h2>
        </div>
        @php $steps = [
            ['Create your site',            'Choose a name, pick a slug. We provision Drupal with a live preview URL in under 2 minutes.'],
            ['Test safely',                 'Push changes to your develop or preview environment. Deploy to test before touching your live site.'],
            ['Go live with your domain',    'Add your custom domain. Follow our DNS instructions. Billing activates at £25/month.'],
            ['We handle security',          'Lifna monitors for Drupal security advisories and raises a review. You approve, we deploy.'],
        ]; @endphp
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
            @foreach($steps as $i => [$title, $desc])
            <div>
                <div class="w-10 h-10 bg-white border-2 border-purple-700 text-purple-700 rounded-xl flex items-center justify-center text-base font-bold mb-3">{{ $i + 1 }}</div>
                <h3 class="text-base font-semibold text-slate-900 mb-1">{{ $title }}</h3>
                <p class="text-sm text-slate-600 leading-relaxed">{{ $desc }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- Pricing --}}
<section id="pricing" class="py-24 px-6 bg-white">
    <div class="max-w-5xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl font-extrabold text-slate-900 mb-3">Simple, transparent pricing</h2>
            <p class="text-slate-500">One plan. One price. No surprises.</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 max-w-2xl mx-auto">
            <div class="bg-white border border-slate-200 rounded-2xl p-8 shadow-sm">
                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider mb-2">Development</p>
                <p class="text-4xl font-extrabold text-slate-900 mb-1">Free</p>
                <p class="text-sm text-slate-500 mb-6">For 60 days · no card needed</p>
                <ul class="space-y-2 text-sm text-slate-700 mb-8">
                    @foreach(['Lifna subdomain URL','Full deploy pipeline','Backups','Security update checks'] as $perk)
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check-circle-2" class="text-emerald-600"></iconify-icon> {{ $perk }}</li>
                    @endforeach
                    <li class="flex items-center gap-2 text-slate-400"><iconify-icon icon="lucide:x"></iconify-icon> Custom domain</li>
                </ul>
                <a href="{{ route('register') }}" class="block text-center py-2.5 border border-purple-700 text-purple-700 hover:bg-purple-50 text-sm font-semibold rounded-lg transition-colors">
                    Start free
                </a>
            </div>

            <div class="bg-purple-50 border-2 border-purple-700 rounded-2xl p-8 relative shadow-md">
                <span class="absolute -top-3 left-1/2 -translate-x-1/2 bg-purple-700 text-white text-xs font-semibold px-3 py-1 rounded-full">Most popular</span>
                <p class="text-xs font-semibold text-purple-700 uppercase tracking-wider mb-2">Live site</p>
                <p class="text-4xl font-extrabold text-slate-900 mb-1">£25 <span class="text-xl font-medium text-slate-500">/mo</span></p>
                <p class="text-sm text-slate-500 mb-6">Per live site · cancel anytime</p>
                <ul class="space-y-2 text-sm text-slate-700 mb-8">
                    @foreach(['Custom domain','20,000 visits/month','1 GB database · 10 GB files','Live + develop + 5 preview envs','Daily backups (30-day retention)','Automatic security updates','Deploy logs & monitoring'] as $perk)
                    <li class="flex items-center gap-2"><iconify-icon icon="lucide:check-circle-2" class="text-emerald-600"></iconify-icon> {{ $perk }}</li>
                    @endforeach
                </ul>
                <a href="{{ route('register') }}" class="block text-center py-2.5 bg-purple-700 hover:bg-purple-800 text-white text-sm font-semibold rounded-lg transition-colors shadow-sm">
                    Get started →
                </a>
            </div>
        </div>

        <div class="mt-10 text-center p-6 bg-slate-50 rounded-2xl max-w-2xl mx-auto">
            <h3 class="text-base font-semibold text-slate-900 mb-2">Agency? Set your own client prices</h3>
            <p class="text-sm text-slate-600 mb-4">
                Base cost is always £25/month per live site. You set the client-facing price. Lifna collects from the client, keeps £25, and accrues your markup as a monthly payout.
                Agencies with 10+ active paying sites can apply for a 10% volume discount.
            </p>
            <a href="{{ route('register') }}" class="inline-block px-5 py-2 border border-slate-300 bg-white text-slate-700 text-sm font-semibold rounded-lg hover:bg-slate-100 transition-colors">
                Create agency account
            </a>
        </div>
    </div>
</section>

{{-- Comparison --}}
<section id="comparison" class="py-24 px-6 bg-slate-50">
    <div class="max-w-4xl mx-auto">
        <div class="text-center mb-12">
            <h2 class="text-3xl font-extrabold text-slate-900 mb-3">Simpler for small Drupal sites</h2>
            <p class="text-slate-500 text-sm max-w-2xl mx-auto">
                Platforms like Upsun, Acquia, and Pantheon are powerful enterprise solutions built for complex workloads. Lifna is designed for the simpler, more common case: small Drupal sites that just need to work, stay secure, and be easy to manage.
            </p>
        </div>
        <div class="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-200">
                        <th class="px-6 py-4 text-left font-semibold text-slate-900">Feature</th>
                        <th class="px-6 py-4 text-center font-semibold text-purple-700">Lifna</th>
                        <th class="px-6 py-4 text-center font-medium text-slate-500">Upsun / Acquia</th>
                        <th class="px-6 py-4 text-center font-medium text-slate-500">Pantheon</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @php $rows = [
                        ['Drupal-specific opinionated setup', '✓',         'Manual config',       'Manual config'],
                        ['Automatic security updates',        '✓',         '✗',                   '✗'],
                        ['Transparent fixed pricing',         '£25/mo',    'Variable/complex',    'Variable'],
                        ['Agency markup billing',             '✓',         '✗',                   'Limited'],
                        ['5-minute site creation',            '✓',         'Complex',             'Moderate'],
                        ['EU hosting (GDPR)',                 '✓',         'Options',             'US-primary'],
                        ['Free dev period',                   '60 days',   'Trial',               'Sandbox free'],
                        ['DDEV local dev download',           '✓',         'Manual',              'Manual'],
                    ]; @endphp
                    @foreach($rows as $row)
                    <tr class="hover:bg-slate-50">
                        <td class="px-6 py-3 text-slate-700">{{ $row[0] }}</td>
                        <td class="px-6 py-3 text-center font-semibold text-purple-700">{{ $row[1] }}</td>
                        <td class="px-6 py-3 text-center text-slate-500">{{ $row[2] }}</td>
                        <td class="px-6 py-3 text-center text-slate-500">{{ $row[3] }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-xs text-slate-400 text-center mt-4">Comparison based on publicly available information. For simple small Drupal sites — enterprise needs may be better served by other platforms.</p>
    </div>
</section>

{{-- Compliance --}}
<section class="py-24 px-6 bg-white">
    <div class="max-w-5xl mx-auto">
        <div class="text-center mb-12">
            <h2 class="text-3xl font-extrabold text-slate-900">Built with compliance in mind</h2>
        </div>
        @php $compliance = [
            ['lucide:earth',          'EU infrastructure', 'Hosted in the EU. No US data transfers for hosting.'],
            ['lucide:trash-2',        'Right to erasure',  'Request account or site deletion. Data removed after retention period.'],
            ['lucide:file-check-2',   'Consent tracking',  'Terms, privacy policy, and marketing consent recorded with timestamps.'],
            ['lucide:download',       'Data export',       'Download your site data and database at any time.'],
        ]; @endphp
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            @foreach($compliance as [$icon, $title, $desc])
            <div class="text-center p-6 bg-slate-50 rounded-2xl">
                <div class="w-10 h-10 rounded-xl bg-purple-100 flex items-center justify-center mx-auto mb-3">
                    <iconify-icon icon="{{ $icon }}" class="text-purple-700 text-lg"></iconify-icon>
                </div>
                <h3 class="text-sm font-semibold text-slate-900 mb-1">{{ $title }}</h3>
                <p class="text-xs text-slate-600 leading-relaxed">{{ $desc }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- CTA --}}
<section class="py-24 px-6 bg-purple-900 text-white text-center">
    <div class="max-w-2xl mx-auto">
        <h2 class="text-3xl font-extrabold mb-3">Ready to host your Drupal site properly?</h2>
        <p class="text-purple-200 mb-8">Start free, no card needed. £25/month when you go live.</p>
        <a href="{{ route('register') }}" class="inline-flex items-center gap-2 px-8 py-3.5 bg-white text-purple-900 text-base font-semibold rounded-xl hover:bg-purple-50 transition-colors shadow-xl">
            Create your free account
            <iconify-icon icon="lucide:arrow-right"></iconify-icon>
        </a>
    </div>
</section>

{{-- Footer --}}
<footer class="py-12 px-6 bg-slate-900 text-slate-400 text-sm">
    <div class="max-w-6xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-4">
        <div class="flex items-center gap-2">
            <div class="w-6 h-6 bg-purple-700 rounded flex items-center justify-center">
                <span class="text-white font-bold text-xs">L</span>
            </div>
            <span class="font-semibold text-white">Lifna</span>
            <span>· Simple Drupal hosting</span>
        </div>
        <div class="flex gap-6">
            <a href="{{ route('privacy') }}" class="hover:text-white transition-colors">Privacy</a>
            <a href="{{ route('terms') }}" class="hover:text-white transition-colors">Terms</a>
            <a href="{{ route('dpa') }}" class="hover:text-white transition-colors">DPA</a>
            <a href="{{ route('subprocessors') }}" class="hover:text-white transition-colors">Subprocessors</a>
        </div>
    </div>
    <div class="max-w-6xl mx-auto mt-6 text-xs text-slate-600">
        Hosted in the European Union. Drupal is a registered trademark of Dries Buytaert. Lifna is not affiliated with the Drupal Association.
    </div>
</footer>

</body>
</html>
