{{-- Everyone's projects on this environment. You change your own; anyone who may change the site can cut one off. --}}
@if ($projects->isNotEmpty())
    <x-lifna::card title="Projects with access" :level="2" data-ddev-tokens>
        <p class="mb-3 text-xs text-fg-muted" data-access-rules>Only you can replace your projects or change what they can do.
            Anyone who can change this site can revoke any of them. A token is shown once and can’t be seen again.</p>
        <ul class="divide-y divide-line">
            @foreach ($projects as $token)
                @php
                    $state = $token->connectionState();
                    $mine = $token->user_id === auth()->id();
                @endphp
                <li class="py-3 first:pt-0 last:pb-0" data-token-row="{{ $token->id }}" data-state="{{ $state->value }}">
                    <div class="flex items-start justify-between gap-2">
                        <p class="min-w-0 break-words text-sm font-medium text-fg">{{ $token->name }}</p>
                        <x-lifna::badge :tone="$state->tone()">{{ $state->label() }}</x-lifna::badge>
                    </div>
                    <p class="mt-0.5 text-xs text-fg-muted">{{ $mine ? 'You' : $token->user?->name ?? 'Former member' }} ·
                        {{ implode(', ', $connections->permissions($token)) }}</p>
                    <p class="text-xs text-fg-muted">Made {{ $token->created_at->format('j M Y') }} ·
                        {{ $token->last_used_at ? 'used ' . $token->last_used_at->diffForHumans() : 'never used' }}</p>
                    @if ($token->revoked_at)
                        <p class="text-xs text-fg-muted">Revoked {{ $token->revoked_at->format('j M Y') }}</p>
                    @elseif ($token->expires_at)
                        <p class="text-xs text-fg-muted">{{ $state->isUsable() ? 'Expires' : 'Expired' }} {{ $token->expires_at->format('j M Y') }}</p>
                    @endif
                    <div class="mt-2 flex flex-wrap items-center gap-1">
                        @if ($mine && $state->isUsable())
                            <x-lifna::button size="sm" variant="secondary" type="button" data-lifna-open="permissions-{{ $token->id }}"
                                aria-label="Change what {{ $token->name }} can do">Permissions</x-lifna::button>
                        @endif
                        @if ($mine && $token->environment_id)
                            <form method="POST" action="{{ route('sites.local-access-tokens.replace', [$site->slug, $token]) }}"
                                data-confirm="The old token stops working straight away. Connect the project again with the new one."
                                data-confirm-title="Replace this token?" data-confirm-label="Replace">
                                @csrf
                                <x-lifna::button size="sm" variant="ghost" aria-label="Replace the token of {{ $token->name }}">Replace</x-lifna::button>
                            </form>
                        @endif
                        @if ($state->isUsable())
                            <form method="POST" action="{{ route('sites.local-access-tokens.destroy', [$site->slug, $token]) }}"
                                data-confirm="The DDEV project using this token stops working straight away." data-confirm-title="Revoke this token?"
                                data-confirm-label="Revoke">
                                @csrf @method('DELETE')
                                <x-lifna::button size="sm" variant="ghost" aria-label="Revoke {{ $token->name }}">Revoke</x-lifna::button>
                            </form>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </x-lifna::card>
    @foreach ($projects as $token)
        @if ($token->user_id === auth()->id() && $token->connectionState()->isUsable())
            <x-lifna::dialog :id="'permissions-' . $token->id" :title="'What ' . $token->name . ' can do'">
                <form method="POST" action="{{ route('sites.local-access-tokens.update', [$site->slug, $token]) }}" class="space-y-4" data-ability-form>
                    @csrf @method('PATCH')
                    <p class="text-sm text-fg-muted">On {{ $site->name }}, {{ $environmentName }}. The project keeps its token. It can always pull.</p>
                    <div>
                        @include('sites.data.ability-fields', ['granted' => $token->abilities ?? [], 'prefix' => 'token-' . $token->id])
                    </div>
                    <x-lifna::button>Save permissions</x-lifna::button>
                </form>
            </x-lifna::dialog>
        @endif
    @endforeach
@endif
