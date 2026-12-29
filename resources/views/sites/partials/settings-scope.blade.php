{{-- Says which half of a settings tab applies everywhere. The environment selector says it for the other half. --}}
<p class="flex items-start gap-1.5 text-sm text-fg-muted" data-settings-scope="site">
    <iconify-icon icon="lucide:layers" class="mt-0.5 shrink-0" aria-hidden="true"></iconify-icon>
    <span><span class="text-fg">Site-wide</span>{{ ' · ' . ($note ?? 'Applies to every environment of this site.') }}</span>
</p>
