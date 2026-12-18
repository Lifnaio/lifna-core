<x-app-layout title="Recovery codes">
    <x-page-header title="Save your recovery codes" subtitle="If you lose your phone, each code lets you sign in once. This is the only time they are shown."
        icon="lucide:life-buoy" />

    <div class="max-w-2xl space-y-4">
        <x-card title="Recovery codes" subtitle="Store them in your password manager or somewhere safe offline." tone="warning">
            <ul class="grid grid-cols-2 gap-2 rounded-xl bg-slate-50 p-4 font-mono text-sm text-slate-900" data-recovery-codes>
                @foreach ($codes as $code)
                    <li>{{ $code }}</li>
                @endforeach
            </ul>

            <div class="mt-4 flex flex-wrap items-center justify-end gap-3">
                <x-button type="button" variant="secondary" icon="lucide:copy" :data-copy-recovery-codes="implode(PHP_EOL, $codes)"><span data-copy-label>Copy codes</span></x-button>
                <x-button :href="route('account.two-factor.continue')" icon="lucide:check" iconRight="lucide:arrow-right">I've saved them</x-button>
            </div>
        </x-card>
    </div>

    <script>
        document.querySelector('[data-copy-recovery-codes]')?.addEventListener('click', (event) => {
            const button = event.currentTarget;
            navigator.clipboard?.writeText(button.dataset.copyRecoveryCodes).then(() => {
                button.querySelector('[data-copy-label]').textContent = 'Copied';
            });
        });
    </script>
</x-app-layout>
