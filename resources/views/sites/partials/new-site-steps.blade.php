{{--
    The whole journey from picking a starting point to a site you can open, on the form and on the new site's own page.
    $current is the step under way (0-based); $failed marks it as stopped there.
--}}
@php
    $newSiteSteps = ['Name and starting point', 'Where it runs', 'Review', 'Building', 'Drupal setup'];
@endphp
<x-lifna::steps :steps="$newSiteSteps" :current="$current" :failed="$failed ?? false" label="New site" data-new-site-steps class="{{ $class ?? 'mb-6' }}" />
