@php
    $guide = fn(string $slug): string => route('docs.guides.show', $slug);
    $start = [
        ['New site', 'Create a site', 'Start from Drupal CMS, Commerce Kickstart or Drupal core.', $guide('create-a-site')],
        ['GitHub', 'Connect a repository', 'Import a Drupal project, or keep a new site’s code in Git.', $guide('connect-a-repository')],
        ['Existing site', 'Move a site to Lifna', 'Bring the code, database and files, then switch your domain.', $guide('migrate-a-site')],
    ];
    $reference = [
        [
            'title' => 'Setting up a site',
            'text' => 'The whole path on one page, from a local copy to a launch checklist.',
            'link' => ['Read the setup guide', route('docs.setting-up-a-site')],
        ],
        [
            'title' => 'PHP on Lifna',
            'text' => 'Supported versions, extensions, tools and runtime limits.',
            'link' => ['See the PHP details', route('docs.php')],
        ],
        [
            'title' => 'The lifna command-line tool',
            'text' => 'Install it, sign in, run Drush and copy databases and files.',
            'link' => ['Set up the CLI', $guide('cli')],
        ],
    ];
@endphp
<x-marketing.docs title="Docs" description="Guides and reference for creating, deploying and looking after Drupal sites on Lifna.">
    <x-marketing.hero eyebrow="Docs" title="Build and run Drupal sites on Lifna."
        lead="Step-by-step guides for every part of Lifna, from your first site to going live and keeping it healthy.">
        <div class="mt-8 max-w-xl">
            @include('support.help._search', ['query' => ''])
        </div>
    </x-marketing.hero>

    <x-marketing.section id="start" title="Start here">
        <x-marketing.related :items="$start" />
    </x-marketing.section>

    <x-marketing.section id="guides" title="Guides by topic" alt>
        <div class="mt-8">
            @include('support.help._categories', ['categories' => app(\App\Services\Support\HelpArticles::class)->byCategory()])
        </div>
    </x-marketing.section>

    <x-marketing.section id="reference" title="Reference">
        <x-marketing.features :items="$reference" />
    </x-marketing.section>
</x-marketing.docs>
