<x-app-layout title="Delete Site (Admin)">
    <x-page-header :title="'Delete ' . $site->name" subtitle="Confirm site deletion before hosted environments are torn down.">
        <x-slot:actions>
            <x-button :href="route('admin.sites')" variant="ghost" size="sm" icon="lucide:arrow-left">Back to sites</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-5 lg:grid-cols-3">
        <x-card class="lg:col-span-2" title="Deletion confirmation" tone="danger"
            subtitle="This action deletes the site record and all provisioned tenant infrastructure for its environments.">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs text-fg-muted">Site</dt>
                    <dd class="mt-1 font-medium text-fg">{{ $site->name }}</dd>
                    <dd class="font-mono text-fg-muted">{{ $site->slug }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Owner</dt>
                    <dd class="mt-1 font-medium text-fg">{{ $site->user->name ?? 'No owner' }}</dd>
                    <dd class="text-fg-muted">{{ $site->user->email ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs text-fg-muted">Status</dt>
                    <dd class="mt-1"><x-badge tone="neutral">{{ str_replace('_', ' ', $site->status) }}</x-badge></dd>
                </div>
                @unless ($site->isBillingExempt())
                    <div>
                        <dt class="text-xs text-fg-muted">Billing</dt>
                        <dd class="mt-1"><x-badge tone="neutral">{{ str_replace('_', ' ', $site->billing_status) }}</x-badge></dd>
                    </div>
                @endunless
            </dl>

            @if ($site->environments_count > 0)
                <x-lifna::alert tone="danger" class="mt-5">
                    <p class="font-medium">This site has {{ $site->environments_count }} environment{{ $site->environments_count === 1 ? '' : 's' }}.</p>
                    <p>Confirming deletion will tear down the hosted containers and remove the site.</p>
                </x-lifna::alert>
            @endif

            <form method="POST" action="{{ route('admin.sites.destroy', $site) }}" class="mt-6 space-y-4">
                @csrf
                @method('DELETE')

                <div>
                    <label for="reason" class="text-sm font-medium text-fg">Reason</label>
                    <x-lifna::textarea id="reason" name="reason" rows="3" class="mt-1">{{ old('reason') }}</x-lifna::textarea>
                    @error('reason')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>

                @if ($site->environments_count > 0)
                    <x-lifna::checkbox name="delete_environments" value="1" required :checked="(bool) old('delete_environments')"
                        label="I understand this will delete the site and tear down all hosted environments." />
                    @error('delete_environments')
                        <p class="text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                @endif

                <div>
                    <label for="confirm" class="text-sm font-medium text-fg">Type DELETE SITE</label>
                    <x-lifna::input id="confirm" name="confirm" type="text" value="{{ old('confirm') }}" required class="mt-1" />
                    @error('confirm')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <x-button :href="route('admin.sites')" variant="ghost" icon="lucide:x">Cancel</x-button>
                    <x-button variant="danger" icon="lucide:trash-2">Delete site</x-button>
                </div>
            </form>
        </x-card>

        <x-card title="Environments affected" padding="p-0">
            @if ($site->environments->isEmpty())
                <x-empty-state icon="lucide:check-circle-2" title="No environments found" />
            @else
                <ul class="divide-y divide-line">
                    @foreach ($site->environments as $environment)
                        <li class="px-5 py-3">
                            <p class="text-sm font-semibold text-fg">{{ $environment->name }}</p>
                            <p class="font-mono text-xs text-fg-muted">{{ $environment->slug }}</p>
                            <p class="mt-1 text-xs text-fg-muted">{{ str_replace('_', ' ', $environment->status) }}</p>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-card>
    </div>
</x-app-layout>
