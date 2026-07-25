@props([
    'log' => '', // raw log string
    'filename' => 'log.txt', // download filename
    'maxHeight' => 'max-h-96',
    'highlightFirstError' => true, // dim everything else, highlight first /error|fail|fatal/i match
    'showCopy' => true,
    'showDownload' => true,
    'showShare' => false,
    'emptyMessage' => 'No log output yet.',
])
@php
    $log = (string) $log;
    $isEmpty = trim($log) === '';
    $errorLine = null;
    if ($highlightFirstError && !$isEmpty) {
        foreach (preg_split('/\r?\n/', $log) as $i => $line) {
            if (preg_match('/\b(error|fail(ed|ure)?|fatal|panic)\b/i', $line)) {
                $errorLine = $i;
                break;
            }
        }
    }
    $id = 'codelog-' . substr(md5($log . $filename . uniqid()), 0, 8);
@endphp
<div {{ $attributes->merge(['class' => 'rounded-xl border border-slate-200 bg-slate-950 overflow-hidden']) }}>
    @if ($showCopy || $showDownload || $showShare)
        <div class="flex items-center justify-between gap-2 px-3 py-2 bg-slate-900 border-b border-slate-800">
            <div class="flex items-center gap-2 text-xs text-slate-400 font-mono">
                <iconify-icon icon="lucide:terminal" class="text-base"></iconify-icon>
                <span>{{ $filename }}</span>
            </div>
            <div class="flex items-center gap-1">
                @if ($showCopy)
                    <button type="button" data-codelog-copy="{{ $id }}"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs text-slate-300 hover:bg-slate-800 transition-colors"
                        aria-label="Copy log to clipboard">
                        <iconify-icon icon="lucide:copy" class="text-sm"></iconify-icon>
                        <span data-codelog-copy-label>Copy</span>
                    </button>
                @endif
                @if ($showDownload)
                    <button type="button" data-codelog-download="{{ $id }}" data-codelog-filename="{{ $filename }}"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs text-slate-300 hover:bg-slate-800 transition-colors"
                        aria-label="Download log">
                        <iconify-icon icon="lucide:download" class="text-sm"></iconify-icon>
                        Download
                    </button>
                @endif
                @if ($showShare)
                    <button type="button" data-codelog-share="{{ $id }}" data-codelog-filename="{{ $filename }}"
                        class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs text-slate-300 hover:bg-slate-800 transition-colors"
                        aria-label="Share log">
                        <iconify-icon icon="lucide:share-2" class="text-sm"></iconify-icon>
                        <span data-codelog-share-label>Share</span>
                    </button>
                @endif
            </div>
        </div>
    @endif
    <div class="{{ $maxHeight }} overflow-auto font-mono text-xs leading-relaxed text-slate-200 p-4">
        @if ($isEmpty)
            <p class="text-slate-500 italic">{{ $emptyMessage }}</p>
        @else
            <pre id="{{ $id }}" class="whitespace-pre-wrap break-all">
@foreach (preg_split('/\r?\n/', $log) as $i => $line)
<span class="block @if ($errorLine !== null && $i === $errorLine) bg-red-900/40 text-red-200 -mx-4 px-4 border-l-2 border-red-500 @endif">{{ $line ?: ' ' }}</span>
@endforeach
</pre>
        @endif
    </div>
</div>
@once
    <script>
        (function() {
            document.addEventListener('click', function(e) {
                const copyBtn = e.target.closest('[data-codelog-copy]');
                if (copyBtn) {
                    const target = document.getElementById(copyBtn.dataset.codelogCopy);
                    if (!target) return;
                    navigator.clipboard.writeText(target.innerText).then(() => {
                        const label = copyBtn.querySelector('[data-codelog-copy-label]');
                        if (label) {
                            const old = label.textContent;
                            label.textContent = 'Copied';
                            setTimeout(() => label.textContent = old, 1500);
                        }
                    });
                    return;
                }
                const dlBtn = e.target.closest('[data-codelog-download]');
                if (dlBtn) {
                    const target = document.getElementById(dlBtn.dataset.codelogDownload);
                    if (!target) return;
                    const blob = new Blob([target.innerText], {
                        type: 'text/plain'
                    });
                    const url = URL.createObjectURL(blob);
                    const a = document.createElement('a');
                    a.href = url;
                    a.download = dlBtn.dataset.codelogFilename || 'log.txt';
                    document.body.appendChild(a);
                    a.click();
                    a.remove();
                    URL.revokeObjectURL(url);
                    return;
                }
                const shareBtn = e.target.closest('[data-codelog-share]');
                if (shareBtn) {
                    const target = document.getElementById(shareBtn.dataset.codelogShare);
                    if (!target) return;

                    const filename = shareBtn.dataset.codelogFilename || 'log.txt';
                    const text = target.innerText;
                    const file = new File([text], filename, {
                        type: 'text/plain'
                    });
                    const label = shareBtn.querySelector('[data-codelog-share-label]');
                    const old = label?.textContent || 'Share';

                    if (navigator.canShare?.({
                            files: [file]
                        })) {
                        navigator.share({
                            title: filename,
                            files: [file],
                        });
                        return;
                    }

                    navigator.clipboard.writeText(text).then(() => {
                        if (!label) return;
                        label.textContent = 'Copied';
                        setTimeout(() => label.textContent = old, 1500);
                    });
                }
            });
        })
        ();
    </script>
@endonce
