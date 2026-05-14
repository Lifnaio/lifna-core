<tr>
    <td>
        <table class="footer" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
            <tr>
                <td class="content-cell" align="center">
                    <p>
                        {{ config('app.name', 'Lifna') }} keeps Drupal hosting calm: deploys, backups, updates, and live/test environments.
                    </p>
                    <p>
                        <a href="{{ config('app.url') }}">Open Lifna</a>
                        <span class="footer-separator">·</span>
                        <a href="{{ url('/support') }}">Support</a>
                        <span class="footer-separator">·</span>
                        <a href="{{ route('privacy') }}">Privacy</a>
                    </p>
                    <p>© {{ date('Y') }} {{ config('app.name', 'Lifna') }}.</p>
                </td>
            </tr>
        </table>
    </td>
</tr>
