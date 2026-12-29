/* global process, console, URL */
// The environment someone is working on has to stay chosen until they choose another one.
//
// Regression: opening a pull request preview and going Monitoring, Backups, Export used to end on Production, and so
// did site-wide settings such as Integrations. A backup, export or deploy started there would have hit the live site.
//
//   php artisan migrate --force && php artisan lifna:demo:seed
//   BASE_URL=http://127.0.0.1:8000 DEMO_PASSWORD=… node tests/browser/environment-context.mjs
//
// CONTEXT_WRITES=1 also takes a backup, an export and a DDEV token on the preview and checks where they landed.
// Against a deployed demo preview behind HTTP basic authentication, set BASIC_AUTH=user:password.

import { chromium } from 'playwright';

const base = (process.env.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const site = process.env.CONTEXT_SITE || 'kestrel-ceramics';
const email = process.env.DEMO_EMAIL || 'owner@demo.lifna.test';
const password = process.env.DEMO_PASSWORD || '';
const writes = process.env.CONTEXT_WRITES === '1';
const only = process.env.CONTEXT_ONLY || '';
const [basicUser, ...basicPassword] = (process.env.BASIC_AUTH || '').split(':');
const httpCredentials = basicUser ? { username: basicUser, password: basicPassword.join(':') } : undefined;

const main = 'main';
const preview = 'pr-42-checkout-copy';
const environments = { Production: main, Test: 'develop', 'Pull request preview': preview, 'Security update': 'update-webform-632' };

let failed = 0;
const assert = (condition, message) => {
    if (!condition) {
        throw new Error(message);
    }
};

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, httpCredentials });
const page = await context.newPage();
page.setDefaultTimeout(20000);

async function journey(name, fn) {
    if (only && !name.includes(only)) {
        return;
    }
    try {
        await fn();
        console.log(`PASS  ${name}`);
    } catch (error) {
        failed += 1;
        console.log(`FAIL  ${name}\n      ${String(error.message || error).split('\n')[0]}\n      at ${page.url()}`);
    }
}

const path = (suffix = '') => `${base}/sites/${site}${suffix}`;
const open = async (suffix) => {
    const response = await page.goto(path(suffix));
    assert(response.status() === 200, `${suffix} answered ${response.status()}`);
};
const follow = (locator) => Promise.all([page.waitForNavigation(), locator.click()]);
const section = (name) => follow(page.locator('[data-site-nav] nav').getByRole('link', { name: new RegExp(`^${name}`) }).first());
const settings = (name) => follow(page.locator('[data-settings-nav]').getByRole('link', { name, exact: true }));

/** The address, the selector, the way back and every form on the page have to name the same environment. */
async function expectEnvironment(slug, where) {
    assert(new URL(page.url()).searchParams.get('env') === slug, `${where}: the address does not name ${slug}`);
    const picker = page.locator('#environment-picker');
    assert(await picker.count() === 1, `${where}: there is no environment selector`);
    assert(await picker.inputValue() === slug, `${where}: the selector says ${await picker.inputValue()}, not ${slug}`);
    await expectContext(slug, where);

    const targets = await page.locator('main form[action*="/environments/"]').evaluateAll((forms) => forms.map((form) => new URL(form.action).pathname));
    for (const target of targets) {
        assert(target.includes(`/environments/${slug}/`), `${where}: a form acts on ${target}`);
    }
}

async function expectContext(slug, where) {
    const current = page.locator('[data-current-environment]').first();
    assert(await current.count() === 1, `${where}: the sidebar does not say which environment this is`);
    assert((await current.getAttribute('href')).endsWith(`/environments/${slug}`), `${where}: the sidebar leads back to ${await current.getAttribute('href')}`);
}

/** Export posts an id, so the ids are read from each environment's own export page and compared. */
async function exportTarget() {
    const ids = await page.locator('main [name=environment_id]').evaluateAll((inputs) => [...new Set(inputs.map((input) => input.value))]);
    assert(ids.length === 1, `Export has ${ids.length} different targets`);

    return ids[0];
}

await page.goto(`${base}/login`);
await page.fill('input[name=email]', email);
await page.fill('input[name=password]', password);
await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/login')), page.click('button[type=submit]')]);

// The two reports as they were made, checking only what would be acted on, so they fail on the code that had the bug.
await journey('As reported: preview, Monitoring, Backups, Export does not export Production', async () => {
    await open(`/export?env=${main}`);
    const production = await exportTarget();
    await open(`/environments/${preview}`);
    for (const name of ['Monitoring', 'Backups', 'Data and local development']) {
        await section(name);
    }
    assert(await exportTarget() !== production, 'Export would export Production');
});

await journey('As reported: preview, Integrations, then Deployment, Variables or Workers does not edit Production', async () => {
    for (const name of ['Deployment', 'Variables and secrets', 'Workers and jobs']) {
        await open(`/environments/${preview}`);
        await section('Settings');
        await settings('Integrations');
        await settings(name);
        const shown = await page.locator('#environment-picker').inputValue();
        assert(shown === preview, `${name} opened ${shown}`);
    }
});

for (const [kind, slug] of Object.entries(environments)) {
    await journey(`${kind}: Monitoring, Backups, Export and DDEV stay on ${slug}`, async () => {
        await open(`/environments/${slug}`);
        for (const name of ['Monitoring', 'Backups', 'Data and local development']) {
            await section(name);
            await expectEnvironment(slug, name);
        }
        await follow(page.locator('main').getByRole('link', { name: /DDEV/ }).first());
        await expectEnvironment(slug, 'DDEV');
        await page.reload();
        await expectEnvironment(slug, 'DDEV after a refresh');
        for (const name of ['Data and local development', 'Backups', 'Monitoring']) {
            await page.goBack();
            await expectEnvironment(slug, `Back to ${name}`);
        }
        await page.goForward();
        await expectEnvironment(slug, 'Forward to Backups');
        await follow(page.locator('[data-current-environment]').first());
        assert(new URL(page.url()).pathname.endsWith(`/environments/${slug}`), 'the way back opened another environment');
    });

    await journey(`${kind}: site-wide settings do not reset ${slug}`, async () => {
        await open(`/environments/${slug}`);
        await section('Settings');
        await settings('Integrations');
        await expectContext(slug, 'Integrations');
        for (const name of ['Deployment', 'Variables and secrets', 'Workers and jobs']) {
            await settings(name);
            await expectEnvironment(slug, name);
            await settings('General');
            await expectContext(slug, 'General');
        }
        await section('Deployments');
        await expectEnvironment(slug, 'Deployments');
    });
}

await journey('Export and backup targets differ for every environment', async () => {
    const seen = new Set();
    for (const slug of Object.values(environments)) {
        await open(`/export?env=${slug}`);
        seen.add(await exportTarget());
    }
    assert(seen.size === Object.keys(environments).length, 'two environments share one export target');
});

await journey('Addresses typed without an environment open the one being worked on', async () => {
    await open(`/environments/${preview}`);
    for (const address of ['/radar', '/backups', '/export', '/export?tab=ddev', '/settings?tab=workers']) {
        await open(address);
        await expectEnvironment(preview, address);
    }
});

await journey('Only choosing another environment switches to it, and Back returns to the first', async () => {
    await open(`/backups?env=${preview}`);
    await Promise.all([page.waitForURL(/env=main/), page.locator('#environment-picker').selectOption(main)]);
    await expectEnvironment(main, 'Backups after switching');
    await section('Data and local development');
    await expectEnvironment(main, 'Export after switching');
    await page.goBack();
    await page.goBack();
    await expectEnvironment(preview, 'Back to before the switch');
    await section('Data and local development');
    await expectEnvironment(preview, 'Export after going back');
});

await journey('DDEV, Import and Export keep the chosen environment', async () => {
    await open(`/export?tab=export&env=${preview}`);
    const target = await exportTarget();
    for (const tab of ['Import', 'Export', 'DDEV']) {
        await follow(page.getByRole('navigation', { name: 'Data and local development sections' }).getByRole('link', { name: tab, exact: true }));
        await expectEnvironment(preview, tab);
        // Import has no form once a project has a token for this environment, so only the forms that are there count.
        const ids = await page.locator('main [name=environment_id]').evaluateAll((inputs) => inputs.map((input) => input.value));
        assert(ids.every((id) => id === target), `${tab} acts on ${ids}, not on ${target}`);
    }
});

await journey('An environment that does not exist is an error, not Production', async () => {
    for (const address of ['/backups', '/export', '/radar', '/deployments', '/settings?tab=variables', '/settings?tab=workers']) {
        const response = await page.goto(path(`${address}${address.includes('?') ? '&' : '?'}env=no-such-environment`));
        assert(response.status() === 404, `${address} answered ${response.status()}`);
        assert(await page.locator('main form[action*="/environments/"], #environment-picker').count() === 0, `${address} still offers operations`);
    }
    assert((await page.goto(path('/environments/no-such-environment'))).status() === 404, 'the environment page did not answer 404');
});

if (writes) {
    const rows = async (slug) => {
        await open(`/backups?env=${slug}`);
        return page.locator('[data-backup-row]').count();
    };

    await journey('A backup taken on the preview belongs to the preview', async () => {
        const before = { [main]: await rows(main), [preview]: await rows(preview) };
        await follow(page.locator(`main form[action$="/environments/${preview}/backups"] button[type=submit]`).first());
        assert(await rows(preview) === before[preview] + 1, 'the preview has no new backup');
        assert(await rows(main) === before[main], 'Production was backed up instead');
    });

    await journey('An export and a DDEV token started on the preview belong to the preview', async () => {
        await open(`/export?tab=export&env=${preview}`);
        await page.locator('main input[name=gdpr_acknowledged]').check();
        await follow(page.locator('main form:has(input[name=gdpr_acknowledged]) button[type=submit]'));
        await expectContext(preview, 'The prepared export');
        await open(`/export?tab=ddev&env=${preview}`);
        // The form is folded away when an earlier run left a project here.
        const setup = page.locator('main details[data-ddev-setup]:not([open]) > summary');
        if (await setup.count()) {
            await setup.click();
        }
        await follow(page.locator('main form[data-ddev-token] button[type=submit]'));
        assert((await page.locator('main').innerText()).includes(preview), 'the token page does not name the preview');
        await expectEnvironment(preview, 'DDEV after creating a token');
        assert(await page.locator('[data-connection="verified"]').count() === 0, 'a new token is called a connection');
    });
}

await browser.close();
console.log(failed ? `\n${failed} failed` : '\nAll passed');
process.exit(failed ? 1 : 0);
