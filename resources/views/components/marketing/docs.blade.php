@props(['title', 'description'])
{{-- The frame of every page under /docs: the same navigation and footer as the marketing pages, so docs read as part of one site. --}}
@php
    $pages = app(\App\Services\MarketingPages::class);
    $signedIn = auth()->check();
@endphp
<x-marketing.layout product="Cloud" :title="$title . ' | Lifna Docs'" :description="$description" :assets="['resources/css/app.css', 'resources/js/marketing.js']" :nav="$pages->nav('docs.index')" :sign-in="$signedIn ? null : route('login')" :cta="$signedIn ? ['Your sites', route('sites.index')] : ['Create an account', route('register')]" :footer-links="$pages->footerLinks()"
    :social-image="['images/social/lifna-cloud.png', 'Lifna Cloud: Drupal on your own cloud server, without the server work.']">
    {{ $slot }}
    <x-marketing.hub-footer :groups="$pages->groups()" />
    <x-lifna::behaviours />
</x-marketing.layout>
