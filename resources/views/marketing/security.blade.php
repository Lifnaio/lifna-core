@php
    $offer = app(\App\Services\MarketingOffer::class);

    $walkthrough = [
        'product' => 'Cloud',
        'context' => 'acme-website · 03:00',
        'title' => 'From advisory to reviewed update',
        'steps' => [
            [
                'tab' => 'Check every night',
                'badge' => 'Advisory found',
                'tone' => 'bad',
                'lead' => 'At 03:00 UTC Lifna runs composer audit against the production code.',
                'rows' => [['bad', 'drupal/core', 'demo advisory · moderately critical', 'Open']],
            ],
            [
                'tab' => 'Prepare the update',
                'badge' => 'Updating',
                'tone' => 'progress',
                'lead' => 'It updates the affected package on a new branch and builds a separate copy of the site from it.',
                'rows' => [
                    ['ok', 'branch', 'pilot/security/drupal-core-demo'],
                    ['ok', 'environment', 'scrubbed copy of production'],
                    ['ok', 'drush updb', 'ran cleanly'],
                ],
            ],
            [
                'tab' => 'Test it',
                'badge' => 'Checks passing',
                'tone' => 'ok',
                'lead' => 'Drupal has to start and answer requests. Then the pull request opens and your own GitHub checks run.',
                'rows' => [['ok', 'Health', 'HTTP 200', 'OK'], ['ok', 'GitHub checks', '4 of 4', 'Passed']],
            ],
            [
                'tab' => 'Review and deploy',
                'badge' => 'Waiting for you',
                'tone' => 'waiting',
                'lead' => 'Open the test site, read the change and merge it. Production still waits for someone to press Deploy.',
                'rows' => [['ok', 'PR #118', 'ready for review', 'Open'], ['waiting', 'Production', 'manual deploy', 'Waiting']],
            ],
        ],
    ];

    $outcomes = [
        ['Your GitHub checks pass, configuration is unchanged and no major version moves', 'Lifna merges the pull request on GitHub'],
        ['The branch is protected and needs a review', 'The pull request waits for your reviewer'],
        ['The repository has no checks', 'The pull request waits for a person'],
        ['Database updates changed Drupal’s configuration', 'The changed configuration is added to the pull request, which waits for a person'],
        ['The fix needs a major version', 'The pull request says so and waits for a person. Drupal core majors are never upgraded automatically'],
        ['A check fails', 'Nothing merges, and you can see which check and why'],
    ];

    $faq = [
        [
            'Can I make sure a person approves every update?',
            'Yes. Protect your main branch on GitHub and require a review, and Lifna can’t merge without one. Making approval the default inside Lifna is in development.',
        ],
        [
            'Does a merged update go live by itself?',
            'Not by default. Production uses manual deploys unless you switch it to automatic. If you do switch, a merge deploys.',
        ],
        [
            'What does the audit cover?',
            'The Composer packages in your production code, which includes Drupal core, contributed modules and PHP libraries, plus JavaScript packages where the project has a supported lockfile. It can’t find flaws in your own custom code.',
        ],
        [
            'Does a clean audit mean my site is secure?',
            'No. It means no published advisory matched your packages that night. Permissions, custom code, weak passwords and old accounts still need a person’s attention.',
        ],
        [
            'What if Drupal publishes something urgent during the day?',
            'The scheduled check runs overnight. For a highly critical release, start an audit yourself instead of waiting, or update the package on a preview and deploy it.',
        ],
    ];
@endphp
<x-marketing.page current="marketing.security" crumb="Drupal security updates" checked="2026-12-21"
    title="Automated Drupal Security Updates You Can Review | Lifna Cloud"
    description="Lifna checks each Drupal site’s packages every night, prepares the security update, tests it on a copy and opens a pull request. See exactly when it merges.">
    <x-marketing.hero eyebrow="Automated Drupal security updates" title="Wake up to a tested update, not a to-do."
        lead="Most of the work in a Drupal security release isn’t running Composer. It is copying the site, testing it and deciding whether it is safe. Lifna does the first two overnight and gives you what you need for the third.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('register')">Create an account</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" href="#rules">See the merge rules</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
        <div class="mt-12"><x-marketing.walkthrough :w="$walkthrough" /></div>
    </x-marketing.hero>

    <x-marketing.section :n="1" id="rules" title="What happens to each update"
        intro="These are the rules as they work today, including the case where Lifna merges without asking. That puts the change in your repository; it doesn’t deploy it to a production site on manual deploys.">
        <x-marketing.compare-table :cols="['If', 'Then']" :rows="$outcomes" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="review" title="What to look at before you merge" alt
        intro="A passing test tells you Drupal starts. It can’t tell you the site still does its job.">
        <x-marketing.features :items="[
            ['title' => 'Read the advisory', 'text' => 'Is your site affected in practice, and is there a step to take besides updating?'],
            ['title' => 'Try the important journey', 'text' => 'Submit the form, place the order or publish the page that would hurt most if it broke.'],
            ['title' => 'Sign in as an editor', 'text' => 'Updates often change the admin side first, where visitors never notice.'],
        ]" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="status" title="What is ready">
        <x-marketing.features :items="[
            ['title' => 'Nightly package check', 'text' => 'Composer advisories for every live site, with a record of each result.', 'status' => 'available'],
            ['title' => 'An update tested on a copy', 'text' => 'With database updates run and personal data scrubbed.', 'status' => 'available'],
            [
                'title' => 'Approval by a person as the default',
                'text' => 'Merging on its own becomes a setting you turn on.',
                'status' => $offer->status('person_approves_security_updates'),
            ],
        ]" />
        <x-marketing.prose class="mt-8" :paragraphs="['Using Lifna Pilot on other projects? Its own security workflow is separate and works on any repository.']" :link="['Security updates across Lifna', 'https://lifna.io/security-updates/']" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" alt />
</x-marketing.page>
