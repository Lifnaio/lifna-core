{{--
    The one form that makes a DDEV access token, on every tab that needs one. Pull is always part of it, because a
    project signs in with it. Anything that changes the environment is off until someone turns it on.
    Pass forPush where the whole point is to send data, and the button says so.
--}}
@php($forPush ??= false)
<form method="POST" action="{{ route('sites.local-access-tokens.store', $site->slug) }}" class="mt-3 space-y-4" data-ddev-token>
    @csrf
    <input type="hidden" name="environment_id" value="{{ $selectedEnvironment->id }}">
    <div class="grid gap-4 sm:max-w-lg sm:grid-cols-[minmax(0,1fr)_9rem]">
        <div>
            <x-lifna::label for="token_name">Name of this project or computer</x-lifna::label>
            <x-lifna::input id="token_name" name="name" type="text" value="{{ old('name', 'DDEV local') }}" maxlength="120" :error="$errors->get('name')" />
        </div>
        <div>
            <x-lifna::label for="token_expires">Works for</x-lifna::label>
            <x-lifna::select id="token_expires" name="expires_in_days">
                @foreach ([7, 30, 90] as $days)
                    <option value="{{ $days }}" @selected((int) old('expires_in_days', $forPush ? 7 : 90) === $days)>{{ $days }} days</option>
                @endforeach
            </x-lifna::select>
        </div>
    </div>
    @if ($forPush)
        <input type="hidden" name="abilities[]" value="push">
        <p class="text-fg-muted">This token can pull from {{ $environmentName }}, and <strong class="font-medium text-fg">replace its database and public
                files</strong>. It works with {{ $environmentName }} only.</p>
    @else
        <fieldset>
            <legend class="mb-1 text-sm font-medium text-fg">What it can do on {{ $environmentName }}</legend>
            <p class="py-1 text-fg">Pull <span class="block text-xs text-fg-muted">Copy the database and public files to your computer. Every token can.</span>
            </p>
            @include('sites.data.ability-fields', ['granted' => (array) old('abilities', []), 'prefix' => 'new'])
        </fieldset>
    @endif
    @error('abilities')
        <p class="text-sm text-danger-fg" role="alert">{{ $message }}</p>
    @enderror
    <x-lifna::button class="max-sm:h-auto max-sm:min-h-8 max-sm:whitespace-normal max-sm:py-1.5"
        icon="lucide:key-round">{{ $forPush ? 'Create token that can push to ' . $environmentName : 'Create token for ' . $environmentName }}</x-lifna::button>
</form>
