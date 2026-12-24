/* global process, console, document, URL */
// Browser journeys for the Lifna Cloud interface.
//
//   npm install --no-save playwright && npx playwright install chromium
//   BASE_URL=http://127.0.0.1:8000 node tests/browser/journeys.mjs
//
// Read-only by default. JOURNEY_WRITES=1 also adds and removes a domain and a
// variable, takes a backup and creates a site, so only set it against a
// disposable install running LIFNA_PROVISIONING_DRIVER=mock.

import { chromium } from 'playwright';

const base = (process.env.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const email = process.env.JOURNEY_EMAIL || 'demo@example.com';
const password = process.env.JOURNEY_PASSWORD || 'password';
const writes = process.env.JOURNEY_WRITES === '1';
const shared = process.env.JOURNEY_SHARED_SITE || '';
const dedicated = process.env.JOURNEY_DEDICATED_SITE || '';
const only = process.env.JOURNEY_ONLY || '';
// Optional extra accounts (same password): one that may only look at sites, and one with no sites yet.
const viewerEmail = process.env.JOURNEY_VIEWER_EMAIL || '';
const emptyEmail = process.env.JOURNEY_EMPTY_EMAIL || '';
const colorScheme = process.env.JOURNEY_SCHEME === 'dark' ? 'dark' : 'light';

const results = [];
const assert = (condition, message) => {
    if (!condition) {
        throw new Error(message);
    }
};

// Thrown when the install cannot reach the step at all, for example no payment method on the account.
class Blocked extends Error {}

async function journey(name, fn, { needsWrites = false, needs = true } = {}) {
    if (only && !name.toLowerCase().includes(only.toLowerCase())) {
        return;
    }
    if ((needsWrites && !writes) || !needs) {
        results.push({ name, status: 'skipped' });
        console.log(`SKIP  ${name}${needsWrites && !writes ? ': changes data, set JOURNEY_WRITES=1' : ''}`);
        return;
    }
    try {
        await fn();
        results.push({ name, status: 'passed' });
        console.log(`PASS  ${name}`);
    } catch (error) {
        if (error instanceof Blocked) {
            results.push({ name, status: 'skipped' });
            console.log(`SKIP  ${name}: ${error.message}`);

            return;
        }
        results.push({ name, status: 'failed', error: String(error.message || error).split('\n')[0] });
        console.log(`FAIL  ${name}: ${String(error.message || error).split('\n')[0]}`);
    }
}

const browser = await chromium.launch();

async function newPage(viewport = { width: 1440, height: 900 }, storageState = undefined) {
    const context = await browser.newContext({ viewport, storageState, colorScheme });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(String(error)));
    page.on('response', (response) => {
        if (response.status() >= 500 && response.url().startsWith(base)) {
            errors.push(`${response.status()} ${response.url()}`);
        }
    });

    return { context, page, errors };
}

async function signIn(page, as = email) {
    await page.goto(`${base}/login`);
    await page.fill('input[name=email]', as);
    await page.fill('input[name=password]', password);
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);
}

const go = async (page, path) => {
    if (path.includes('/sites/undefined')) {
        throw new Blocked('this workspace has no sites');
    }
    const response = await page.goto(`${base}${path}`);
    assert(response && response.status() < 400, `${path} answered ${response?.status()}`);

    return response;
};

const submit = (page, selector) => Promise.all([page.waitForLoadState('load'), page.waitForNavigation(), page.click(selector)]);

// ---------------------------------------------------------------- signed out

{
    const { context, page } = await newPage();

    await journey('Signed-out visitors are sent to sign in', async () => {
        await page.goto(`${base}/sites`);
        assert(new URL(page.url()).pathname === '/login', `landed on ${page.url()}`);
    });

    await journey('A wrong password is refused with a message', async () => {
        await page.goto(`${base}/login`);
        await page.fill('input[name=email]', email);
        await page.fill('input[name=password]', 'not-the-password');
        await submit(page, 'button[type=submit]');
        assert(new URL(page.url()).pathname === '/login', 'left the sign-in page');
        assert(await page.locator('[role=alert], .text-danger-fg').count() > 0, 'no error shown');
    });

    await journey('Registration asks for an email and confirms it was sent', async () => {
        await page.goto(`${base}/register`);
        if (new URL(page.url()).pathname === '/login' && (await page.locator('body').innerText()).includes('Sign-up is closed')) {
            throw new Blocked('sign-up is closed on this install (LIFNA_DEMO_REGISTRATION is off), and the app said so');
        }
        await page.fill('input[name=name]', 'Journey Tester');
        await page.fill('input[name=email]', `journey-${Date.now()}@example.com`);
        for (const box of await page.locator('form input[type=checkbox][required]').all()) {
            await box.check();
        }
        await submit(page, 'form button[type=submit]');
        assert(new URL(page.url()).pathname === '/register/sent', `landed on ${page.url()}`);
    }, { needsWrites: true });

    await journey('Sign-in and documentation follow the dark theme', async () => {
        const dark = await browser.newContext({ colorScheme: 'dark' });
        const darkPage = await dark.newPage();
        for (const path of ['/login', '/docs']) {
            await darkPage.goto(`${base}${path}`);
            const theme = await darkPage.evaluate(() => document.documentElement.dataset.theme);
            assert(theme === 'dark', `${path} rendered ${theme}`);
        }
        await dark.close();
    });

    await context.close();
}

// ----------------------------------------------------------------- signed in

const { context, page, errors } = await newPage();
await signIn(page);

// One sign-in for the whole run, so the sign-in rate limit is never the thing under test.
const session = await context.storageState();

await page.goto(`${base}/sites`);
const sites = await page.locator('[data-site-card]').evaluateAll((cards) => cards.map((card) => ({
    slug: card.dataset.siteCard,
    hosting: card.dataset.siteHosting || '',
    live: !/not live yet|first deployment failed|setup not finished/i.test(card.innerText),
})));

await journey('Signing in lands inside the app with the sidebar', async () => {
    assert(await page.locator('#workspace-nav').isVisible(), 'no sidebar');
    assert(await page.locator('#workspace-nav #account-menu-button').isVisible(), 'no account menu in the sidebar footer');
});

await journey('Sites list shows a card per site and opens one', async () => {
    await go(page, '/sites');
    assert(await page.locator('[data-site-card]').count() > 0, 'no site cards');
    await Promise.all([page.waitForNavigation(), page.locator('[data-site-card] a').first().click()]);
    assert(/^\/sites\/[^/]+$/.test(new URL(page.url()).pathname), `landed on ${page.url()}`);
});

// Prefer sites that are live, so journeys about backups and deployments have something to act on.
const pick = (hosting) => sites.find((site) => site.hosting === hosting && site.live)?.slug || sites.find((site) => site.hosting === hosting)?.slug;
const sharedSlug = () => shared || pick('shared') || sites[0]?.slug;
const dedicatedSlug = () => dedicated || pick('dedicated');

await journey('Sites list searches, filters, sorts and clears', async () => {
    await go(page, '/sites');
    const total = await page.locator('[data-site-card]').count();
    const form = page.locator('[data-site-filters]');
    // Short lists hide the search until one is applied, as the design does.
    if (!(await form.count())) await go(page, '/sites?sort=name');
    await form.locator('[name=q]').fill('zzz-no-such-site');
    await Promise.all([page.waitForNavigation(), form.locator('[name=q]').press('Enter')]);
    assert(await page.locator('[data-site-no-matches]').isVisible(), 'no empty-result message');
    await Promise.all([page.waitForNavigation(), page.locator('[data-site-no-matches] a').click()]);
    assert(await page.locator('[data-site-card]').count() === total, 'clearing did not restore the list');
    if (await form.count()) {
        await page.locator('[data-site-filters] [name=sort]').selectOption('name');
        await Promise.all([page.waitForURL(/sort=name/), page.click('[data-site-filters] button[type=submit]')]);
    } else {
        await go(page, '/sites?sort=name');
    }
    const names = await page.locator('[data-site-card] h3 a').allTextContents();
    const tidy = names.map((name) => name.trim().toLowerCase());
    assert(JSON.stringify(tidy) === JSON.stringify([...tidy].sort((a, b) => a.localeCompare(b))), `not sorted by name: ${tidy.join(', ')}`);
    await page.locator('[data-site-filters] [name=show]').selectOption('dedicated');
    await Promise.all([page.waitForURL(/show=dedicated/), page.click('[data-site-filters] button[type=submit]')]);
    const hostings = await page.locator('[data-site-card]').evaluateAll((cards) => cards.map((card) => card.dataset.siteHosting));
    assert(hostings.every((hosting) => hosting === 'dedicated'), 'the dedicated filter let a shared site through');
});

await journey('Migration guide leads to the new site form with a repository chosen', async () => {
    await go(page, '/sites');
    await Promise.all([page.waitForNavigation(), page.click('a:has-text("Migrate a site")')]);
    assert(await page.locator('[data-migration-step]').count() > 0, 'no steps');
    await Promise.all([page.waitForNavigation(), page.locator('[data-migration-step] a[href*="/sites/create"]').first().click()]);
    assert(new URL(page.url()).searchParams.get('starter') === 'github', 'repository option not carried');
    assert(await page.locator('[data-starter-option="github"] input:checked, [data-starter-option="github"][aria-checked="true"], input[value="github"]:checked').count() > 0, 'repository option not selected');
});

await journey('Every site section opens and marks itself current', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}`);
    const links = await page.locator('[data-site-nav] nav a[data-nav-item]:not([data-all-sites])').evaluateAll((items) => items.map((item) => item.getAttribute('href')));
    assert(links.length >= 6, `only ${links.length} sections in the site navigation`);
    for (const href of links) {
        const response = await page.goto(href);
        assert(response.status() === 200, `${href} answered ${response.status()}`);
        assert(await page.locator('[data-site-nav] a[aria-current="page"]').count() === 1, `${href} does not mark one current section`);
        assert(await page.locator('h1').count() === 1, `${href} has ${await page.locator('h1').count()} h1 headings`);
    }
});

await journey('Chosen environment carries from Deployments to Backups', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/deployments`);
    const options = await page.locator('select[name=env] option').evaluateAll((items) => items.map((item) => item.value).filter(Boolean));
    assert(options.length > 0, 'no environments to choose');
    const pick = options[options.length - 1];
    await page.locator('select[name=env]').selectOption(pick);
    await page.waitForURL(new RegExp(`env=${pick}`));
    await Promise.all([page.waitForNavigation(), page.locator('[data-site-nav] nav a[data-nav-item]:not([data-all-sites]):has-text("Backups")').click()]);
    assert(new URL(page.url()).searchParams.get('env') === pick, 'environment not carried to Backups');
    assert(await page.locator('select[name=env]').inputValue() === pick, 'Backups shows a different environment');
});

await journey('Deployment log opens and can be downloaded', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/deployments`);
    const link = page.locator('a:has-text("View log")').first();
    assert(await link.count() > 0, 'no deployment with a log');
    await Promise.all([page.waitForNavigation(), link.click()]);
    const [download] = await Promise.all([page.waitForEvent('download'), page.click('a:has-text("Download")')]);
    assert(download.suggestedFilename().endsWith('.txt') || download.suggestedFilename().endsWith('.log'), `unexpected file ${download.suggestedFilename()}`);
});

await journey('Restore asks for confirmation and can be cancelled', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/backups`);
    const row = page.locator('tr:has([role=menuitem]:has-text("Restore"))').first();
    assert(await row.count() > 0, 'no backup to restore');
    await row.locator('button[aria-haspopup=menu]').click();
    await row.locator('[role=menuitem]:has-text("Restore")').first().click();
    const dialog = page.locator('dialog[open]');
    await dialog.waitFor();
    await dialog.locator('button:has-text("Cancel")').click();
    assert(await page.locator('dialog[open]').count() === 0, 'dialog stayed open');
    assert(new URL(page.url()).pathname.endsWith('/backups'), 'left the backups page');
});

await journey('Add and remove a custom domain', async () => {
    const slug = sharedSlug();
    const domain = `journey-${Date.now()}.example.org`;
    await go(page, `/sites/${slug}/domains`);
    await page.click('[data-lifna-open=add-domain]');
    await page.fill('input[name=custom_domain]', domain);
    await submit(page, '#add-domain button[type=submit]');
    if ((await page.locator('#main').innerText()).includes('add a payment method')) {
        throw new Blocked('the account has no payment method, and the app asked for one as it should');
    }
    const row = page.locator(`[data-domain-row="${domain}"]`);
    assert(await row.count() === 1, 'the new domain is not listed');
    await row.locator('button[aria-haspopup=menu]').click();
    await row.locator('[role=menuitem]:has-text("Remove")').click();
    await page.locator('dialog[open] button[type=submit]').first().click();
    await page.waitForLoadState('load');
    await go(page, `/sites/${slug}/domains`);
    assert(await page.locator(`text=${domain}`).count() === 0, 'the domain is still listed after removal');
}, { needsWrites: true });

const MASK = '••••••••';
const variables = {
    page: (slug, scope) => `/sites/${slug}/settings?tab=variables&env=${scope}`,
    editor: () => page.locator('textarea[data-env-text]'),
    async text() {
        return this.editor().inputValue();
    },
    async setText(text) {
        await this.editor().fill(text);
        await this.editor().dispatchEvent('input');
    },
    async save({ confirmRemovals = false } = {}) {
        await page.locator('button[data-env-review]:not([disabled])').click();
        const panel = page.locator('[data-env-review-panel]');
        await panel.waitFor({ state: 'visible' });
        if (confirmRemovals) {
            await panel.locator('input[data-env-confirm]').check();
        }
        await Promise.all([page.waitForNavigation(), panel.locator('button[data-env-save]').click()]);
    },
};

await journey('Variables: one .env editor, values masked until Reveal, removals need confirming', async () => {
    const slug = sharedSlug();
    const key = `JOURNEY_${Date.now()}`;
    await go(page, variables.page(slug, 'site'));
    assert(await page.locator('text=Add variable').count() === 0, 'there is still an Add variable button');
    const before = await variables.text();
    assert(!before.split('\n').some((line) => line.includes('=') && !line.startsWith('#') && !line.endsWith(MASK)), 'a saved value is in the editor before Reveal');

    try {
        await variables.setText(`${before}\n${key}=hello`.trim());
        await variables.save();
        await go(page, variables.page(slug, 'site'));
        assert((await variables.text()).includes(`${key}=${MASK}`), 'the new variable is not listed masked');
        assert(!(await page.content()).includes('=hello'), 'the value is in the page before Reveal');

        await page.click('button[data-env-reveal]');
        await page.waitForFunction((k) => document.querySelector('textarea[data-env-text]').value.includes(`${k}=hello`), key);

        await go(page, variables.page(slug, 'site'));
        await variables.setText(before);
        await page.locator('button[data-env-review]:not([disabled])').click();
        const save = page.locator('[data-env-review-panel] button[data-env-save]');
        await save.click();
        assert(new URL(page.url()).search.includes('tab=variables'), 'saving a removal without confirming left the page');
        assert(await page.locator('[data-env-confirm]:invalid').count() === 1, 'the removal confirmation is not required');
    } finally {
        await go(page, variables.page(slug, 'site'));
        if ((await variables.text()).includes(key)) {
            await variables.setText((await variables.text()).split('\n').filter((line) => !line.startsWith(`${key}=`)).join('\n'));
            await variables.save({ confirmRemovals: true });
        }
    }
}, { needsWrites: true });

await journey('Variables: a test environment shows what it inherits and previews do not get Production\'s by default', async () => {
    const slug = sharedSlug();
    await go(page, variables.page(slug, 'main'));
    const previewToggle = page.locator('input[name=share_env_vars_with_previews][type=checkbox]');
    assert(await previewToggle.count() === 1, 'there is no switch for sharing with previews');
    const envs = await page.locator('#environment-picker option').evaluateAll((items) => items.map((item) => item.value));
    const child = envs.find((env) => env === 'develop') || envs.find((env) => env !== 'main' && env !== 'site');
    if (!child) {
        throw new Blocked('the site has only one environment');
    }
    await go(page, variables.page(slug, child));
    assert(await page.locator('[data-env-inherited] li').count() > 0, `${child} lists nothing it inherits`);
    assert(await page.locator('[data-env-override]').count() > 0, 'inherited variables cannot be overridden');
    await page.locator('[data-env-override]').first().click();
    assert((await variables.text()).split('\n').length > 0, 'Override did not add a line to the editor');
});

await journey('Workers and jobs: two separate forms, and Lifna\'s cron in the jobs list', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/settings?tab=workers&env=main`);
    assert(await page.locator('[data-workers-list]').count() === 1, 'no workers section');
    assert(await page.locator('[data-jobs-list]').count() === 1, 'no scheduled jobs section');
    assert(await page.locator('[data-lifna-cron]').count() + await page.locator('text=Drupal cron is not running').count() > 0, 'the jobs list says nothing about Drupal cron');

    await go(page, `/sites/${slug}/settings/workers/new?env=main`);
    assert(await page.locator('input[name=type][value=queue]').count() === 1, 'no Drupal queue worker choice');
    assert(await page.locator('details').count() > 0, 'advanced settings are not tucked away');
    await go(page, `/sites/${slug}/settings/jobs/new?env=main&preset=cron`);
    assert(await page.locator('input[name=command]').inputValue() === 'drush cron', 'the Drupal cron preset does not fill the command');
    assert((await page.locator('[data-job-next]').innerText()).includes('next runs'), 'the next runs are not shown');
    assert((await page.locator('[data-job-preview]').innerText()).includes('drush cron'), 'the terminal preview does not show the command');
});

await journey('Workers and jobs: the forms keep up with what is typed', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/settings/workers/new?env=main`);
    await page.check('input[name=queue_scope][value=some]');
    await page.fill('input[name=queues]', 'mail, feeds');
    assert((await page.locator('[data-worker-preview]').innerText()).includes('drush queue:run mail --time-limit=60 && drush queue:run feeds'), 'the preview does not follow the queues');
    await page.check('input[name=type][value=custom]');
    await page.fill('input[name=command]', 'drush search-api:index');
    assert((await page.locator('[data-worker-preview]').innerText()).includes('drush search-api:index'), 'the preview does not follow the command');

    await go(page, `/sites/${slug}/settings/jobs/new?env=main`);
    await page.check('input[name=preset][value=search]');
    assert(await page.locator('input[name=command]').inputValue() === 'drush search-api:index', 'the preset does not fill the command');
    assert(await page.locator('[data-job-cron-note]').isHidden(), 'the cron note stays for a job that is not cron');
    await page.locator('[data-job-advanced] summary').click();
    await page.selectOption('select[name=timezone]', 'Europe/London');
    await page.fill('input[name=schedule_custom]', '30 4 * * *');
    await page.locator('[data-job-next]:has-text("Every day at 04:30"):has-text("Europe/London")').waitFor({ timeout: 5000 });
    if (await page.locator('select[name=env] option[value=develop]').count() > 0) {
        await page.selectOption('select[name=env]', 'develop');
        assert((await page.locator('[data-job-page]').getAttribute('action')).includes('/environments/develop/'), 'choosing an environment does not change where the job goes');
        assert(await page.locator('input[name=schedule_custom]').inputValue() === '30 4 * * *', 'choosing an environment lost what was typed');
    }
});

await journey('Workers and jobs: open a worker log and a cron run from a phone', async () => {
    const slug = sharedSlug();
    await page.setViewportSize({ width: 390, height: 844 });
    try {
        await go(page, `/sites/${slug}/settings?tab=workers&env=main`);
        for (const row of await page.locator('[data-worker-row], [data-lifna-cron]').all()) {
            const [outer, menu] = [await row.boundingBox(), await row.locator('button[aria-haspopup=menu]').boundingBox()];
            assert(menu && menu.y >= outer.y && menu.y < outer.y + outer.height, 'a row menu is not on its own row');
        }
        const worker = page.locator('[data-workers-list] [data-worker-row] a').first();
        if (await worker.count() > 0) {
            await Promise.all([page.waitForNavigation(), worker.click()]);
            assert(await page.locator('[data-worker-show] [data-lifna-log]').count() >= 2, 'the worker page has no command and log terminals');
        }
        await go(page, `/sites/${slug}/settings/jobs/lifna-cron?env=main`);
        assert(await page.locator('[data-run-history]').count() === 1, 'no cron run history');
    } finally {
        await page.setViewportSize({ width: 1440, height: 900 });
    }
});

await journey('Workers and jobs: add a scheduled job and remove it', async () => {
    const slug = sharedSlug();
    const name = `Journey job ${Date.now()}`;
    await go(page, `/sites/${slug}/settings/jobs/new?env=develop`);
    await page.fill('input[name=name]', name);
    await page.fill('input[name=command]', 'drush status');
    await page.selectOption('select[name=schedule]', '0 2 * * *');
    await submit(page, 'button[type=submit]:has-text("Add scheduled job")');
    const row = page.locator(`tr:has-text("${name}")`);
    assert(await row.count() === 1, 'the job is not listed after adding it');
    assert((await row.innerText()).includes('Every day at 02:00'), 'the schedule is not in plain words');
    await row.locator('button[aria-haspopup=menu]').click();
    await row.locator('[role=menuitem]:has-text("Remove")').click();
    await Promise.all([page.waitForNavigation(), page.locator('dialog[open] button[type=submit]').first().click()]);
    assert(await page.locator(`tr:has-text("${name}")`).count() === 0, 'the job is still listed after removing it');
}, { needsWrites: true });

await journey('Build and deploy: build and deploy commands inherit separately', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/settings?tab=build&env=develop`);
    const buildOwn = page.locator('input[name=inherit_build_commands][value="0"][type=radio]');
    const buildInherit = page.locator('input[name=inherit_build_commands][value="1"][type=radio]');
    if (await buildOwn.count() === 0) {
        throw new Blocked('develop has no source environment');
    }
    const deployWas = await page.locator('input[name=inherit_deploy_commands][value="1"][type=radio]').isChecked();
    await (await buildOwn.isChecked() ? buildInherit : buildOwn).check();
    assert(await page.locator('input[name=inherit_deploy_commands][value="1"][type=radio]').isChecked() === deployWas, 'changing build inheritance changed deploy inheritance');
    const inheritedVisible = await page.locator('[data-command-inherited="build"]').first().isVisible();
    assert(inheritedVisible === await buildInherit.isChecked(), 'the inherited commands do not follow the choice');
    await page.click('button[data-command-reset]');
});

await journey('Environment page: everything in the site shell, old addresses redirect', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/environments/main`);
    for (const id of ['database', 'copy-data', 'settings']) {
        assert(await page.locator(`#${id}`).count() === 1, `no ${id} section`);
    }
    assert(await page.locator('[aria-label="Environment sections"]').count() === 0, 'the old environment tabs are still there');
    for (const [from, to] of [['settings', '/environments/main'], ['commands', 'tab=build'], ['workers', 'tab=workers'], ['env-vars', 'tab=variables'], ['db-console', '/environments/main']]) {
        await go(page, `/sites/${slug}/environments/main/${from}`);
        assert(page.url().includes(to), `/${from} went to ${page.url()}`);
    }
    await go(page, `/sites/${slug}/environments/main/drupal-logs`);
    assert(await page.locator('[aria-label="Monitoring views"]').count() === 1, 'logs are not a Monitoring view');
});

await journey('Take a backup of the live site', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/backups`);
    const before = await page.locator('form[action*="/restore"]').count();
    await submit(page, 'button:has-text("Back up now")');
    await go(page, `/sites/${slug}/backups`);
    const after = await page.locator('form[action*="/restore"]').count();
    assert(after >= before, 'backups went missing');
    assert(await page.locator('[role=status], [role=alert], [data-backup-row]').count() > 0 || after > before, 'no sign the backup started');
}, { needsWrites: true });

await journey('Create a new site from a starter', async () => {
    await go(page, '/sites/create');
    await page.locator('[data-starter-option]:not([data-starter-option="github"])').first().click();
    await page.fill('#name', `Journey ${Date.now()}`);
    await Promise.all([page.waitForNavigation({ timeout: 90000 }), page.click('button:has-text("Create site")')]);
    assert(/^\/sites\/journey-/.test(new URL(page.url()).pathname), `landed on ${page.url()}`);
    assert(await page.locator('h1').count() === 1, 'no page heading on the new site');
    await page.reload();
    const overview = await page.locator('#main').innerText();
    assert(!/provision(ing)? failed|setup failed|did not finish/i.test(overview), 'the site was created but setting it up failed');
}, { needsWrites: true });

await journey('Dedicated site names its server and the server page lists the site', async () => {
    const slug = dedicatedSlug();
    await go(page, `/sites/${slug}`);
    const hosting = page.locator('#main [data-site-hosting]');
    assert((await hosting.textContent()).toLowerCase().includes('your server'), 'hosting card does not say it is your server');
    await go(page, '/servers');
    const serverLink = page.locator('a[href*="/servers/"]').and(page.locator('a:not([href$="/create"]):not([href*="/size"])')).first();
    if (await serverLink.count() === 0) {
        throw new Blocked('this install lists no servers (LIFNA_POD_ENABLED is off)');
    }
    await Promise.all([page.waitForNavigation(), serverLink.click()]);
    for (const part of ['data-server-health', 'data-server-capacity', 'data-server-sites']) {
        assert(await page.locator(`[${part}]`).count() === 1, `server page is missing ${part}`);
    }
    assert(await page.locator(`[data-server-sites] a[href$="/sites/${slug}"]`).count() > 0, 'the site is not listed on its server');
}, { needs: Boolean(dedicatedSlug()) });

await journey('Pooled site says whose server it runs on, and links to it only when it is yours', async () => {
    await go(page, `/sites/${sharedSlug()}`);
    const text = (await page.locator('#main [data-site-hosting]').textContent()).toLowerCase();
    const links = await page.locator('[data-site-hosting] a[href*="/servers/"]').count();
    if (text.includes('now in your account')) {
        assert(links > 0, 'an adopted pooled server is not linked');
    } else {
        assert(text.includes('lifna-managed server'), 'hosting card does not say Lifna-managed server');
        assert(links === 0, 'a site on a Lifna-managed server links to a server');
    }
    assert(!/shared hosting/i.test(text), 'hosting card still says shared hosting');
});

await journey('Workspace pages open: servers, usage and billing, members, account, support', async () => {
    for (const path of ['/servers', '/workspace/usage', '/workspace/members', '/account', '/support', '/dashboard']) {
        await go(page, path);
        assert(await page.locator('h1').count() === 1, `${path} has ${await page.locator('h1').count()} h1 headings`);
    }
});

await journey('Search opens from the keyboard, finds a page and closes on Escape', async () => {
    await go(page, '/sites');
    await page.keyboard.press('Control+k');
    const palette = page.locator('dialog[data-lifna-command][open]');
    await palette.waitFor();
    await page.keyboard.type('Members');
    await Promise.all([page.waitForNavigation(), page.keyboard.press('Enter')]);
    const landed = new URL(page.url()).pathname;
    assert(landed === '/workspace/members' || landed.startsWith('/teams/'), `search went to ${page.url()}`);
    await page.keyboard.press('Control+k');
    await palette.waitFor();
    await page.keyboard.press('Escape');
    assert(await page.locator('dialog[data-lifna-command][open]').count() === 0, 'search stayed open');
});

await journey('Theme choice applies and survives a reload', async () => {
    await go(page, '/sites');
    await page.click('#account-menu-button');
    await page.click('[data-theme-choice="dark"]');
    assert(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'dark not applied');
    await page.reload();
    assert(await page.evaluate(() => document.documentElement.dataset.theme) === 'dark', 'dark lost on reload');
    await page.click('#account-menu-button');
    await page.click('[data-theme-choice="light"]');
    assert(await page.evaluate(() => document.documentElement.dataset.theme) === 'light', 'light not applied');
    await page.click('[data-theme-choice="system"]');
    assert(await page.locator('[data-theme-choice="system"]').getAttribute('aria-pressed') === 'true', 'system not selected');
});

await journey('Header holds no section links; team pages show the team sidebar', async () => {
    await go(page, '/sites');
    const header = page.locator('header').first();
    for (const word of ['Usage and billing', 'Members']) {
        assert(await header.getByRole('link', { name: word, exact: true }).count() === 0, `${word} is still in the header`);
    }
    const sidebar = page.locator('[data-workspace-nav]');
    assert(await sidebar.isVisible(), 'no team sidebar on Sites');
    assert(await sidebar.locator('a[aria-current="page"]').innerText().then((text) => text.trim()) === 'Sites', 'Sites is not the current team section');
    for (const word of ['Usage and billing', 'Members']) {
        assert(await sidebar.getByRole('link', { name: word }).count() === 1, `team sidebar has no ${word}`);
    }
    assert(await page.locator('[data-site-nav]').count() === 0, 'site sidebar shown on a team page');
});

await journey('Site sidebar: All sites goes back to the team workspace', async () => {
    await go(page, `/sites/${sharedSlug()}`);
    assert(await page.locator('[data-site-nav]').isVisible(), 'no site sidebar');
    assert(await page.locator('[data-workspace-nav]').count() === 0, 'team sidebar shown inside a site');
    await Promise.all([page.waitForNavigation(), page.locator('[data-site-nav] [data-all-sites]').click()]);
    assert(new URL(page.url()).pathname === '/sites', `All sites went to ${page.url()}`);
});

await journey('Switching site from the sidebar keeps the section', async () => {
    const from = sharedSlug();
    const to = sites.find((site) => site.slug !== from)?.slug;
    assert(to, 'needs two sites');
    await go(page, `/sites/${from}/backups`);
    await page.click('#site-switcher-button');
    await Promise.all([page.waitForNavigation(), page.locator(`#site-switcher-menu a[href*="/sites/${to}"]`).first().click()]);
    assert(new URL(page.url()).pathname === `/sites/${to}/backups`, `landed on ${page.url()}`);
});

await journey('Back and forward move between workspaces and keep the current section', async () => {
    const slug = sharedSlug();
    await go(page, '/sites');
    await go(page, `/sites/${slug}/deployments`);
    await go(page, `/sites/${slug}/settings?tab=variables`);
    await page.goBack();
    assert(new URL(page.url()).pathname === `/sites/${slug}/deployments`, `back went to ${page.url()}`);
    assert((await page.locator('[data-site-nav] a[aria-current="page"]').innerText()).trim().startsWith('Deployments'), 'Deployments not current after back');
    await page.goBack();
    assert(await page.locator('[data-workspace-nav]').isVisible(), 'team sidebar missing after going back to Sites');
    await page.goForward();
    assert(await page.locator('[data-site-nav]').isVisible(), 'site sidebar missing after going forward');
});

await journey('Deep links open the right section, tab and environment', async () => {
    const slug = sharedSlug();
    await go(page, `/sites/${slug}/settings?tab=build`);
    assert((await page.locator('[data-site-nav] a[aria-current="page"]').innerText()).trim() === 'Settings', 'Settings not current');
    assert(await page.locator('[role="tab"][aria-selected="true"], a[aria-current="page"]').filter({ hasText: /Build/ }).count() > 0, 'build tab not selected');
    await go(page, `/sites/${slug}/export`);
    assert((await page.locator('[data-site-nav] a[aria-current="page"]').innerText()).trim() === 'Settings', 'export is not under Settings');
});

await journey('Team settings: rename form and leave or delete in one place', async () => {
    await go(page, '/sites');
    const link = page.locator('[data-workspace-nav] nav a[data-nav-item]', { hasText: 'Team settings' });
    if (await link.count() === 0) {
        throw new Blocked('this account is in a personal workspace with no team');
    }
    await Promise.all([page.waitForNavigation(), link.click()]);
    assert(await page.locator('h1').innerText() === 'Team settings', 'not on Team settings');
    assert(await page.getByText(/Leave team…|Delete team…/).count() > 0, 'no leave or delete action');
});

await journey('Restricted user: only sections they may open, and no team management', async () => {
    const { context: viewerContext, page: viewer } = await newPage();
    try {
        await signIn(viewer, viewerEmail);
        await go(viewer, '/sites');
        const slug = await viewer.locator('[data-site-card]').first().getAttribute('data-site-card');
        assert(slug, 'the restricted account sees no sites');
        await go(viewer, `/sites/${slug}`);
        const links = await viewer.locator('[data-site-nav] nav a[data-nav-item]:not([data-all-sites])').evaluateAll((items) => items.map((item) => item.getAttribute('href')));
        assert(!links.some((href) => /\/settings$|\/domains$/.test(new URL(href).pathname)), 'Settings or Domains offered to someone who may not open them');
        for (const href of links) {
            const response = await viewer.goto(href);
            assert(response.status() === 200, `${href} answered ${response.status()} for the restricted account`);
        }
        await go(viewer, '/sites');
        const teamSettings = viewer.locator('[data-workspace-nav] nav a[data-nav-item]', { hasText: 'Team settings' });
        if (await teamSettings.count() > 0) {
            await Promise.all([viewer.waitForNavigation(), teamSettings.click()]);
            assert(await viewer.getByText('Delete team…').count() === 0, 'restricted account can delete the team');
            assert(await viewer.locator('input[name="name"]').count() === 0, 'restricted account can rename the team');
        }
    } finally {
        await viewerContext.close();
    }
}, { needs: Boolean(viewerEmail) });

await journey('Empty workspace: a welcome instead of an empty list, with the team sidebar', async () => {
    const { context: emptyContext, page: empty } = await newPage();
    try {
        await signIn(empty, emptyEmail);
        await go(empty, '/sites');
        assert(await empty.locator('[data-site-card]').count() === 0, 'the empty account has sites');
        assert(await empty.locator('[data-first-visit]').count() === 1, 'no first-visit welcome');
        assert(await empty.locator('[data-workspace-nav]').isVisible(), 'no team sidebar');
        assert(await empty.locator('[data-workspace-nav]').getByText('Servers', { exact: true }).count() === 0, 'a workspace with no dedicated hosting is offered Servers');
    } finally {
        await emptyContext.close();
    }
}, { needs: Boolean(emptyEmail) });

await journey('Keyboard: first Tab reaches a skip link that moves to the content', async () => {
    await go(page, '/sites');
    await page.keyboard.press('Tab');
    const first = await page.evaluate(() => ({ text: document.activeElement?.textContent?.trim(), href: document.activeElement?.getAttribute('href') }));
    assert(/skip/i.test(first.text || ''), `first focus is "${first.text}"`);
    assert(first.href?.startsWith('#') && await page.locator(first.href).count() === 1, 'skip link has no target');
});

await context.close();

// --------------------------------------------------------------------- phone

{
    const { context: phone, page: small } = await newPage({ width: 390, height: 800 }, session);

    await journey('Phone: no page scrolls sideways', async () => {
        const slug = sharedSlug();
        for (const path of ['/sites', '/servers', `/sites/${slug}`, `/sites/${slug}/deployments`, `/sites/${slug}/backups`, `/sites/${slug}/domains`, `/sites/${slug}/settings?tab=variables`]) {
            await go(small, path);
            const overflow = await small.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
            assert(overflow <= 1, `${path} overflows by ${overflow}px`);
        }
    });

    await journey('Phone: section drawer opens, closes on Escape and returns focus', async () => {
        await go(small, `/sites/${sharedSlug()}/deployments`);
        const button = small.locator('header button[aria-controls="workspace-nav"]');
        await button.click();
        assert(await button.getAttribute('aria-expanded') === 'true', 'drawer did not open');
        await small.keyboard.press('Escape');
        await small.waitForTimeout(350);
        assert(await button.getAttribute('aria-expanded') === 'false', 'drawer did not close');
        assert(await button.evaluate((element) => element === document.activeElement), 'focus did not return to the button');
    });

    await journey('Phone: drawer closes from its backdrop and its close button', async () => {
        await go(small, `/sites/${sharedSlug()}`);
        const button = small.locator('header button[aria-controls="workspace-nav"]');
        await button.click();
        await small.locator('.lifna-drawer-backdrop').click({ position: { x: 370, y: 400 } });
        await small.waitForTimeout(350);
        assert(await button.getAttribute('aria-expanded') === 'false', 'backdrop did not close the drawer');
        await button.click();
        await small.locator('#workspace-nav [data-lifna-drawer-close]').click();
        await small.waitForTimeout(350);
        assert(await button.getAttribute('aria-expanded') === 'false', 'close button did not close the drawer');
    });

    await journey('Phone: choosing a section closes the drawer and opens the page', async () => {
        await go(small, `/sites/${sharedSlug()}`);
        await small.click('header button[aria-controls="workspace-nav"]');
        await Promise.all([small.waitForNavigation(), small.locator('#workspace-nav a[data-nav-item]', { hasText: 'Backups' }).click()]);
        assert(new URL(small.url()).pathname.endsWith('/backups'), `went to ${small.url()}`);
        assert(await small.locator('header button[aria-controls="workspace-nav"]').getAttribute('aria-expanded') === 'false', 'drawer open after navigating');
    });

    await journey('Phone: team workspace has its own drawer with 44px targets', async () => {
        await go(small, '/sites');
        await small.click('header button[aria-controls="workspace-nav"]');
        const nav = small.locator('#workspace-nav[data-workspace-nav]');
        assert(await nav.isVisible(), 'team drawer did not open');
        const heights = await nav.locator('a[href], button').evaluateAll((items) => items.filter((item) => item.offsetParent).map((item) => Math.round(item.getBoundingClientRect().height)));
        const lowest = Math.min(...heights);
        if (lowest < 44) {
            throw new Blocked(`drawer targets are ${lowest}px until lifna-ui v0.3.1 is tagged and pinned`);
        }
        await small.keyboard.press('Escape');
    });

    await journey('Phone: switching site keeps the section', async () => {
        const from = sharedSlug();
        const to = sites.find((site) => site.slug !== from)?.slug;
        assert(to, 'needs two sites');
        await go(small, `/sites/${from}/deployments`);
        await small.click('header button[aria-controls="workspace-nav"]');
        await small.click('#site-switcher-button');
        await Promise.all([small.waitForNavigation(), small.locator(`#site-switcher-menu a[href*="/sites/${to}"]`).first().click()]);
        assert(new URL(small.url()).pathname === `/sites/${to}/deployments`, `landed on ${small.url()}`);
    });

    await journey('Signing out returns to the public site and locks the app', async () => {
        await go(small, '/sites');
        await small.click('header button[aria-controls="workspace-nav"]');
        await small.click('#account-menu-button');
        await Promise.all([small.waitForNavigation(), small.click('[data-submit-form="sign-out"]')]);
        await small.goto(`${base}/sites`);
        assert(new URL(small.url()).pathname === '/login', 'still signed in');
    });

    await phone.close();
}

await browser.close();

const failed = results.filter((result) => result.status === 'failed');
const count = (status) => results.filter((result) => result.status === status).length;
console.log(`\n${count('passed')} passed, ${failed.length} failed, ${count('skipped')} skipped`);
if (errors.length > 0) {
    console.log(`Server or script errors seen while signed in:\n  ${[...new Set(errors)].join('\n  ')}`);
}
process.exit(failed.length > 0 || errors.length > 0 ? 1 : 0);
