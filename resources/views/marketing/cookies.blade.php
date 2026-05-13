@php
    $legal = config('lifna.legal');
@endphp

<x-marketing-shell title="Cookie Policy" :lastUpdated="$legal['privacy_version']">
    <p>
        This Cookie Policy explains how Lifna uses cookies and similar technologies on lifna.io and app.lifna.io.
    </p>

    <h2>Current position</h2>
    <p>
        Lifna currently uses essential cookies only. These cookies keep users signed in, protect forms from cross-site request forgery, and support the
        optional "remember me" login feature. We do not currently use advertising cookies, behavioural tracking cookies, or analytics cookies.
    </p>

    <div class="not-prose overflow-x-auto rounded-xl border border-slate-200">
        <table class="min-w-full divide-y divide-slate-100 text-sm">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-4 py-3 text-left font-semibold text-slate-700">Cookie</th>
                    <th class="px-4 py-3 text-left font-semibold text-slate-700">Purpose</th>
                    <th class="px-4 py-3 text-left font-semibold text-slate-700">Duration</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <tr>
                    <td class="px-4 py-3 font-mono text-slate-700">lifna_session</td>
                    <td class="px-4 py-3 text-slate-600">Encrypted session cookie used to keep you signed in and secure app requests.</td>
                    <td class="px-4 py-3 text-slate-600">Session or configured session lifetime.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 font-mono text-slate-700">XSRF-TOKEN</td>
                    <td class="px-4 py-3 text-slate-600">CSRF protection cookie used to verify form submissions came from Lifna pages.</td>
                    <td class="px-4 py-3 text-slate-600">Session or configured session lifetime.</td>
                </tr>
                <tr>
                    <td class="px-4 py-3 font-mono text-slate-700">remember_web_*</td>
                    <td class="px-4 py-3 text-slate-600">Optional persistent login cookie if you choose "Remember me".</td>
                    <td class="px-4 py-3 text-slate-600">Until expiry, logout, or browser removal.</td>
                </tr>
            </tbody>
        </table>
    </div>

    <h2>Consent</h2>
    <p>
        Essential cookies do not require opt-in consent because they are needed to provide the app you request. If Lifna later adds analytics, advertising,
        or other non-essential cookies, we will update this policy and add an appropriate consent control before setting them.
    </p>

    <h2>External resources</h2>
    <p>
        Public pages and app pages may load fonts, icons, or scripts from third-party CDNs while Lifna is in early access. Those providers may receive request
        metadata such as IP address and user agent. We keep this under review and will update this policy if those resources change.
    </p>

    <h2>Managing cookies</h2>
    <p>
        You can block or delete cookies in your browser settings. If you block essential cookies, the Lifna app may not sign in or submit forms correctly.
    </p>

    <h2>Contact</h2>
    <p>
        Questions can be sent to <a href="mailto:{{ $legal['privacy_email'] }}">{{ $legal['privacy_email'] }}</a>.
    </p>
</x-marketing-shell>
