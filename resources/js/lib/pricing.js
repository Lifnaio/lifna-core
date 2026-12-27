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

/**
 * How many servers the sites sit comfortably on and the size of each, as ServerSizeGuide::suggest works it out. `chosen`
 * is the visitor's own number of servers: `size` is then what each of those needs, and `fits` says whether it is enough.
 */
export function suggestServers({ steps, sites, weight, staging = false, stagingWeight, sitesPerServer, chosen = null }) {
    const each = weight + (staging ? stagingWeight : 0);
    const most = Math.max(0, ...steps.map((step) => step.holds));
    const suggested = Math.max(1, Math.ceil(sites / Math.min(sitesPerServer, Math.max(1, Math.floor(most / each)))));
    const servers = chosen ?? suggested;
    const sitesEach = Math.ceil(sites / servers);
    const enough = steps.find((step) => step.holds >= sitesEach * each);

    return { suggested, servers, sitesEach, size: enough ?? steps[steps.length - 1] ?? null, fits: servers >= suggested, tooBig: !enough };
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
 * paid to someone else.
 */
export function estimate({ plans, sites, servers, costPence, billedBy = 'provider', fee = null }) {
    const siteCount = Math.max(1, sites || 1);
    const serverCount = Math.max(1, servers || 1);
    const plan = recommendPlan(plans, serverCount);
    const subscription = plan?.price_pence ?? null;
    const infrastructure = costPence === null || costPence === undefined ? null : costPence * serverCount;
    const throughLifna = billedBy === 'lifna';
    const management = throughLifna && infrastructure !== null ? managementFee(costPence, fee) * serverCount : 0;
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
