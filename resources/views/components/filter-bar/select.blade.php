@props(['name', 'label', 'options', 'value' => null, 'default' => null])
{{-- The first option is what the page shows with no choice made, so it stays out of the address. --}}
<label class="flex min-w-0 max-sm:flex-1 max-sm:basis-2/5">
    <span class="sr-only">{{ $label }}</span>
    <x-lifna::select :name="$name" :data-default="$default ?? array_key_first($options)" {{ $attributes->class('sm:!w-auto max-w-full') }}>
        @foreach ($options as $option => $text)
            <option value="{{ $option }}" @selected((string) $value === (string) $option)>{{ $text }}</option>
        @endforeach
    </x-lifna::select>
</label>
