{{-- What else needs a person. Drupal's end of life is always named, because people have to plan for it. --}}
@php
    $others = collect($needs)->skip(1);
    $eol = $others->firstWhere('key', 'drupal-end-of-life');
    $uncounted = $others->count() - ($eol ? 1 : 0);
@endphp
@if ($eol)
    <span class="block text-xs text-warning-fg" title="{{ $eol['text'] }}" data-site-drupal-end-of-life>{{ $eol['short'] }}</span>
@endif
@if ($uncounted > 0)
    <span class="whitespace-nowrap text-xs text-fg-muted">+{{ $uncounted }} more</span>
@endif
