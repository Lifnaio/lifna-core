{{-- Inner content shared by /backups page (full) and the env-show modal. --}}
<div class="space-y-4">
    <div class="flex items-start justify-between gap-4">
        <p class="text-sm text-gray-500">
            @if($env->isProduction())
            Automatically backed up daily at 02:00 UTC, plus manual on demand.
            @else
            Manual only. Production gets daily auto-backups.
            @endif
        </p>
        <form method="POST" action="{{ route('backups.store', [$site->slug, $env->slug]) }}">
            @csrf
            <button type="submit" class="px-4 py-2 bg-purple-600 text-white text-sm font-semibold rounded-lg hover:bg-purple-700 whitespace-nowrap">
                Back up now
            </button>
        </form>
    </div>

    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
        <table class="min-w-full divide-y divide-gray-200">
            <thead class="bg-gray-50">
                <tr>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">ID</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Type</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Status</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Size</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Expires</th>
                    <th class="px-4 py-2 text-left text-xs font-semibold text-gray-500 uppercase">Created</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                @forelse($backups as $backup)
                <tr class="hover:bg-gray-50">
                    <td class="px-4 py-2 text-sm text-gray-500">#{{ $backup->id }}</td>
                    <td class="px-4 py-2 text-sm text-gray-600">{{ ucfirst(str_replace('_', ' ', $backup->type)) }}</td>
                    <td class="px-4 py-2">
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            {{ $backup->status === 'complete' ? 'bg-green-100 text-green-800' : '' }}
                            {{ $backup->status === 'failed' ? 'bg-red-100 text-red-800' : '' }}
                            {{ $backup->status === 'running' ? 'bg-blue-100 text-blue-800' : '' }}
                            {{ !in_array($backup->status, ['complete','failed','running']) ? 'bg-gray-100 text-gray-800' : '' }}
                        ">{{ ucfirst($backup->status) }}</span>
                    </td>
                    <td class="px-4 py-2 text-sm text-gray-500">{{ $backup->size_formatted }}</td>
                    <td class="px-4 py-2 text-sm text-gray-500">{{ $backup->expires_at?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2 text-sm text-gray-500">{{ $backup->created_at->diffForHumans() }}</td>
                    <td class="px-4 py-2">
                        @if($backup->status === 'complete')
                        <div class="flex items-center gap-3">
                            <a href="{{ route('backups.download', [$site->slug, $backup->id, 'db']) }}" class="text-xs text-purple-600 hover:text-purple-800 font-medium">DB</a>
                            <a href="{{ route('backups.download', [$site->slug, $backup->id, 'files']) }}" class="text-xs text-purple-600 hover:text-purple-800 font-medium">Files</a>
                            <form method="POST" action="{{ route('backups.restore', [$site->slug, $backup->id]) }}"
                                  onsubmit="return confirm('Restore this backup? This will overwrite the target environment.')">
                                @csrf
                                <input type="hidden" name="target_environment_id" value="{{ $backup->environment_id }}">
                                <input type="hidden" name="confirmed" value="1">
                                <button type="submit" class="text-xs text-purple-600 hover:text-purple-800 font-medium">Restore</button>
                            </form>
                        </div>
                        @endif
                    </td>
                </tr>
                @empty
                <tr><td colspan="7" class="px-6 py-8 text-center text-sm text-gray-500">No backups yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $backups->links() }}
</div>
