@props(['name', 'label', 'value' => ''])
<div class="max-sm:-order-2 max-sm:flex-1 max-sm:basis-2/3 sm:w-64">
    <x-lifna::search-input :name="$name" :label="$label" :value="$value" autocomplete="off" enterkeyhint="search" {{ $attributes }} />
</div>
