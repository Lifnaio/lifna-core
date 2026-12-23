@php
    $offer = app(\App\Services\MarketingOffer::class);

    $roles = [
        ['cells' => ['Owner', 'Everything, including other owners and deleting the team', 'Directors']],
        ['cells' => ['Admin', 'Members, invitations and every site, including deleting one', 'Operations leads']],
        ['cells' => ['Developer', 'Create sites, deploy, and change settings and variables', 'Developers and trusted freelancers']],
        ['cells' => ['Viewer', 'Read only', 'Account managers, and clients in a team of their own']],
    ];

    $arrange = [
        ['One server for all clients', 'Lowest cost, one thing to watch', 'A resize or restart affects every client at once'],
        ['One server for each client', 'Clear costs to pass on, and simple to hand over', 'Small clients pay for capacity they don’t use'],
        ['Small clients together, large ones apart', 'Most of the saving with less shared risk', 'You need a rule for when a client moves out'],
    ];

    $faq = [
        [
            'Who pays the cloud provider?',
            'Whoever holds the account. You or the client can create the server and connect it to Lifna, and the provider bills that account. If Lifna creates the server, you pay for it through Lifna.',
        ],
        ['Can clients sign in?', 'Yes. Invite them as viewers. A viewer sees every site in the team, so put that client’s sites in a team of their own first.'],
        [
            'What happens when a client leaves?',
            'Export the site’s code, database and files and hand them over. It is an ordinary Composer-based Drupal project, so any Drupal developer can pick it up.',
        ],
        ['Can we put our own brand on the dashboard?', 'No. The dashboard and its emails say Lifna.'],
    ];
@endphp
<x-marketing.page current="marketing.agencies" crumb="Drupal hosting for agencies" checked="2026-12-21"
    title="Drupal Hosting for Agencies With Many Client Sites | Lifna Cloud"
    description="Run client Drupal sites from one workspace. Decide how to split servers between clients, who can deploy, how to review updates, and how to hand a site back.">
    <x-marketing.hero eyebrow="Drupal hosting for agencies" title="Every client’s Drupal site, run the same way."
        lead="The tenth client site should not have its own hosting login, deploy script and update routine. Bring them into one workspace, and give each person only the access they need.">
        <x-slot:actions>
            <x-lifna::button size="lg" :href="route('interest.create')">Talk to us about your sites</x-lifna::button>
            <x-lifna::button size="lg" variant="secondary" :href="route('register')">Create an account</x-lifna::button>
        </x-slot:actions>
        <x-marketing.author checked="2026-12-21" />
    </x-marketing.hero>

    <x-marketing.section :n="1" id="servers" title="How to divide your servers"
        intro="A server can run many sites, so the first decision is which clients share one.">
        <x-marketing.compare-table :cols="['Arrangement', 'What you gain', 'What to watch']" :rows="$arrange" />
        <x-marketing.prose class="mt-8" :paragraphs="[
            'Whichever you choose, every site keeps its own containers, database and private network. Client sites on one server can’t reach each other’s data.',
        ]" />
    </x-marketing.section>

    <x-marketing.section :n="2" id="roles" title="Who can do what" alt>
        <x-marketing.table :cols="['Role', 'What they can do', 'Good for']" :rows="$roles" />
    </x-marketing.section>

    <x-marketing.section :n="3" id="work" title="Less work repeated for each client">
        <x-marketing.features :items="[
            [
                'title' => 'Show clients a preview',
                'text' => 'Send a link to the branch you want signed off, instead of a screenshot or a shared staging site.',
                'status' => 'available',
            ],
            [
                'title' => 'Security updates for every site',
                'text' => 'Each site is audited, and its updates arrive as pull requests your team already knows how to review.',
                'status' => 'available',
            ],
            [
                'title' => 'Local copies in one command',
                'text' => 'ddev pull lifna fetches a site’s database and files into a developer’s project.',
                'status' => 'available',
            ],
            ['title' => 'Set each client’s price', 'text' => 'Record what a client pays for a site and see your margin.', 'status' => 'available'],
            [
                'title' => 'Client-owned infrastructure',
                'text' => 'Connect a server from the client’s own provider account, so they keep it if you part ways.',
                'status' => $offer->status('own_server'),
            ],
            ['title' => 'White-label dashboard', 'text' => 'Your brand in place of ours.', 'status' => 'not-offered'],
        ]" />
    </x-marketing.section>

    <x-marketing.section :n="4" id="moving" title="Moving a portfolio" alt>
        <x-marketing.prose :paragraphs="[
            'Start with a site that is small, live and maintained by someone in the room. It will show you which of your habits need to change: files committed to Git, a missing composer.lock, settings nobody wrote down.',
            'Then move sites in groups that share a codebase or a developer. Leave the oldest until last, because any site that isn’t managed with Composer needs that work done first.',
        ]" :link="['The migration steps for one site', route('migrate')]" />
    </x-marketing.section>

    <x-marketing.faq :items="$faq" />
</x-marketing.page>
