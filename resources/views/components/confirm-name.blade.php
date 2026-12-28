@props(['name', 'id' => 'confirm-name', 'what' => 'name'])
{{-- Goes inside the form that deletes something, or in the form slot of a confirm modal. Check it on the server with App\Rules\TypedName. --}}
<div {{ $attributes->class('w-full') }}>
    <label for="{{ $id }}" class="block text-sm text-fg">Type the {{ $what }} <strong
            class="select-all break-all font-semibold">{{ $name }}</strong> to confirm</label>
    <x-lifna::input :id="$id" name="confirm_name" type="text" class="mt-1.5" required autocomplete="off" autocapitalize="none" autocorrect="off"
        spellcheck="false" data-confirm-name="{{ $name }}" data-lifna-initial-focus />
    @error('confirm_name')
        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
    @enderror
</div>
