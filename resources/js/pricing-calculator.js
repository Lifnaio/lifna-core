import { estimate, formatPence, launchNote, LIMITS, suggestServers, wholeNumber } from './lib/pricing.js';

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

/** Runs once on a press, then keeps going while the button is held, until `step` says there is nowhere further to go. */
function repeatWhileHeld(button, step) {
    let timer;
    let held = false;
    const stop = () => clearTimeout(timer);
    const again = () => {
        held = true;
        if (step()) timer = setTimeout(again, 90);
    };
    button.addEventListener('pointerdown', (event) => {
        stop();
        held = false;
        if (event.button === 0) timer = setTimeout(again, 450);
    });
    for (const name of ['pointerup', 'pointerleave', 'pointercancel']) button.addEventListener(name, stop);
    button.addEventListener('contextmenu', (event) => event.preventDefault());
    // The click that ends a hold has already been counted. A keyboard press only ever sends a click.
    button.addEventListener('click', () => {
        stop();
        if (!held) step();
        held = false;
    });
}

function setUp(root) {
    const { feed, fee, guide, register, enquire } = JSON.parse(root.querySelector('[data-calculator-data]').textContent);
    const field = (name) => root.querySelector(`[data-input="${name}"]`);
    const slider = (name) => root.querySelector(`[data-slider="${name}"]`);
    const out = (name) => root.querySelector(`[data-out="${name}"]`);
    const show = (name, text) => {
        const node = out(name);
        if (node) node.textContent = text;
    };
    const hide = (name, hidden) => {
        root.querySelector(`[data-${name}]`).hidden = hidden;
    };
    // The last valid answers, kept while someone is part way through typing. No number of servers means "whatever is suggested".
    const state = { sites: wholeNumber(field('sites').value, 1, LIMITS.sites) ?? 1, servers: null };
    const steppers = {};
    let announce;

    const problem = (name, message) => {
        const node = root.querySelector(`[data-error="${name}"]`);
        node.textContent = message ?? '';
        node.hidden = !message;
        field(name).setAttribute('aria-invalid', message ? 'true' : 'false');
    };

    const suggestion = () => {
        const kind = guide.kinds[root.querySelector('[data-kind]:checked')?.value] ?? guide.kinds.small;
        show('kind', kind.description);

        return suggestServers({
            steps: guide.steps,
            sites: state.sites,
            weight: kind.weight,
            staging: root.querySelector('[data-staging]').checked,
            stagingWeight: guide.staging_weight,
            sitesPerServer: guide.sites_per_server,
            chosen: state.servers,
        });
    };

    const showAdvice = ({ suggested, servers, sitesEach, fits, tooBig }) => {
        const sites = plural(state.sites, 'website');
        show('suggested', servers === suggested
            ? `We suggest ${suggested} for ${sites} like these.`
            : `We suggested ${suggested} for ${sites} like these.`);
        hide('too-few', fits);
        show('too-few', `${sites} on ${plural(servers, 'server')} isn’t realistic. ${tooBig ? 'They would run short of memory, and one problem' : 'One problem'} could take ${servers === 1 ? `all ${sitesEach}` : `up to ${sitesEach} of them`} down.`);
        hide('too-many', servers <= state.sites);
        const reset = root.querySelector('[data-use-suggested]');
        reset.hidden = servers === suggested;
        reset.textContent = `Use ${suggested}`;
    };

    const showSize = ({ servers, sitesEach, size, tooBig }) => {
        show('server-count', servers === 1 ? 'One managed server' : `${servers} managed servers`);
        show('cores', `${size.cores} vCPU`);
        show('memory', `${size.memory_gb} GB`);
        show('disk', size.disk_gb === null ? '' : `${size.disk_gb} GB`);
        hide('disk-row', size.disk_gb === null);
        show('each', [
            servers > 1 ? `Each runs ${sitesEach === 1 ? 'one website' : `up to ${sitesEach} websites`}` : `Runs ${sitesEach === 1 ? 'your website' : `all ${sitesEach} websites`}`,
            size.cost_pence !== null && servers > 1 ? ` and costs ${formatPence(size.cost_pence)} a month` : '',
            tooBig ? '. This is the biggest size we suggest, and it still isn’t enough' : '',
            '.',
        ].join(''));
    };

    const render = () => {
        const advice = suggestion();
        if (state.servers === null) steppers.servers.show(advice.servers);
        showAdvice(advice);
        showSize(advice);

        const result = estimate({ plans: feed.plans, sites: state.sites, servers: advice.servers, costPence: advice.size.cost_pence, billedBy: 'lifna', fee });
        const covered = result.plan !== null;
        const priced = result.monthly !== null;

        hide('over-limit', covered);
        hide('costs', !covered);
        out('launch').hidden = !covered;
        const link = root.querySelector('[data-continue]');
        if (!covered) {
            link.href = `${enquire}?servers=${result.servers}`;
            link.textContent = 'Talk to us';
        } else {
            const query = new URLSearchParams({ plan: result.plan.key, servers: result.servers });
            link.href = `${register}?${query}`;
            link.textContent = link.dataset.label;
            show('plan', `${result.plan.label} plan`);
            show('allowance', result.plan.servers === 1 ? 'One managed server' : `Up to ${result.plan.servers} managed servers`);
            show('subscription', result.subscription === null ? 'To be confirmed' : formatPence(result.subscription));
            show('infrastructure', priced ? formatPence(result.infrastructure) : 'Shown when you order');
            show('infrastructure-label', plural(result.servers, 'managed server'));
            hide('management', !result.management);
            show('launch', launchNote(result.plan, feed.launch_months));
            show('management', formatPence(result.management));
            hide('known', !priced);
            show('unit', priced ? 'a month' : 'a month, plus servers');
            show('monthly', priced ? formatPence(result.monthly) : result.subscription === null ? 'To be confirmed' : formatPence(result.subscription));
            if (priced) {
                show('per-site', formatPence(result.perSite));
                show('annual', formatPence(result.annual));
            }
        }
        hide('annual', !priced);
        show('sites-count', plural(result.sites, 'website'));

        // One sentence, once someone stops changing a number, rather than every figure on every step.
        clearTimeout(announce);
        announce = setTimeout(() => {
            show('live', !covered
                ? `${plural(result.servers, 'server')} is more than our largest plan covers.`
                : [
                    advice.fits ? '' : `${plural(result.sites, 'website')} on ${plural(result.servers, 'server')} isn’t realistic. We suggest ${advice.suggested}. `,
                    `${plural(result.servers, 'managed server')}, ${advice.size.memory_gb} GB of memory each, on the ${result.plan.label} plan.`,
                    priced ? ` Estimated total ${formatPence(result.monthly)} a month.` : '',
                ].join(''));
        }, 600);
    };

    for (const name of ['sites', 'servers']) {
        const input = field(name);
        const range = slider(name);
        const steps = [...root.querySelectorAll(`[data-step="${name}"]`)];
        let current = state[name] ?? 1;
        const next = (button) => {
            const value = current + Number(button.dataset.by);
            return value >= 1 && value <= LIMITS[name] ? value : null;
        };
        const track = (value) => {
            current = value;
            range.value = Math.min(value, Number(range.max));
            steps.forEach((button) => button.setAttribute('aria-disabled', next(button) === null ? 'true' : 'false'));
        };
        const show = (value) => {
            input.value = value;
            problem(name, null);
            track(value);
        };
        const set = (value) => {
            state[name] = value;
            show(value);
            render();
        };
        steppers[name] = { show };
        for (const button of steps) {
            repeatWhileHeld(button, () => {
                const value = next(button);
                if (value !== null) set(value);
                return value !== null && next(button) !== null;
            });
        }
        range.addEventListener('input', () => set(Number(range.value)));
        input.addEventListener('input', () => {
            const value = wholeNumber(input.value, 1, LIMITS[name]);
            problem(name, value === null ? 'Enter a whole number, 1 or more.' : null);
            if (value === null) return;
            state[name] = value;
            track(value);
            render();
        });
        // Leaving the box puts back what is being priced, so an empty or out of range answer never lingers.
        input.addEventListener('change', () => show(current));
    }
    root.querySelectorAll('[data-kind], [data-staging]').forEach((input) => input.addEventListener('change', render));
    root.querySelector('[data-use-suggested]').addEventListener('click', () => {
        state.servers = null;
        render();
        // The button has gone, and focusing the number would open a phone's keyboard.
        out('suggested').focus({ preventScroll: true });
    });
    root.dataset.ready = 'true';
    render();
}

document.querySelectorAll('[data-pricing-calculator]').forEach(setUp);
