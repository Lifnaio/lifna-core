@props([
    'id',
    'title' => 'Are you sure?',
    'message' => 'This action cannot be undone.',
    'confirmLabel' => 'Confirm',
    'confirmTone' => 'danger', // danger | warning | primary
    'cancelLabel' => 'Cancel',
    'action', // form action URL
    'method' => 'POST',
])
@php
    $btnTone = match ($confirmTone) {
        'warning' => 'bg-amber-600 hover:bg-amber-700',
        'primary' => 'bg-purple-700 hover:bg-purple-800',
        default => 'bg-red-600 hover:bg-red-700',
    };
@endphp
<div id="{{ $id }}" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm flex items-center justify-center p-4" role="dialog"
    aria-modal="true" aria-labelledby="{{ $id }}-title" data-confirm-backdrop>
    <div class="bg-white rounded-2xl shadow-2xl max-w-md w-full">
        <div class="p-6">
            <div class="flex items-start gap-3">
                @if ($confirmTone === 'danger')
                    <div class="w-10 h-10 rounded-full bg-red-100 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:alert-triangle" class="text-red-600 text-xl"></iconify-icon>
                    </div>
                @elseif($confirmTone === 'warning')
                    <div class="w-10 h-10 rounded-full bg-amber-100 flex items-center justify-center flex-shrink-0">
                        <iconify-icon icon="lucide:alert-circle" class="text-amber-600 text-xl"></iconify-icon>
                    </div>
                @endif
                <div>
                    <h3 id="{{ $id }}-title" class="text-base font-semibold text-slate-900">{{ $title }}</h3>
                    <p class="text-sm text-slate-600 mt-1">{{ $message }}</p>
                    @isset($extra)
                        <div class="mt-3">{{ $extra }}</div>
                    @endisset
                </div>
            </div>
        </div>
        <div class="px-6 py-4 bg-slate-50 rounded-b-2xl flex justify-end gap-2">
            <button type="button" data-confirm-cancel="{{ $id }}" class="px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-200 rounded-lg">
                {{ $cancelLabel }}
            </button>
            <form method="POST" action="{{ $action }}" class="inline">
                @csrf
                @if (strtoupper($method) !== 'POST')
                    @method($method)
                @endif
                {{ $form ?? '' }}
                <button type="submit" class="px-4 py-2 text-sm font-semibold text-white {{ $btnTone }} rounded-lg shadow-sm">
                    {{ $confirmLabel }}
                </button>
            </form>
        </div>
    </div>
</div>
@once
    <script>
        window.openConfirmModal = function(id) {
            const m = document.getElementById(id);
            if (!m) return;
            m.classList.remove('hidden');
            // Move focus to the cancel button so keyboard users land in the dialog.
            const cancelBtn = m.querySelector('[data-confirm-cancel]');
            if (cancelBtn) setTimeout(() => cancelBtn.focus(), 0);
        };
        document.addEventListener('click', function(e) {
            const cancelId = e.target.closest?.('[data-confirm-cancel]')?.dataset?.confirmCancel;
            if (cancelId) {
                document.getElementById(cancelId)?.classList.add('hidden');
                return;
            }
            // Click on the backdrop (the data-confirm-backdrop element itself, not its children) closes.
            if (e.target.matches?.('[data-confirm-backdrop]')) {
                e.target.classList.add('hidden');
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') document.querySelectorAll('[data-confirm-backdrop]:not(.hidden)').forEach(m => m.classList.add('hidden'));
        });
    </script>
@endonce
