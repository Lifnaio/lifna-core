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
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: { sans: ['Inter', 'sans-serif'] },
                    colors: {
                        purple: { 50:'#faf5ff',100:'#f3e8ff',200:'#e9d5ff',300:'#d8b4fe',400:'#c084fc',500:'#a855f7',600:'#9333ea',700:'#7c3aed',800:'#6d28d9',900:'#5b21b6',950:'#3b0764' }
                    }
                }
            }
        }
    </script>
    <style>body{font-family:'Inter',sans-serif;}</style>
</head>
<body class="bg-white">

{{-- Nav --}}
<nav class="fixed top-0 left-0 right-0 z-50 bg-white/90 backdrop-blur-sm border-b border-gray-100">
    <div class="max-w-6xl mx-auto px-6 h-16 flex items-center justify-between">
        <div class="flex items-center gap-2">
            <div class="w-8 h-8 bg-purple-600 rounded-lg flex items-center justify-center">
                <span class="text-white font-bold text-sm">L</span>
            </div>
            <span class="text-xl font-bold text-gray-900">Lifna</span>
        </div>
        <div class="hidden md:flex items-center gap-6 text-sm font-medium text-gray-600">
            <a href="#features" class="hover:text-gray-900 transition-colors">Features</a>
            <a href="#how-it-works" class="hover:text-gray-900 transition-colors">How it works</a>
            <a href="#pricing" class="hover:text-gray-900 transition-colors">Pricing</a>
            <a href="#comparison" class="hover:text-gray-900 transition-colors">Compare</a>
        </div>
        <div class="flex items-center gap-3">
            <a href="{{ route('login') }}" class="text-sm font-medium text-gray-600 hover:text-gray-900">Sign in</a>
            <a href="{{ route('register') }}"
               class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                Start free
            </a>
        </div>
    </div>
</nav>

{{-- Hero --}}
<section class="pt-32 pb-20 px-6 bg-gradient-to-br from-purple-950 via-purple-900 to-purple-700 text-white overflow-hidden">
    <div class="max-w-4xl mx-auto text-center relative">
        <div class="inline-flex items-center gap-2 px-3 py-1 bg-white/10 rounded-full text-sm mb-8 backdrop-blur-sm">
            <span class="w-2 h-2 bg-green-400 rounded-full"></span>
            EU-hosted · GDPR-aware · Drupal-first
        </div>
        <h1 class="text-5xl sm:text-6xl font-extrabold tracking-tight mb-6 leading-tight">
            Simple Drupal hosting<br>
            <span class="text-purple-300">that keeps itself up to date</span>
        </h1>
        <p class="text-xl text-purple-200 max-w-2xl mx-auto mb-10 leading-relaxed">
            Create Drupal CMS sites in minutes. Safe automatic security updates. Branch preview environments. Agency reseller billing. All on EU infrastructure.
        </p>
        <div class="flex flex-col sm:flex-row items-center justify-center gap-4">
            <a href="{{ route('register') }}"
               class="w-full sm:w-auto px-8 py-4 bg-white text-purple-900 text-base font-bold rounded-xl hover:bg-purple-50 transition-colors shadow-lg">
                Start free — no card required
            </a>
            <a href="#pricing"
               class="w-full sm:w-auto px-8 py-4 border border-white/30 text-white text-base font-semibold rounded-xl hover:bg-white/10 transition-colors">
                View pricing →
            </a>
        </div>
        <p class="mt-6 text-sm text-purple-300">Free for 60 days. £25/month when you go live.</p>
    </div>
</section>

{{-- Features --}}
<section id="features" class="py-20 px-6 bg-white">
    <div class="max-w-6xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl sm:text-4xl font-extrabold text-gray-900 mb-4">Everything you need for small Drupal sites</h2>
            <p class="text-lg text-gray-500 max-w-2xl mx-auto">Built specifically for Drupal — no generic hosting, no complicated configuration.</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
            @php $features = [
                ['icon'=>'🚀','title'=>'Drupal CMS in minutes','desc'=>'Create a fully-configured Drupal site with best-practice defaults. No server setup, no infrastructure knowledge.'],
                ['icon'=>'🌿','title'=>'Live &amp; test environments','desc'=>'Every site gets a main/live environment and a develop/test environment. Deploy safely before going live.'],
                ['icon'=>'🔀','title'=>'Branch preview environments','desc'=>'Create preview environments from any Git branch. Up to 5 per site. Perfect for feature reviews.'],
                ['icon'=>'🔒','title'=>'Automatic security updates','desc'=>'Lifna checks for Drupal core and module security updates weekly. Review and approve before deploying.'],
                ['icon'=>'💾','title'=>'Daily backups','desc'=>'Automated daily backups with 30-day retention. Manual backups before any deploy. Restore with one click.'],
                ['icon'=>'📊','title'=>'Basic monitoring','desc'=>'Track visits, storage, bandwidth, and uptime. Warnings at 80% so you never get caught off guard.'],
                ['icon'=>'🏢','title'=>'Agency reseller billing','desc'=>'Set client-facing prices. Lifna collects from clients, keeps £25, accrues your markup as monthly payouts.'],
                ['icon'=>'🇪🇺','title'=>'EU-hosted, GDPR-aware','desc'=>'Hosted in the European Union. Account deletion, data export, consent tracking, and retention policies built in.'],
                ['icon'=>'💻','title'=>'DDEV-friendly','desc'=>'Download a DB dump and files archive to spin up a local DDEV environment in minutes.'],
            ]; @endphp

            @foreach($features as $f)
            <div class="bg-gray-50 rounded-xl p-6 hover:bg-purple-50 transition-colors">
                <div class="text-3xl mb-3">{!! $f['icon'] !!}</div>
                <h3 class="text-base font-semibold text-gray-900 mb-2">{{ $f['title'] }}</h3>
                <p class="text-sm text-gray-600 leading-relaxed">{{ $f['desc'] }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- How it works --}}
<section id="how-it-works" class="py-20 px-6 bg-purple-50">
    <div class="max-w-4xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl font-extrabold text-gray-900 mb-4">Get your Drupal site live in 4 steps</h2>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
            @php $steps = [
                ['n'=>'1','title'=>'Create your site','desc'=>'Choose a name, pick a slug. We provision Drupal with a live preview URL in under 2 minutes.'],
                ['n'=>'2','title'=>'Test safely','desc'=>'Push changes to your develop or preview environment. Deploy to test before touching your live site.'],
                ['n'=>'3','title'=>'Go live with your domain','desc'=>'Add your custom domain. Follow our DNS instructions. Billing activates at £25/month.'],
                ['n'=>'4','title'=>'We handle security','desc'=>'Lifna monitors for Drupal security advisories and raises a review. You approve, we deploy.'],
            ]; @endphp
            @foreach($steps as $step)
            <div class="text-center">
                <div class="w-12 h-12 bg-purple-600 text-white rounded-full flex items-center justify-center text-lg font-bold mx-auto mb-4">{{ $step['n'] }}</div>
                <h3 class="text-base font-semibold text-gray-900 mb-2">{{ $step['title'] }}</h3>
                <p class="text-sm text-gray-600 leading-relaxed">{{ $step['desc'] }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- Pricing --}}
<section id="pricing" class="py-20 px-6 bg-white">
    <div class="max-w-4xl mx-auto">
        <div class="text-center mb-14">
            <h2 class="text-3xl font-extrabold text-gray-900 mb-4">Simple, transparent pricing</h2>
            <p class="text-gray-500">One plan. One price. No surprises.</p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-8 max-w-2xl mx-auto">
            {{-- Free / dev --}}
            <div class="border border-gray-200 rounded-2xl p-8">
                <p class="text-sm font-semibold text-gray-500 uppercase tracking-wider mb-2">Development</p>
                <p class="text-4xl font-extrabold text-gray-900 mb-1">Free</p>
                <p class="text-sm text-gray-500 mb-6">For 60 days · no card needed</p>
                <ul class="space-y-2 text-sm text-gray-700 mb-8">
                    <li>✓ Lifna subdomain URL</li>
                    <li>✓ Full deploy pipeline</li>
                    <li>✓ Backups</li>
                    <li>✓ Security update checks</li>
                    <li>✗ Custom domain</li>
                    <li class="text-gray-400 text-xs">Development/testing use only</li>
                </ul>
                <a href="{{ route('register') }}" class="block text-center py-2.5 border border-purple-600 text-purple-600 text-sm font-semibold rounded-lg hover:bg-purple-50 transition-colors">
                    Start free
                </a>
            </div>

            {{-- Live --}}
            <div class="border-2 border-purple-600 rounded-2xl p-8 bg-purple-50 relative">
                <span class="absolute -top-3 left-1/2 -translate-x-1/2 bg-purple-600 text-white text-xs font-semibold px-3 py-1 rounded-full">Most popular</span>
                <p class="text-sm font-semibold text-purple-600 uppercase tracking-wider mb-2">Live site</p>
                <p class="text-4xl font-extrabold text-gray-900 mb-1">£25 <span class="text-xl font-medium text-gray-500">/month</span></p>
                <p class="text-sm text-gray-500 mb-6">Per live site · cancel anytime</p>
                <ul class="space-y-2 text-sm text-gray-700 mb-8">
                    <li>✓ Custom domain</li>
                    <li>✓ 20,000 visits/month</li>
                    <li>✓ 1GB database · 10GB files</li>
                    <li>✓ Live + develop + 5 preview envs</li>
                    <li>✓ Daily backups (30-day retention)</li>
                    <li>✓ Automatic security updates</li>
                    <li>✓ Deploy logs &amp; monitoring</li>
                </ul>
                <a href="{{ route('register') }}" class="block text-center py-2.5 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 transition-colors">
                    Get started →
                </a>
            </div>
        </div>

        {{-- Agency note --}}
        <div class="mt-12 text-center p-8 bg-gray-50 rounded-2xl max-w-2xl mx-auto">
            <h3 class="text-lg font-semibold text-gray-900 mb-2">Agency? Set your own client prices</h3>
            <p class="text-sm text-gray-600 mb-4">
                Base cost is always £25/month per live site. You set the client-facing price. Lifna collects from the client, keeps £25, and accrues your markup as a monthly payout.
                Agencies with 10+ active paying sites can apply for a 10% volume discount.
            </p>
            <a href="{{ route('register') }}" class="inline-block px-6 py-2.5 border border-gray-300 text-gray-700 text-sm font-semibold rounded-lg hover:bg-gray-100 transition-colors">
                Create agency account
            </a>
        </div>
    </div>
</section>

{{-- Comparison --}}
<section id="comparison" class="py-20 px-6 bg-gray-50">
    <div class="max-w-4xl mx-auto">
        <div class="text-center mb-12">
            <h2 class="text-3xl font-extrabold text-gray-900 mb-4">Simpler for small Drupal sites</h2>
            <p class="text-gray-500 text-sm">
                Platforms like Upsun, Acquia, Pantheon, and amazee.io are powerful enterprise solutions built for complex workloads. Lifna is designed for the simpler, more common case: small Drupal sites that just need to work, stay secure, and be easy to manage.
            </p>
        </div>
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white">
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200">
                        <th class="px-6 py-4 text-left font-semibold text-gray-900">Feature</th>
                        <th class="px-6 py-4 text-center font-semibold text-purple-700">Lifna</th>
                        <th class="px-6 py-4 text-center font-medium text-gray-500">Upsun / Acquia</th>
                        <th class="px-6 py-4 text-center font-medium text-gray-500">Pantheon</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @php $rows = [
                        ['Drupal-specific opinionated setup','✓','Manual config','Manual config'],
                        ['Automatic security updates','✓','✗','✗'],
                        ['Transparent fixed pricing','✓ £25/mo','Variable/complex','Variable'],
                        ['Agency markup billing','✓','✗','Limited'],
                        ['5-minute site creation','✓','Complex','Moderate'],
                        ['EU hosting (GDPR)','✓','Options available','US-primary'],
                        ['Free dev period','✓ 60 days','Trial','Sandbox free'],
                        ['DDEV local dev download','✓','Manual','Manual'],
                    ]; @endphp
                    @foreach($rows as $row)
                    <tr>
                        <td class="px-6 py-3 text-gray-700">{{ $row[0] }}</td>
                        <td class="px-6 py-3 text-center font-semibold text-purple-700">{{ $row[1] }}</td>
                        <td class="px-6 py-3 text-center text-gray-500">{{ $row[2] }}</td>
                        <td class="px-6 py-3 text-center text-gray-500">{{ $row[3] }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-xs text-gray-400 text-center mt-4">Comparison based on publicly available information as of 2024. For simple small Drupal sites. Enterprise needs may be better served by other platforms.</p>
    </div>
</section>

{{-- GDPR/Compliance --}}
<section class="py-20 px-6 bg-white">
    <div class="max-w-4xl mx-auto">
        <div class="text-center mb-12">
            <h2 class="text-3xl font-extrabold text-gray-900 mb-4">Built with compliance in mind</h2>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
            @php $compliance = [
                ['icon'=>'🇪🇺','title'=>'EU infrastructure','desc'=>'Hosted in the EU. No US data transfers for hosting.'],
                ['icon'=>'🗑','title'=>'Right to erasure','desc'=>'Request account or site deletion. Data removed after retention period.'],
                ['icon'=>'📋','title'=>'Consent tracking','desc'=>'Terms, privacy policy, and marketing consent recorded with timestamps.'],
                ['icon'=>'📦','title'=>'Data export','desc'=>'Download your site data and database at any time.'],
            ]; @endphp
            @foreach($compliance as $c)
            <div class="text-center p-6 bg-gray-50 rounded-xl">
                <div class="text-3xl mb-3">{{ $c['icon'] }}</div>
                <h3 class="text-sm font-semibold text-gray-900 mb-2">{{ $c['title'] }}</h3>
                <p class="text-xs text-gray-600 leading-relaxed">{{ $c['desc'] }}</p>
            </div>
            @endforeach
        </div>
    </div>
</section>

{{-- CTA --}}
<section class="py-20 px-6 bg-purple-900 text-white text-center">
    <div class="max-w-2xl mx-auto">
        <h2 class="text-3xl font-extrabold mb-4">Ready to host your Drupal site properly?</h2>
        <p class="text-purple-200 mb-8">Start free, no card needed. £25/month when you go live.</p>
        <a href="{{ route('register') }}"
           class="inline-block px-8 py-4 bg-white text-purple-900 text-base font-bold rounded-xl hover:bg-purple-50 transition-colors shadow-lg">
            Create your free account →
        </a>
    </div>
</section>

{{-- Footer --}}
<footer class="py-12 px-6 bg-gray-900 text-gray-400 text-sm">
    <div class="max-w-6xl mx-auto flex flex-col sm:flex-row items-center justify-between gap-4">
        <div class="flex items-center gap-2">
            <div class="w-6 h-6 bg-purple-600 rounded flex items-center justify-center">
                <span class="text-white font-bold text-xs">L</span>
            </div>
            <span class="font-semibold text-white">Lifna</span>
            <span>· Simple Drupal hosting</span>
        </div>
        <div class="flex gap-6">
            <a href="{{ route('privacy') }}" class="hover:text-white transition-colors">Privacy Policy</a>
            <a href="{{ route('terms') }}" class="hover:text-white transition-colors">Terms</a>
            <a href="{{ route('dpa') }}" class="hover:text-white transition-colors">DPA</a>
            <a href="{{ route('subprocessors') }}" class="hover:text-white transition-colors">Subprocessors</a>
        </div>
    </div>
    <div class="max-w-6xl mx-auto mt-6 text-xs text-gray-600">
        Hosted in the European Union. Drupal is a registered trademark of Dries Buytaert. Lifna is not affiliated with the Drupal Association.
    </div>
</footer>

</body>
</html>
