@php
    $previewEnvs = config('lifna.max_preview_environments');

    $steps = [
        ['Create an account', 'Sign up, or accept an invitation to a team that already uses Lifna. You set up two-factor sign-in with an authenticator app.'],
        ['Choose what to build', 'Start with Drupal CMS, Commerce Kickstart or plain Drupal, or import a Composer-based Drupal project from GitHub.'],
        ['Choose the server', 'Say what you will run and Lifna suggests a size. Pick a region at Hetzner. One server can run several sites.'],
        ['Check the cost', 'You see the server’s monthly cost before you order it, with daily backups and tax included.'],
        ['Create the site', 'Lifna builds the environment and shows each step as it runs. If a step fails, you see which one and its log.'],
        ['Open Drupal', 'A new site opens in the Drupal installer. An imported site deploys your code, ready for its database and files.'],
    ];

    $who = [
        [
            'The server itself',
            'Installs an agent on it and sends it signed jobs',
            'Runs the hardware, network and data centre',
            'Choose the size, region and when to resize',
        ],
        ['Operating system', 'Turns on daily Ubuntu security updates and restarts when one needs it', '—', 'Nothing day to day'],
        ['PHP and the web server', 'Builds the images your sites run on and moves sites to newer ones', '—', 'Choose the PHP version'],
        ['Drupal core and modules', 'Audits them, prepares security updates and tests them', '—', 'Review changes, plan major upgrades, decide what goes live'],
        ['Your own code', 'Builds and deploys it from Git', '—', 'Write it, review it, fix it'],
        [
            'Backups',
            'Takes, encrypts and checks them, and restores when you ask',
            'Offers its own server backups',
            'Decide when to restore, and test that the result is what you expect',
        ],
        ['Domain and DNS', 'Issues and renews the HTTPS certificate', '—', 'Own the domain and point it at the server'],
        ['Availability', 'Reports what it can see', 'Stands behind its own service terms', 'Decide how much downtime the site can stand, and size for it'],
    ];

    $faq = [
        [
            'Do I need to know how to run a server?',
            'No. You choose a region and a size. Lifna installs what Drupal needs, and you never have to log in to the server to deploy a site.',
        ],
        [
            'What happens to my sites if I stop using Lifna?',
            'Export the code, database and files first. It is ordinary Drupal, so it runs anywhere Drupal does. Deleting a server deletes what is on it, so do that last.',
        ],
        [
            'Can Lifna open a shell on my server?',
            'The agent has no job for that. It connects out to Lifna, accepts a fixed list of signed jobs, and commands run inside one site’s own container. The agent’s code is public under the MIT licence.',
        ],
        [
            'Do you guarantee uptime?',
            'No. A site runs on one server, and that server depends on Hetzner. If you need several servers behind a load balancer, Lifna is not the right fit today.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.how-it-works" crumb="How it works" checked="2026-12-21" title="How Lifna Works: Your Server, Our Drupal Tooling | Lifna Cloud"
    description="How Lifna Cloud runs Drupal on a cloud server: the steps from sign-up to a working site, and which jobs belong to Lifna, Hetzner and you.">
    <x-marketing.hero eyebrow="How it works" title="You choose the server. Lifna looks after Drupal on it."
        lead="Lifna is the layer between your Git repository and a cloud server. It builds the site, deploys changes, takes backups and prepares security updates, so you get a server of your own without becoming its administrator.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('docs.setting-up-a-site')">Read the setup guide</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="first-site" title="From sign-up to a working site"
        intro="PHP settings, extra branches and server details have sensible defaults. You can change them later.">
        <ol class="mt-8 border-b border-line">
            @foreach ($steps as [$title, $text])
                <li class="grid grid-cols-[2.5rem_1fr] gap-x-4 border-t border-line py-5">
                    <span class="font-mono text-[13px] text-accent-fg" aria-hidden="true">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                    <div>
                        <h3 class="text-[15px] font-semibold">{{ $title }}</h3>
                        <p class="mt-1 max-w-2xl text-sm leading-relaxed text-fg-muted">{{ $text }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </x-marketing.section>

    <x-marketing.section :n="2" id="responsibilities" title="Who looks after what" alt
        intro="Three parties are involved: Lifna, Hetzner and you. This is where each one’s work starts and stops.">
        <x-marketing.compare-table :cols="['Area', 'Lifna', 'Hetzner', 'You']" :rows="$who" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="owning-the-server" title="Whose account is the server in?">
        <x-marketing.prose :paragraphs="[
            'Lifna’s. Lifna creates the server in its own Hetzner account, for your sites only, and you pay for it through Lifna at the price you saw before ordering. There is no Hetzner account for you to open or look after.',
            'Your code, database and files are yours, and you can export them at any time.',
        ]" :link="['Regions and sizes at Hetzner', route('marketing.providers')]" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="everyday" title="What a normal week looks like" alt>
        <x-marketing.prose :paragraphs="[
            'You build locally with DDEV and push a branch. A colleague opens it on a preview environment, one of up to ' .
            $previewEnvs .
            ' a site can have. When it is right, you merge, and production waits until someone presses Deploy.',
            'Overnight, Lifna backs up each site and checks its Composer packages against published security advisories. If one applies, there is a tested pull request to look at in the morning.',
        ]" :link="['How preview environments work', route('marketing.previews')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
