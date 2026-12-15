<p>Drupal sends email for password resets, contact forms and notifications. Set up how your site sends it in the site's <strong>Settings</strong>, under
    <strong>Outgoing email</strong>.
</p>

<h2>Turn email on</h2>
<p>Tick <strong>Allow this site to send email</strong>. While it's off, Drupal's email is captured and not delivered, which keeps test environments from
    emailing real people.</p>

<h2>Choose how email is sent</h2>
<dl>
    <dt>Lifna relay</dt>
    <dd>The simplest option, with 5,000 emails a month included. Set the From address and From name.</dd>
    <dt>Custom SMTP</dt>
    <dd>Use your own provider. Enter the host, port (usually 587), username, password and encryption, plus the From address and name.</dd>
</dl>
<p>Choose <strong>Save email settings</strong>. Drupal needs to send through Symfony Mailer; the <a
        href="{{ route('docs.setting-up-a-site') }}#set-up-email-delivery">setup guide</a> explains how.</p>

<h2>Help email reach the inbox</h2>
<p>To send from your own domain, choose <strong>Set up Email DNS</strong>. Lifna shows the SPF, DKIM and DMARC records to add at your DNS provider. Add them,
    then choose <strong>Verify email</strong>.</p>
