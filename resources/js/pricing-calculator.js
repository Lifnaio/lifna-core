import { estimate, formatPence, launchNote, LIMITS, toPence, wholeNumber } from './lib/pricing.js';

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

function setUp(root) {
    const { feed, providers, fee, register, enquire } = JSON.parse(root.querySelector('[data-calculator-data]').textContent);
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

    const provider = () => root.querySelector('[data-input="provider"]:checked')?.value ?? 'own';
    const billedBy = () => (providers[provider()]?.through_lifna && root.querySelector('[data-input="billed"]:checked')?.value === 'lifna' ? 'lifna' : 'provider');

    const render = () => {
        const costPence = toPence(field('cost').value);
        problem('cost', costPence === null ? 'Enter an amount in pounds, such as 8 or 8.50. Use 0 if you already pay for the server.' : null);

        const through = providers[provider()]?.through_lifna ?? false;
        root.querySelector('[data-billed]').hidden = !through;
        const result = estimate({ plans: feed.plans, sites: state.sites, servers: state.servers, costPence, billedBy: billedBy(), fee });
        const covered = result.plan !== null;

        root.querySelector('[data-over-limit]').hidden = covered;
        root.querySelector('[data-costs]').hidden = !covered;
        out('launch').hidden = !covered;
        const link = root.querySelector('[data-continue]');
        if (!covered) {
            link.href = `${enquire}?servers=${result.servers}`;
            link.textContent = 'Talk to us';
        } else {
            const query = new URLSearchParams({ plan: result.plan.key, servers: result.servers, provider: provider() });
            link.href = `${register}?${query}`;
            link.textContent = link.dataset.label;
            show('plan', result.plan.label);
            show('allowance', result.plan.servers === 1 ? 'One managed server' : `Up to ${result.plan.servers} managed servers`);
            show('subscription', result.subscription === null ? 'To be confirmed' : formatPence(result.subscription));
            show('infrastructure', price(result.infrastructure));
            show('infrastructure-label', result.servers === 1 ? 'Server, estimated' : `${result.servers} servers, estimated`);
            show('infrastructure-payee', billedBy() === 'lifna' ? 'Billed by Lifna' : 'Paid to your provider');
            root.querySelector('[data-management]').hidden = !result.management;
            show('launch', launchNote(result.plan, feed.launch_months));
            show('management', formatPence(result.management));
            show('monthly', price(result.monthly));
            show('per-site', price(result.perSite));
            show('annual', price(result.annual));
            show('annual-per-site', price(result.annualPerSite));
        }
        show('sites-count', plural(result.sites, 'website'));

        // One sentence, once someone stops moving the slider, rather than every figure on every step.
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
        range.addEventListener('input', () => {
            state[name] = Number(range.value);
            input.value = range.value;
            problem(name, null);
            render();
        });
        input.addEventListener('input', () => {
            const value = wholeNumber(input.value, 1, LIMITS[name]);
            problem(name, value === null ? 'Enter a whole number, 1 or more.' : null);
            if (value === null) return;
            state[name] = value;
            range.value = Math.min(value, Number(range.max));
            render();
        });
        // Leaving the box puts back what is being priced, so an empty or out of range answer never lingers.
        input.addEventListener('change', () => {
            input.value = state[name];
            problem(name, null);
        });
    }
    field('cost').addEventListener('input', render);
    root.querySelectorAll('[data-input="provider"], [data-input="billed"]').forEach((input) => input.addEventListener('change', render));
    root.dataset.ready = 'true';
    render();
}

document.querySelectorAll('[data-pricing-calculator]').forEach(setUp);
