{{-- Operators only: SiteController passes $podHosting to admins and null to everyone else. --}}
<x-card title="Hosting" subtitle="Admin only. Which server each environment runs on." data-pod-hosting>
    <ul class="-mx-5 divide-y divide-slate-100 border-t border-slate-100">
        @foreach ($podHosting as $row)
            @php
                $env = $row['environment'];
                $server = $row['server'];
                $onPod = $server && !$server->isLocal();
            @endphp
            <li class="px-5 py-3" data-pod-hosting-env="{{ $env->slug }}">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-slate-900">{{ $env->name }}</p>
                        @if ($onPod)
                            <a href="{{ route('admin.servers') }}#server-{{ $server->slug }}"
                                class="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-purple-700 hover:text-purple-900">
                                <iconify-icon icon="lucide:server"></iconify-icon>
                                {{ $server->name }}
                                @if ($server->public_ipv4)
                                    <span class="font-mono text-slate-400">{{ $server->public_ipv4 }}</span>
                                @endif
                            </a>
                        @else
                            <p class="mt-0.5 inline-flex items-center gap-1 text-xs text-slate-500">
                                <iconify-icon icon="lucide:server"></iconify-icon>
                                Control plane host
                            </p>
                        @endif
                    </div>
                    @if ($onPod)
                        <x-badge :tone="$server->statusTone()">{{ $server->statusLabel() }}</x-badge>
                    @endif
                </div>

                @if ($row['moving'])
                    <p class="mt-2 inline-flex items-center gap-1.5 text-xs text-slate-600">
                        <iconify-icon icon="lucide:loader-2" class="animate-spin"></iconify-icon>
                        Moving to another server…
                    </p>
                @elseif ($row['targets']->isNotEmpty())
                    <div class="mt-2">
                        <x-button type="button" variant="secondary" size="sm" icon="lucide:arrow-right-left"
                            onclick="openConfirmModal('move-env-{{ $env->id }}')">Move to…</x-button>
                    </div>
                    <x-confirm-modal id="move-env-{{ $env->id }}" title="Move {{ $env->name }} to another server?"
                        message="Lifna backs it up on {{ $server->name }}, restores the backup on the server you pick and switches DNS there. The site shows its maintenance page while the data is copied. If anything fails it stays on {{ $server->name }}."
                        confirmLabel="Move" confirmTone="warning" :action="route('admin.environments.move', $env)">
                        <x-slot:form>
                            <label for="move-env-{{ $env->id }}-server" class="sr-only">Server</label>
                            <select id="move-env-{{ $env->id }}-server" name="server_id" required
                                class="mr-2 rounded-lg border-slate-300 py-2 text-sm focus:border-purple-500 focus:ring-purple-500">
                                @foreach ($row['targets'] as $target)
                                    <option value="{{ $target->id }}">{{ $target->name }} · {{ $target->roleLabel() }}</option>
                                @endforeach
                            </select>
                        </x-slot:form>
                    </x-confirm-modal>
                @elseif ($row['refusal'])
                    <p class="mt-2 text-xs text-slate-500">Can't move: {{ $row['refusal'] }}</p>
                @endif
            </li>
        @endforeach
    </ul>
</x-card>
