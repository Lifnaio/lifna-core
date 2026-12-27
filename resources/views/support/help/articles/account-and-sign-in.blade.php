<p>You can create a Lifna account with your email address or with GitHub.</p>

<h2>Sign up with your email address</h2>
<ol>
    <li>Go to the <a href="{{ route('register') }}">sign-up page</a>. Enter your name and email address, accept the terms, and choose <strong>Email me a sign-up
            link</strong>.</li>
    <li>Open the link in the email within an hour. Nothing there? Check your spam folder, or ask for a new link.</li>
    <li>Choose who the account is for:
        <ul>
            <li><strong>Just me</strong>: an individual account.</li>
            <li><strong>A business</strong>: enter your business or team name and Lifna creates a <a href="{{ route('support.help.show', 'teams') }}">team</a>
                with that name, ready for you to invite people.</li>
        </ul>
    </li>
    <li>Choose a password and <strong>Create account</strong>. You land on your dashboard, ready to <a
            href="{{ route('support.help.show', 'create-a-site') }}">create your first site</a>.</li>
</ol>

<h2>Sign up with GitHub</h2>
<p>Choose <strong>Continue with GitHub</strong> on the sign-up page and approve Lifna. Lifna uses the verified email address on your GitHub account. If an
    account already uses that address, GitHub is linked to it rather than creating a new one. Signing up with GitHub also makes it quicker to import
    repositories later. You can connect GitHub to an email account at any time under <strong>Account</strong>, <strong>Connected apps</strong>.</p>

<h2>Sign in</h2>
<p>Choose <strong>Continue with GitHub</strong>, or sign in with your email address and password. Forgotten your password? Choose <strong>Reset
        password</strong> on the sign-in page and Lifna emails you a link.</p>
<h2>Two-factor authentication</h2>
<p>Everyone signs in with a second step, a 6-digit code from an authenticator app on your phone, such as Google Authenticator, 1Password or Authy.</p>
<ol>
    <li>Lifna asks you to set it up the first time you sign in. Scan the QR code with the app and enter the code it shows.</li>
    <li>Save the recovery codes somewhere safe, such as a password manager. They are shown once, and each one works once if you lose your phone.</li>
</ol>
<p>To change phone or make <strong>New recovery codes</strong>, go to <strong>Account</strong>, <strong>Sign-in and security</strong>. Lost both your phone and
    your codes? <a href="{{ route('support.create') }}">Contact support</a>.</p>

<h2>Passwords</h2>
<p>Passwords need at least 12 characters, with upper and lower case letters, a number and a symbol. Lifna also refuses passwords that have appeared in a known
    data breach, and asks you to choose a new one if your current password turns up in one.</p>

<h2>Account settings</h2>
<p>Open <a href="{{ route('account.show') }}">Account settings</a> from the menu at the bottom of the sidebar. There you can:</p>
<ul>
    <li><strong>Profile</strong>: change your name and email address.</li>
    <li><strong>Sign-in and security</strong>: change your password, phone and recovery codes.</li>
    <li><strong>Notifications</strong>: choose what Lifna tells you about.</li>
    <li><strong>Connected apps</strong>: connect or disconnect GitHub. See the computers signed in to the <a
            href="{{ route('support.help.show', 'cli') }}">command-line tool</a> and sign them out. See and disconnect <a
            href="{{ route('support.help.show', 'ai-assistants') }}">AI assistants</a>.</li>
    <li><strong>Privacy and data</strong>: ask for a copy of your data, or delete your account.</li>
</ul>

<h2>Notifications</h2>
<p>Lifna can send push notifications to your phone or computer when something needs you: a site that stops responding, a failed deploy or backup, an urgent
    security update, a server problem, a usage limit, a certificate or a bill.</p>
<ol>
    <li>Open <strong>Account</strong>, <strong>Notifications</strong> on the device you want them on. On an iPhone, add Lifna to your Home Screen first and open
        it from there.</li>
    <li>Turn on notifications for this device and allow them when the browser asks.</li>
    <li>Pick the kinds you want. If other people can see your screen, turn off showing names.</li>
</ol>

<h2>Your data</h2>
<p>Your sites run in the region you chose for your server. The <a href="{{ route('privacy') }}">privacy policy</a> covers everything else. Under <strong>Privacy
        and data</strong> you can request a copy of your personal data, which opens a support ticket for the
    team to handle.</p>
<p>To close your account, type <code>DELETE MY ACCOUNT</code> under <strong>Privacy and data</strong>, <strong>Delete account</strong>. You're
    signed out straight away, and your account is deleted after a 30-day retention period.</p>
