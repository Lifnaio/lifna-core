import { estimate, formatPence, launchNote, LIMITS, suggestServers, traffic, wholeNumber } from './lib/pricing.js';

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;
const amount = (gb) => (gb >= 1000 ? `${(gb / 1000).toLocaleString('en-GB', { maximumFractionDigits: 1 })} TB` : `${gb} GB`);
const HIGHEST_USE = { memory: 'of its memory in use', processor: 'of its processor in use at busy times', disk: 'of its disk in use' };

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

    const answers = () => ({
        kind: root.querySelector('[data-kind]:checked')?.value,
        visits: Number(root.querySelector('[data-visits]').value),
        filesGb: Number(root.querySelector('[data-files]').value),
        services: [...root.querySelectorAll('[data-service]:checked')].map((input) => input.value),
    });

    const suggestion = () => {
        const chosen = answers();
        show('kind', (guide.kinds[chosen.kind] ?? guide.kinds.small).description);

        return suggestServers({
            ...chosen,
            guide,
            sites: state.sites,
            staging: root.querySelector('[data-staging]').checked,
            apart: root.querySelector('[data-apart]').checked,
            chosen: state.servers,
        });
    };

    const showTraffic = (servers) => {
        const { gb, included, includedGb } = traffic(guide, { sites: state.sites, visits: answers().visits, servers });
        show('traffic', `About ${amount(gb)}`);
        show('traffic-note', included
            ? `Included. Hetzner allows ${amount(includedGb)} a month.`
            : `More than the ${amount(includedGb)} included. Hetzner charges for the rest.`);
    };

    const showAdvice = ({ suggested, servers, groups: [fullest], fits }) => {
        const sites = plural(state.sites, 'website');
        show('suggested', servers === suggested
            ? `We suggest ${suggested} for ${sites} like these.`
            : `We suggested ${suggested} for ${sites} like these.`);
        hide('too-few', fits);
        show('too-few', `${sites} on ${plural(servers, 'server')} isn’t realistic. ${fullest.tooBig ? 'They would run short of room, and one problem' : 'One problem'} could take ${servers === 1 ? `all ${fullest.sites}` : `up to ${fullest.sites} of them`} down.`);
        hide('too-many', servers <= state.sites);
        const reset = root.querySelector('[data-use-suggested]');
        reset.hidden = servers === suggested;
        reset.textContent = `Use ${suggested}`;
    };

    const showServers = ({ groups, together }) => {
        const servers = groups.reduce((sum, { count }) => sum + count, 0);
        show('server-count', servers === 1 ? 'One server' : `${servers} servers`);
        const list = root.querySelector('[data-servers]');
        let from = 1;
        list.replaceChildren(...groups.map(({ count, sites, staging, size, tooBig, usage }) => {
            const row = list.firstElementChild.cloneNode(true);
            const set = (name, text) => {
                row.querySelector(`[data-server="${name}"]`).textContent = text;
            };
            const to = from + count - 1;
            set('name', count === 1 ? `Server ${from}` : `Servers ${from} ${count === 2 ? 'and' : 'to'} ${to}`);
            from = to + 1;
            set('cost', size.cost_pence === null ? '' : `${formatPence(size.cost_pence)}${count > 1 ? ' each' : ''}`);
            set('size', [`${size.cores} vCPU`, `${size.memory_gb} GB memory`, size.disk_gb === null ? null : `${size.disk_gb} GB disk`].filter(Boolean).join(' · '));
            const copies = together ? (sites === 1 ? ', with its staging copy' : ', with their staging copies') : '';
            set('runs', sites === 0
                ? 'Nothing to run yet.'
                : `${staging ? `Staging and previews for ${plural(sites, 'website')}` : plural(sites, 'website')}${count > 1 ? ' each' : ''}${copies}.${tooBig ? ' Too much for the biggest size we suggest.' : ` About ${usage.percent}% ${HIGHEST_USE[usage.what]}.`}`);
            row.querySelector('[data-server="production"]').hidden = sites === 0 || staging;
            row.querySelector('[data-server="staging"]').hidden = sites === 0 || !(staging || together);
            row.querySelector('[data-server="spare"]').hidden = sites > 0;

            return row;
        }));
    };

    const render = () => {
        const advice = suggestion();
        if (state.servers === null) steppers.servers.show(advice.servers);
        showAdvice(advice);
        hide('apart-row', !root.querySelector('[data-staging]').checked);
        const apart = advice.groups.some(({ staging }) => staging);
        show('servers-label', apart ? 'Servers for live sites' : 'Servers');
        show('staging-hint', apart ? 'Test copies never use a live site’s memory.' : advice.together ? 'It runs on the same server as the live site, so we allow extra room.' : 'For trying changes before they go live.');
        showServers(advice);

        const result = estimate({ plans: feed.plans, sites: state.sites, groups: advice.groups.map(({ count, size }) => ({ count, costPence: size.cost_pence })), billedBy: 'lifna', fee, yearly: root.querySelector('[data-billing]:checked')?.value === 'year' });
        const covered = result.plan !== null;
        const priced = result.annual !== null;
        const yearly = result.paysYearly;

        hide('over-limit', covered);
        hide('costs', !covered);
        out('launch').hidden = !covered;
        const link = root.querySelector('[data-continue]');
        if (!covered) {
            link.href = `${enquire}?servers=${result.servers}`;
            link.textContent = 'Talk to us';
        } else {
            const query = new URLSearchParams({ plan: result.plan.key, servers: result.servers });
            if (yearly) query.set('billing', 'year');
            link.href = `${register}?${query}`;
            link.textContent = link.dataset.label;
            show('plan', `${result.plan.label} plan`);
            show('allowance', result.plan.servers === 1 ? 'For one server' : `For up to ${result.plan.servers} servers`);
            const plan = result.subscription === null ? 'To be confirmed' : formatPence(result.subscription);
            show('subscription', yearly ? `${plan} a year` : plan);
            show('infrastructure', priced ? `${formatPence(result.infrastructure)}${yearly ? ' a month' : ''}` : 'Shown when you order');
            show('infrastructure-label', plural(result.servers, 'server'));
            hide('management', !result.management);
            show('launch', yearly ? '' : launchNote(result.plan, feed.launch_months));
            show('management', `${formatPence(result.management)}${yearly ? ' a month' : ''}`);
            hide('known', !priced);
            show('unit', `${yearly ? 'a year' : 'a month'}${priced ? '' : ', plus servers'}`);
            show('monthly', !priced ? plan : formatPence(yearly ? result.annual : result.monthly));
            hide('rhythm', !(yearly && priced));
            if (yearly && priced) {
                show('rhythm', `${plan} for Lifna once a year, then ${formatPence(result.serversMonthly)} a month for servers.${result.saving > 0 ? ` Saves ${formatPence(result.saving)} a year.` : ''}`);
            }
            if (priced) {
                show('per-site', formatPence(result.perSite));
                show('annual', formatPence(result.annual));
            }
            showTraffic(result.servers);
        }
        hide('annual', !priced || yearly);
        show('sites-count', plural(result.sites, 'website'));

        // One sentence, once someone stops changing a number, rather than every figure on every step.
        clearTimeout(announce);
        announce = setTimeout(() => {
            show('live', !covered
                ? `${plural(result.servers, 'server')} is more than our largest plan covers.`
                : [
                    advice.fits ? '' : `${plural(result.sites, 'website')} on ${plural(result.servers, 'server')} isn’t realistic. We suggest ${advice.suggested}. `,
                    `${advice.groups.map(({ count, size }) => `${plural(count, 'server')} with ${size.memory_gb} GB of memory`).join(' and ')}, on the ${result.plan.label} plan.`,
                    priced ? ` Estimated total ${yearly ? `${formatPence(result.annual)} a year` : `${formatPence(result.monthly)} a month`}.` : '',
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
    root.querySelectorAll('[data-kind], [data-visits], [data-files], [data-service], [data-staging], [data-apart], [data-billing]').forEach((input) => input.addEventListener('change', render));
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
