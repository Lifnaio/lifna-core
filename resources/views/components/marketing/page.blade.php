@props(['title', 'description', 'current', 'crumb' => null, 'schema' => null, 'checked' => null])
{{-- The frame every Lifna Cloud marketing page shares: navigation, breadcrumb, page data and the links to the rest of the cluster. --}}
@php
    $pages = app(\App\Services\MarketingPages::class);
    $nav = $pages->nav($current);
    $schema ??= [
        '@type' => 'WebPage',
        'name' => $title,
        'description' => $description,
        'url' => $pages->canonical(route($current, [], false)),
        'author' => ['@type' => 'Person', 'name' => 'Chris Archer', 'jobTitle' => 'Founder of Lifna and Senior Drupal Developer'],
        'publisher' => ['@type' => 'Organization', 'name' => 'Lifna', 'url' => 'https://lifna.io'],
        ...$checked ? ['dateModified' => $checked] : [],
    ];
@endphp
<x-marketing.layout product="Cloud" :title="$title" :description="$description" :assets="['resources/css/app.css', 'resources/js/marketing.js']" :nav="$nav" :sign-in="route('login')" :cta="['Create an account', route('register')]" :footer-links="$pages->footerLinks()"
    :schema="$schema" :social-image="['images/social/lifna-cloud.png', 'Lifna Cloud: Drupal on your own cloud server, without the server work.']">
    @if ($crumb)
        <x-marketing.breadcrumbs :items="[['Cloud', route('welcome')], [$crumb, route($current)]]" />
    @endif
    {{ $slot }}
    <x-marketing.hub-footer :groups="$pages->groups()" />
</x-marketing.layout>
