import { estimate, formatPence, launchNote, LIMITS, toPence, wholeNumber } from './lib/pricing.js';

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
    const { feed, fee, register, enquire } = JSON.parse(root.querySelector('[data-calculator-data]').textContent);
    const field = (name) => root.querySelector(`[data-input="${name}"]`);
    const slider = (name) => root.querySelector(`[data-slider="${name}"]`);
    const out = (name) => root.querySelector(`[data-out="${name}"]`);
    const show = (name, text) => {
        const node = out(name);
        if (node) node.textContent = text;
    };
    const price = (pence) => (pence === null ? 'Not known' : formatPence(pence));
    // The last valid answers, kept while someone is part way through typing.
    const state = { sites: wholeNumber(field('sites').value, 1, LIMITS.sites) ?? 1, servers: wholeNumber(field('servers').value, 1, LIMITS.servers) ?? 1 };
    let announce;

    const problem = (name, message) => {
        const node = root.querySelector(`[data-error="${name}"]`);
        node.textContent = message ?? '';
        node.hidden = !message;
        field(name).setAttribute('aria-invalid', message ? 'true' : 'false');
    };

    const render = () => {
        const costPence = toPence(field('cost').value);
        problem('cost', costPence === null ? 'Enter an amount in pounds, such as 8 or 8.50.' : null);

        const result = estimate({ plans: feed.plans, sites: state.sites, servers: state.servers, costPence, billedBy: 'lifna', fee });
        const covered = result.plan !== null;

        root.querySelector('[data-over-limit]').hidden = covered;
        root.querySelector('[data-costs]').hidden = !covered;
        out('launch').hidden = !covered;
        const link = root.querySelector('[data-continue]');
        if (!covered) {
            link.href = `${enquire}?servers=${result.servers}`;
            link.textContent = 'Talk to us';
        } else {
            const query = new URLSearchParams({ plan: result.plan.key, servers: result.servers });
            link.href = `${register}?${query}`;
            link.textContent = link.dataset.label;
            show('plan', result.plan.label);
            show('allowance', result.plan.servers === 1 ? 'One managed server' : `Up to ${result.plan.servers} managed servers`);
            show('subscription', result.subscription === null ? 'To be confirmed' : formatPence(result.subscription));
            show('infrastructure', price(result.infrastructure));
            show('infrastructure-label', result.servers === 1 ? 'Server, estimated' : `${result.servers} servers, estimated`);
            root.querySelector('[data-management]').hidden = !result.management;
            show('launch', launchNote(result.plan, feed.launch_months));
            show('management', formatPence(result.management));
            show('monthly', price(result.monthly));
            show('per-site', price(result.perSite));
            show('annual', price(result.annual));
            show('annual-per-site', price(result.annualPerSite));
        }
        show('sites-count', plural(result.sites, 'website'));

        // One sentence, once someone stops changing a number, rather than every figure on every step.
        clearTimeout(announce);
        announce = setTimeout(() => {
            show('live', !covered
                ? `${plural(result.servers, 'server')} is more than our largest plan covers.`
                : result.monthly === null
                  ? `${result.plan.label} plan. The total needs a server cost.`
                  : `${result.plan.label} plan. Estimated total ${formatPence(result.monthly)} a month, ${formatPence(result.perSite)} for each website.`);
        }, 600);
    };

    for (const name of ['sites', 'servers']) {
        const input = field(name);
        const range = slider(name);
        const steps = [...root.querySelectorAll(`[data-step="${name}"]`)];
        const set = (value) => {
            state[name] = value;
            input.value = value;
            range.value = Math.min(value, Number(range.max));
            problem(name, null);
            limitSteps();
            render();
        };
        const next = (button) => {
            const value = state[name] + Number(button.dataset.by);
            return value >= 1 && value <= LIMITS[name] ? value : null;
        };
        const limitSteps = () => steps.forEach((button) => button.setAttribute('aria-disabled', next(button) === null ? 'true' : 'false'));
        for (const button of steps) {
            repeatWhileHeld(button, () => {
                const value = next(button);
                if (value !== null) set(value);
                return value !== null && next(button) !== null;
            });
        }
        range.addEventListener('input', () => {
            set(Number(range.value));
        });
        input.addEventListener('input', () => {
            const value = wholeNumber(input.value, 1, LIMITS[name]);
            problem(name, value === null ? 'Enter a whole number, 1 or more.' : null);
            if (value === null) return;
            state[name] = value;
            range.value = Math.min(value, Number(range.max));
            limitSteps();
            render();
        });
        // Leaving the box puts back what is being priced, so an empty or out of range answer never lingers.
        input.addEventListener('change', () => {
            input.value = state[name];
            problem(name, null);
        });
    }
    field('cost').addEventListener('input', render);
    root.dataset.ready = 'true';
    render();
}

document.querySelectorAll('[data-pricing-calculator]').forEach(setUp);
