@props(['url'])
<tr>
    <td class="header">
        <a href="{{ $url }}" class="header-link" target="_blank" rel="noopener">
            {{-- PNG at an absolute URL: Gmail and Outlook drop inline SVG and data: URIs. --}}
            <img src="{{ asset('images/lifna-icon-512.png') }}" class="brand-mark" width="34" height="34" alt="">
            <span class="brand-wordmark">{{ config('app.name', 'Lifna') }}</span>
        </a>
    </td>
</tr>
