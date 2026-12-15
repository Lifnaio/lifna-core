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
    repositories later. You can connect GitHub to an email account at any time from Account settings.</p>

<h2>Sign in</h2>
<p>Choose <strong>Continue with GitHub</strong>, or sign in with your email address and password. Forgotten your password? Choose <strong>Reset
        password</strong> on the sign-in page and Lifna emails you a link.</p>
<p>Passwords need at least 12 characters, with upper and lower case letters, a number and a symbol. Lifna also refuses passwords that have appeared in a known
    data breach, and asks you to choose a new one if your current password turns up in one.</p>

<h2>Account settings</h2>
<p>Open <a href="{{ route('account.show') }}">Account settings</a> from the menu at the bottom of the sidebar. There you can:</p>
<ul>
    <li>Change your name and email address, and your password.</li>
    <li>Connect or disconnect GitHub.</li>
    <li>See the computers signed in to the <a href="{{ route('support.help.show', 'cli') }}">command-line tool</a> and sign them out.</li>
    <li>See and disconnect <a href="{{ route('support.help.show', 'ai-assistants') }}">AI assistants</a>.</li>
</ul>

<h2>Your data</h2>
<p>Your data is hosted in the EU. Under <strong>Your data rights</strong> you can request a copy of your personal data, which opens a support ticket for the
    team to handle.</p>
<p>To close your account, type <code>DELETE MY ACCOUNT</code> under <strong>Delete account</strong> and choose <strong>Request account deletion</strong>. You're
    signed out straight away, and your account is deleted after a 30-day retention period.</p>
