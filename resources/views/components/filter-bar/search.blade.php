@props(['name', 'label', 'value' => ''])
<div class="w-full sm:w-64">
    <x-lifna::search-input :name="$name" :label="$label" :value="$value" autocomplete="off" enterkeyhint="search" {{ $attributes }} />
</div>
