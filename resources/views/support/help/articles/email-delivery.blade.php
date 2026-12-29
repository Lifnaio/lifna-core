<p>Drupal sends email for password resets, contact forms and notifications. Set up how your site sends it in the site's <strong>Settings</strong>, under
    <strong>Integrations</strong>.
</p>

<h2>Turn email on</h2>
<p>Turn on <strong>Allow this site to send email</strong>. While it's off, Drupal's email is captured and not delivered, which keeps test environments from
    emailing real people.</p>

<h2>Choose how email is sent</h2>
<dl>
    <dt>Lifna</dt>
    <dd>The simplest option, with 5,000 emails a month included. Set the From address and From name.</dd>
    <dt>My own SMTP server</dt>
    <dd>Use your own provider. Enter the host, port (usually 587), username, password and encryption, plus the From address and name.</dd>
</dl>
<p>Choose <strong>Save email settings</strong>. Drupal needs to send through Symfony Mailer; the <a
        href="{{ route('docs.setting-up-a-site') }}#set-up-email-delivery">setup guide</a> explains how.</p>

<h2>Help email reach the inbox</h2>
<p>To send from your own domain, add it under <strong>Sending domain</strong>. A name kept for email, such as <code>notifications.example.com</code>, avoids
    clashing with your office email. Lifna shows the DNS records to add at your DNS provider. Add them, then
    choose <strong>Verify records</strong>. Lifna also checks again every 10 minutes.</p>

<h2>If email doesn't arrive</h2>
<ul>
    <li>Look in the spam folder first.</li>
    <li>Check that email is turned on and the sending domain shows as verified.</li>
    <li>Check that the From address uses the domain you verified.</li>
    <li>Open <strong>Monitoring</strong>, <strong>Logs</strong> and look for mail errors from Drupal.</li>
</ul>
