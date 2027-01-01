@php
    $legal = config('lifna.legal');
    $plans = app(\App\Services\Billing\PlanCatalogue::class);
    $commitments = app(\App\Services\Legal\ServiceCommitments::class);
    $noticeDays = config('lifna.legal.terms_notice_days');
@endphp

<x-marketing-shell title="Terms of Service" :lastUpdated="$legal['terms_version']">
    <p>
        These terms are the agreement between you and {{ $legal['company_name'] }}, trading as {{ $legal['trading_name'] }} (“Lifna”, “we”), for Lifna Cloud.
        The <a href="{{ route('dpa') }}">Data Processing Agreement</a> is part of them. The <a href="{{ route('privacy') }}">Privacy Policy</a> explains how we
        use personal data.
    </p>

    <h2 id="agreement">1. Agreeing to these terms</h2>
    <ul>
        <li>You agree by ticking the box when you create an account, when you choose a plan, or when we ask you to agree to a new version.</li>
        <li>We record which version you agreed to and when. Your account page shows it.</li>
        <li>If you agree for a business, you confirm that you are allowed to do so. “You” then means that business.</li>
        <li>The plan’s owner is responsible for what the people in their team do in Lifna.</li>
    </ul>

    <h2 id="service">2. What Lifna provides</h2>
    <p>
        Lifna creates servers and sets them up for Drupal. It then builds, deploys, backs up and checks the Drupal sites on them. The server is in our account
        with the hosting provider and runs only your sites. Your code, database and files are yours. Pages in Lifna say when a feature is still in development,
        and those features can change.
    </p>

    <h2 id="responsibilities">3. What we do and what you do</h2>
    <p>Each of us is responsible for what is listed under our name.</p>
    <ul class="not-prose divide-y divide-line rounded-card border border-line text-sm sm:hidden">
        @foreach ($commitments->responsibilities() as $row)
            <li class="p-4">
                <p class="font-semibold text-fg">{{ $row['area'] }}</p>
                <dl class="mt-2 space-y-2">
                    @foreach (['Lifna' => $row['lifna'], 'You' => $row['you']] as $who => $does)
                        <div>
                            <dt class="font-medium text-fg">{{ $who }}</dt>
                            <dd class="text-fg-muted">{{ $does }}</dd>
                        </div>
                    @endforeach
                </dl>
            </li>
        @endforeach
    </ul>
    <div class="not-prose hidden rounded-card border border-line sm:block">
        <table class="w-full text-left text-sm">
            <thead class="bg-subtle text-fg">
                <tr>
                    <th scope="col" class="px-4 py-3 font-semibold">Area</th>
                    <th scope="col" class="px-4 py-3 font-semibold">Lifna</th>
                    <th scope="col" class="px-4 py-3 font-semibold">You</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line">
                @foreach ($commitments->responsibilities() as $row)
                    <tr class="align-top">
                        <th scope="row" class="px-4 py-3 font-medium text-fg">{{ $row['area'] }}</th>
                        <td class="px-4 py-3 text-fg-muted">{{ $row['lifna'] }}</td>
                        <td class="px-4 py-3 text-fg-muted">{{ $row['you'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <p>The hosting provider runs the hardware, network and data centre. We are not responsible for the provider’s own failures, but we will tell you what we
        know
        and help you get your sites running again.</p>

    <h2 id="service-levels">4. Service levels</h2>
    <p>Working days and support hours are as set out below. Reply times are targets. We do not pay credits if we miss one, and this does not affect any rights
        you
        have by law.</p>
    <dl>
        @foreach ($commitments->serviceLevels() as $level)
            <dt>{{ $level['title'] }}</dt>
            <dd>{{ $level['promise'] }} {{ $level['detail'] }}</dd>
        @endforeach
    </dl>

    <h2 id="account">5. Your account</h2>
    <ul>
        <li>Give us accurate account and billing details, and keep them up to date.</li>
        <li>Keep passwords, API keys, SSH keys and environment secrets safe, and remove people who no longer need access.</li>
        <li>Tell us about a suspected security problem straight away at
            <a href="mailto:{{ $legal['security_email'] }}">{{ $legal['security_email'] }}</a>.
        </li>
    </ul>

    <h2 id="acceptable-use">6. What you must not host or do</h2>
    <p>
        Do not use Lifna for anything illegal, abusive or infringing, for malware or spam, or to attack or disrupt other systems. Do not try to get around the
        limits or security of the service, or to reach another customer’s data.
    </p>

    <h2 id="paying">7. Paying for Lifna</h2>
    <ul>
        <li>There are two charges: the Lifna plan, sized by how many servers you have, and the servers themselves. You see both prices before you agree to them.
        </li>
        <li>The plan is paid in advance. It renews until you cancel, and then runs to the end of the time you have paid for.</li>
        <li>A server is charged from the day it is created until you delete it, on a separate monthly invoice. This includes any free trial of the plan, and
            continues after a plan is cancelled.</li>
        <li>The server price follows what the provider charges us, so it can change when theirs does.</li>
        <li>If a plan payment fails, we email you. After {{ $plans->graceDays() }} days you cannot add servers, sites or environments, and pushes stop
            deploying by
            themselves. Your sites keep running.</li>
        <li>Sites on the earlier per-site plan keep their price of £{{ number_format(config('lifna.base_price_pence') / 100, 2) }} a month for each live site,
            unless we agreed another. If a payment for one fails, deploys pause after 7 days and the site is suspended after 14.</li>
        <li>Stripe handles card payments. We do not store full card numbers.</li>
    </ul>

    <h2 id="data">8. Personal data</h2>
    <p>
        We are normally the controller for your account and billing data. For personal data inside your sites you are normally the controller, and we are the
        processor acting on your instructions. The Data Processing Agreement sets out how.
    </p>

    <h2 id="suspension">9. When we can suspend or restrict the service</h2>
    <p>
        We can restrict or suspend a site or account when it is needed to stop a security threat, abuse, unlawful use or harm to others, or for the unpaid
        charges described above. We do only what is needed, tell you why as soon as we can, and lift it once the problem is fixed.
    </p>

    <h2 id="ending">10. Ending the agreement</h2>
    <ul>
        <li>You can cancel your plan, delete a server or site, or close your account from Lifna at any time.</li>
        <li>Export what you need first. Deleting a site or server deletes what is on it.</li>
        <li>We can end the agreement if you seriously break these terms and, where it can be put right, do not do so after we ask.</li>
        <li>If we stop offering Lifna, we will give you at least {{ $noticeDays }} days’ notice by email so that you can move your sites.</li>
        <li>The Privacy Policy and the Data Processing Agreement say what happens to your data afterwards.</li>
    </ul>

    <h2 id="liability">11. Liability</h2>
    <p>
        We provide Lifna with reasonable care and skill. As far as the law allows, we are not responsible for indirect loss, loss of profit, loss caused by your
        code, content or settings, or loss caused by services outside our reasonable control. Nothing in these terms limits liability that cannot lawfully be
        limited, or takes away rights that the law gives you.
    </p>

    <h2 id="changes">12. Changes to these terms</h2>
    <p>
        When we change these terms in a way that affects you, we email you at least {{ $noticeDays }} days before the new version applies and ask you to
        agree to
        it. If you have not agreed by then, your sites keep running and you can still export your data, cancel and close your account. You need to agree before
        you
        make other changes in Lifna. Until you agree to a new version, the version you last agreed to applies.
    </p>

    <h2 id="law">13. Governing law</h2>
    <p>These terms are governed by the laws of {{ $legal['jurisdiction'] }}, unless a mandatory local law gives you additional rights.</p>

    <h2 id="contact">14. Contact</h2>
    <p>Send questions about these terms to <a href="mailto:{{ $legal['support_email'] }}">{{ $legal['support_email'] }}</a>.</p>
    @if (filled($legal['company_number']))
        <p>
            {{ $legal['company_name'] }} is registered in {{ $legal['jurisdiction'] }}, company number {{ $legal['company_number'] }}. Registered office:
            {{ $legal['registered_address'] }}.
        </p>
    @endif
</x-marketing-shell>
