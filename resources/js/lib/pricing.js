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

/** Shares sites out evenly over servers, so there are at most two kinds, each with the size its own share needs. */
function share(steps, sites, servers, weight, staging) {
    const fewest = Math.floor(sites / servers);
    const fuller = sites % servers;

    return [{ count: fuller, sites: fewest + 1 }, { count: servers - fuller, sites: fewest }]
        .filter((group) => group.count > 0)
        .map((group) => {
            const enough = steps.find((step) => step.holds >= group.sites * weight);

            return { ...group, staging, size: enough ?? steps[steps.length - 1], tooBig: !enough };
        });
}

/**
 * How many servers the sites sit comfortably on and the size of each, as ServerSizeGuide::suggest works it out. `chosen`
 * is the visitor's own number of servers for live sites, and `fits` says whether it is enough. Staging copies share the
 * live sites' servers, or with `apart` get servers of their own on top.
 */
export function suggestServers({ steps, sites, weight, staging = false, apart = false, stagingWeight, sitesPerServer, chosen = null }) {
    const together = staging && !apart;
    const each = weight + (together ? stagingWeight : 0);
    const most = Math.max(0, ...steps.map((step) => step.holds));
    const suggested = Math.max(1, Math.ceil(sites / Math.min(sitesPerServer, Math.max(1, Math.floor(most / each)))));
    const servers = chosen ?? suggested;
    const live = share(steps, sites, servers, each, false);
    const copies = staging && apart ? share(steps, sites, Math.ceil((sites * stagingWeight) / most), stagingWeight, true) : [];

    return { suggested, servers, together, groups: [...live, ...copies], fits: servers >= suggested };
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
 * paid to someone else. `groups` is the servers, as a count and a monthly cost for each kind.
 */
export function estimate({ plans, sites, groups, billedBy = 'provider', fee = null }) {
    const siteCount = Math.max(1, sites || 1);
    const serverCount = groups.reduce((sum, { count }) => sum + count, 0);
    const known = groups.every(({ costPence }) => costPence !== null && costPence !== undefined);
    const plan = recommendPlan(plans, serverCount);
    const subscription = plan?.price_pence ?? null;
    const infrastructure = known ? groups.reduce((sum, { count, costPence }) => sum + count * costPence, 0) : null;
    const throughLifna = billedBy === 'lifna';
    const management = throughLifna && infrastructure !== null ? groups.reduce((sum, { count, costPence }) => sum + count * managementFee(costPence, fee), 0) : 0;
    const monthly = subscription === null || infrastructure === null ? null : subscription + infrastructure + management;

    return {
        plan,
        sites: siteCount,
        servers: serverCount,
        subscription,
        infrastructure,
        management,
        monthly,
        perSite: monthly === null ? null : Math.round(monthly / siteCount),
        annual: monthly === null ? null : monthly * 12,
        annualPerSite: monthly === null ? null : Math.round((monthly * 12) / siteCount),
        toLifna: subscription === null || (throughLifna && infrastructure === null) ? null : subscription + (throughLifna ? infrastructure + management : 0),
        toOthers: throughLifna ? 0 : infrastructure,
    };
}
