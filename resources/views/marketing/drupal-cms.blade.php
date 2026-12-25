@php
    $cms = config('lifna.site_starters')['drupal/cms'];
    $phpVersions = implode(', ', array_diff(config('lifna.supported_php_versions'), config('lifna.legacy_php_versions')));

    $needs = [
        ['cells' => ['A Composer project', 'Created for you from the drupal/cms project, so updates work the way Drupal expects'], 'status' => 'available'],
        ['cells' => ['A site template', 'You choose one in Drupal’s own installer, not in Lifna'], 'status' => 'available'],
        ['cells' => ['Cron', 'Runs every 15 minutes on production without a crontab to edit'], 'status' => 'available'],
        ['cells' => ['Email that arrives', 'Send through Lifna’s relay on your domain, or use your own SMTP provider'], 'status' => 'available'],
        ['cells' => ['Somewhere to try a recipe', 'Apply it on a preview first, then export the configuration and deploy it'], 'status' => 'available'],
        [
            'cells' => ['Keys for AI features', 'Add your own provider’s key as an environment variable; values are encrypted when stored'],
            'status' => 'available',
        ],
    ];

    $choose = [
        [
            'Best for',
            'Marketing sites, charities and small teams who want to start editing',
            'Shops selling products with Drupal Commerce',
            'Developers who want only the modules they choose',
        ],
        [
            'You begin with',
            'A modern admin, sensible defaults and a site template',
            'A storefront theme, catalogue, cart and checkout',
            'The standard install profile',
        ],
        ['You will still do', 'Your content, branding and any custom features', 'Payment, tax and delivery set-up', 'Everything else'],
    ];

    $faq = [
        [
            'Is Drupal CMS different from Drupal?',
            'Drupal CMS is Drupal core with modules, configuration and an admin experience already chosen. Underneath it is an ordinary Drupal site, so you can add any module and host it anywhere Drupal runs.',
        ],
        [
            'Which version do you install?',
            "New sites use the {$cms['version']} release range of drupal/cms, so Composer picks the newest release in that range.",
        ],
        [
            'Can I move a Drupal CMS site I have already built?',
            'Yes, if its Composer project is in a GitHub repository. Follow the migration steps to bring the database and files.',
        ],
        [
            'Can people without technical skills run it?',
            'They can edit the site without touching Lifna. Someone comfortable with Drupal should still review updates and plan changes.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.drupal-cms" crumb="Drupal CMS hosting" checked="2026-12-21" title="Drupal CMS Hosting on Your Own Server | Lifna Cloud"
    description="Create a Drupal CMS site without setting up Composer, cron or a web server. Pick a site template, try recipes on a preview, and keep the code and data.">
    <x-marketing.hero eyebrow="Drupal CMS hosting" title="Start with Drupal CMS, not with server set-up."
        lead="Choose Drupal CMS when you create a site. Lifna builds the project, database and web server, then hands you to Drupal’s installer to pick a site template.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create a Drupal CMS site</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('migrate')">Move an existing site</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
        <x-marketing.facts class="mt-8" :items="[
            ['Project', 'drupal/cms', $cms['version']],
            ['PHP for new sites', $phpVersions],
            ['Database', 'MariaDB 11'],
            ['Admin access', 'full Drupal admin'],
        ]" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="needs" title="What Drupal CMS needs from a host"
        intro="Drupal CMS is easier to use than plain Drupal, but it still needs the same things underneath.">
        <x-marketing.table :cols="['It needs', 'What Lifna does', 'Status']" :rows="$needs" />
        <x-marketing.cost-link />
    </x-marketing.section>

    <x-marketing.section :n="2" id="choose" title="Drupal CMS, Commerce Kickstart or plain Drupal?" alt
        intro="Lifna offers all three as starting points. You can’t swap one for another later, so it is worth a minute now.">
        <x-marketing.compare-table :cols="['', 'Drupal CMS', 'Commerce Kickstart', 'Drupal core']" :rows="$choose" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="recipes" title="Try recipes where nobody is looking">
        <x-marketing.prose :paragraphs="[
            'A recipe changes configuration when you apply it, and Drupal has no button to undo it. That makes the live site the wrong place to find out what one does.',
            'Create a preview from production, apply the recipe there, and look at the result. If you want it, export the configuration, commit it and deploy. If you don’t, delete the preview.',
        ]" :link="['How preview environments work', route('marketing.previews')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
    <x-marketing.closing title="Create your Drupal CMS site" text="The installer opens as soon as the environment is ready.">
        <x-slot:actions><x-lifna::button :href="route('register')">Create an account</x-lifna::button></x-slot:actions>
    </x-marketing.closing>
</x-marketing.page>
