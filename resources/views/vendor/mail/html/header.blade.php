@props(['url'])
<tr>
    <td class="header">
        <a href="{{ $url }}" class="header-link" target="_blank" rel="noopener">
            <span class="brand-mark" aria-hidden="true">
                <span class="brand-eye brand-eye-left"></span>
                <span class="brand-dot"></span>
                <span class="brand-eye brand-eye-right"></span>
            </span>
            <span class="brand-wordmark">{{ config('app.name', 'Lifna') }}</span>
        </a>
    </td>
</tr>
