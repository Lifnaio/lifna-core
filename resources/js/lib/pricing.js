// The only place the public calculator does arithmetic. Amounts are whole pence, so nothing drifts.
// Plans and limits come from the server's plan catalogue; nothing here is a price Lifna charges.

export const LIMITS = { sites: 500, servers: 500 };

/** Turns what someone typed into a whole number in range, or null when it isn't a number. */
export function wholeNumber(value, min, max) {
    const text = String(value ?? '').trim();
    if (!/^-?\d+(\.0*)?$/.test(text)) return null;
    const number = Number.parseInt(text, 10);

    return Math.min(max, Math.max(min, number));
}

export function formatPence(pence) {
    const pounds = new Intl.NumberFormat('en-GB', { style: 'currency', currency: 'GBP' }).format(pence / 100);

    return pounds.replace(/\.00$/, '');
}

/** The cheapest plan that covers the servers. The number of websites is deliberately not a parameter. */
export function recommendPlan(plans, servers) {
    return plans
        .filter((plan) => plan.servers >= Math.max(1, servers))
        .sort((a, b) => (a.price_pence ?? 0) - (b.price_pence ?? 0) || a.servers - b.servers)[0] ?? null;
}

/** How many sites with this need a server has room for. No limit on disk when its size isn't known. */
function fits(room, need) {
    return Math.floor(Math.min(room.memory_mb / need.memory_mb, room.cores / need.cores, room.disk_gb === null ? Infinity : room.disk_gb / need.disk_gb));
}

/** What one live site takes, and what a staging copy takes on a server of its own, as ServerSizeGuide::need works it out. */
export function siteNeeds(guide, { kind, visits, filesGb, services = [], together = false }) {
    const site = guide.kinds[kind] ?? guide.kinds.small;
    const chosen = services.map((key) => guide.services[key]).filter(Boolean);
    const extra = chosen.reduce((sum, service) => sum + service.memory_mb * (together && service.per_copy ? 2 : 1), 0);
    const disk = guide.site_disk_gb + filesGb;

    return {
        live: {
            memory_mb: site.memory_mb + (together ? guide.copy.memory_mb : 0) + extra,
            cores: ((visits * site.pages) / (30 * 86400)) * guide.peak * (site.page_ms / 1000),
            disk_gb: disk * (together ? 2 : 1),
        },
        copy: {
            memory_mb: guide.copy.apart_memory_mb + chosen.reduce((sum, service) => sum + service.memory_mb, 0),
            cores: 0,
            disk_gb: disk,
        },
    };
}

/** How full a server gets and what fills it first, so a visitor can see why a size was picked. */
function usage(guide, size, sites, need) {
    const shares = [
        ['memory', (guide.system.memory_mb + sites * need.memory_mb) / (size.memory_gb * 1024 * guide.usable_memory)],
        ['processor', (sites * need.cores) / size.cores],
        ['disk', size.disk_gb === null ? 0 : (guide.system.disk_gb + sites * need.disk_gb) / size.disk_gb],
    ].sort((a, b) => b[1] - a[1]);

    return { what: shares[0][0], percent: Math.round(shares[0][1] * 100) };
}

/** Shares sites out evenly over servers, so there are at most two kinds, each with the size its own share needs. */
function share(guide, sites, servers, need, staging) {
    const fewest = Math.floor(sites / servers);
    const fuller = sites % servers;

    return [{ count: fuller, sites: fewest + 1 }, { count: servers - fuller, sites: fewest }]
        .filter((group) => group.count > 0)
        .map((group) => {
            const enough = guide.steps.find((step) => fits(step.room, need) >= group.sites);
            const size = enough ?? guide.steps[guide.steps.length - 1];

            return { ...group, staging, size, tooBig: !enough, usage: usage(guide, size, group.sites, need) };
        });
}

/**
 * How many servers the sites sit comfortably on and the size of each, as ServerSizeGuide::suggest works it out. `chosen`
 * is the visitor's own number of servers for live sites, and `fits` says whether it is enough. Staging copies share the
 * live sites' servers, or with `apart` get servers of their own on top.
 */
export function suggestServers({ guide, sites, staging = false, apart = false, chosen = null, ...answers }) {
    const together = staging && !apart;
    const need = siteNeeds(guide, { ...answers, together });
    const most = (each) => Math.max(1, ...guide.steps.map((step) => fits(step.room, each)));
    const suggested = Math.max(1, Math.ceil(sites / Math.min(guide.sites_per_server, most(need.live))));
    const servers = chosen ?? suggested;
    const live = share(guide, sites, servers, need.live, false);
    const copies = staging && apart ? share(guide, sites, Math.ceil(sites / most(need.copy)), need.copy, true) : [];

    return { suggested, servers, together, groups: [...live, ...copies], fits: servers >= suggested };
}

/** What the websites send in a month, against what comes with their servers. */
export function traffic(guide, { sites, visits, servers }) {
    const gb = Math.round((sites * visits * guide.visit_mb) / 1000);

    return { gb, included: gb <= servers * guide.included_traffic_gb, includedGb: servers * guide.included_traffic_gb };
}

/** Said beside the estimate, which always uses the full price, or nothing when there is no launch price. */
export function launchNote(plan, months) {
    if (!plan?.launch_price_pence || !months) return '';

    return `New customers pay ${formatPence(plan.launch_price_pence)} a month for ${plan.label} for the first ${months} months. The figures here use the full price.`;
}

/** Per server a month, as ServerFeeCalculator works it out: a share of the cost with a floor. */
export function managementFee(costPence, fee) {
    if (!fee) return 0;

    return Math.max(Math.round((costPence * fee.percent) / 100), fee.minimum_pence);
}

/**
 * Everything the summary shows. Totals are null whenever a part of them isn't known, so a gap is never shown as free.
 * billedBy 'lifna' puts the servers on the Lifna bill, with the management fee where there is one; anything else is
 * paid to someone else. `groups` is the servers, as a count and a monthly cost for each kind. Yearly billing pays for the
 * plan once a year, where it is on sale; servers are always monthly.
 */
export function estimate({ plans, sites, groups, billedBy = 'provider', fee = null, yearly = false }) {
    const siteCount = Math.max(1, sites || 1);
    const serverCount = groups.reduce((sum, { count }) => sum + count, 0);
    const known = groups.every(({ costPence }) => costPence !== null && costPence !== undefined);
    const plan = recommendPlan(plans, serverCount);
    const paysYearly = yearly && Number.isInteger(plan?.yearly_price_pence);
    const subscription = (paysYearly ? plan.yearly_price_pence : plan?.price_pence) ?? null;
    const infrastructure = known ? groups.reduce((sum, { count, costPence }) => sum + count * costPence, 0) : null;
    const management = billedBy === 'lifna' && infrastructure !== null ? groups.reduce((sum, { count, costPence }) => sum + count * managementFee(costPence, fee), 0) : 0;
    const serversMonthly = infrastructure === null ? null : infrastructure + management;
    const priced = subscription !== null && serversMonthly !== null;
    const annual = priced ? (paysYearly ? subscription : subscription * 12) + serversMonthly * 12 : null;

    return {
        plan,
        sites: siteCount,
        servers: serverCount,
        paysYearly,
        subscription,
        infrastructure,
        management,
        serversMonthly,
        monthly: priced && !paysYearly ? subscription + serversMonthly : null,
        annual,
        perSite: annual === null ? null : Math.round(annual / 12 / siteCount),
        saving: paysYearly && Number.isInteger(plan.price_pence) ? plan.price_pence * 12 - plan.yearly_price_pence : 0,
    };
}
