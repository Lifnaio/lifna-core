<x-app-layout title="Delete Site (Admin)">
    <x-page-header :title="'Delete ' . $site->name" subtitle="Confirm site deletion before hosted environments are torn down." icon="lucide:trash-2">
        <x-slot:actions>
            <x-button :href="route('admin.sites')" variant="ghost" size="sm" icon="lucide:arrow-left">Back to sites</x-button>
        </x-slot:actions>
    </x-page-header>

    <div class="grid gap-5 lg:grid-cols-3">
        <x-card class="lg:col-span-2" title="Deletion confirmation" tone="danger"
            subtitle="This action deletes the site record and all provisioned tenant infrastructure for its environments.">
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Site</dt>
                    <dd class="mt-1 font-medium text-fg">{{ $site->name }}</dd>
                    <dd class="font-mono text-fg-muted">{{ $site->slug }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Owner</dt>
                    <dd class="mt-1 font-medium text-fg">{{ $site->user->name ?? 'No owner' }}</dd>
                    <dd class="text-fg-muted">{{ $site->user->email ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Status</dt>
                    <dd class="mt-1"><x-badge tone="neutral">{{ str_replace('_', ' ', $site->status) }}</x-badge></dd>
                </div>
                <div>
                    <dt class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Billing</dt>
                    <dd class="mt-1"><x-badge tone="neutral">{{ str_replace('_', ' ', $site->billing_status) }}</x-badge></dd>
                </div>
            </dl>

            @if ($site->environments_count > 0)
                <div class="mt-5 rounded-xl border border-danger-line bg-danger-soft p-4">
                    <div class="flex gap-3">
                        <iconify-icon icon="lucide:triangle-alert" class="mt-0.5 text-xl text-danger-fg"></iconify-icon>
                        <div>
                            <p class="text-sm font-semibold text-danger-fg">
                                This site has {{ $site->environments_count }} environment{{ $site->environments_count === 1 ? '' : 's' }}.
                            </p>
                            <p class="mt-1 text-sm text-danger-fg">
                                Confirming deletion will tear down the hosted containers and remove the site.
                            </p>
                        </div>
                    </div>
                </div>
            @endif

            <form method="POST" action="{{ route('admin.sites.destroy', $site) }}" class="mt-6 space-y-4">
                @csrf
                @method('DELETE')

                <div>
                    <label for="reason" class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Reason</label>
                    <textarea id="reason" name="reason" rows="3"
                        class="mt-1 block w-full rounded-lg border-line-control text-sm shadow-sm focus:border-danger focus:ring-danger">{{ old('reason') }}</textarea>
                    @error('reason')
                        <p class="mt-1 text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                </div>

                @if ($site->environments_count > 0)
                    <label class="flex gap-3 rounded-xl border border-danger-line bg-surface p-4 text-sm text-fg-muted">
                        <input type="checkbox" name="delete_environments" value="1" required
                            class="mt-1 rounded border-line-control text-danger-fg focus:ring-danger" @checked(old('delete_environments'))>
                        <span>I understand this will delete the site and tear down all hosted environments.</span>
                    </label>
                    @error('delete_environments')
                        <p class="text-sm text-danger-fg">{{ $message }}</p>
                    @enderror
                @endif

                <div>
                    <label for="confirm" class="text-xs font-semibold uppercase tracking-wider text-fg-muted">Type DELETE SITE</label>
                    <input id="confirm" name="confirm" type="text" value="{{ old('confirm') }}" required
                        class="mt-1 block w-full rounded-lg border-line-control text-sm shadow-sm focus:border-danger focus:ring-danger">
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
