import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { estimate, formatPence, launchNote, recommendPlan, suggestServers, traffic, wholeNumber } from '../../resources/js/lib/pricing.js';

const plans = [
    { key: 'starter', servers: 1, price_pence: 1500 },
    { key: 'professional', servers: 5, price_pence: 3500 },
    { key: 'agency', servers: 15, price_pence: 7500 },
];
const run = ({ servers = 1, costPence = 800, ...input }) => estimate({ plans, sites: 1, groups: [{ count: servers, costPence }], billedBy: 'provider', fee: null, ...input });

test('the plan follows the number of servers', () => {
    for (const [servers, key] of [[1, 'starter'], [2, 'professional'], [5, 'professional'], [6, 'agency'], [15, 'agency'], [16, undefined]]) {
        assert.equal(recommendPlan(plans, servers)?.key, key, `${servers} servers`);
    }
});

test('the number of websites never changes the plan or the total', () => {
    for (const sites of [1, 5, 50, 500]) {
        const result = run({ sites });
        assert.equal(result.plan.key, 'starter');
        assert.equal(result.monthly, 2300);
    }
});

test('totals, cost per website and a year add up', () => {
    const result = run({ sites: 18, servers: 3, costPence: 1000 });
    assert.deepEqual([result.subscription, result.infrastructure, result.monthly, result.annual], [3500, 3000, 6500, 78000]);
    assert.equal(result.perSite, 361);
});

test('an unknown server cost leaves the total unknown, and zero is a real cost', () => {
    assert.equal(run({ costPence: null }).monthly, null);
    assert.equal(run({ costPence: 0 }).monthly, 1500);
});

test('empty, negative and wrong input never becomes a number of anything', () => {
    for (const value of ['', '1.5', 'x']) assert.equal(wholeNumber(value, 1, 100), null, value);
    for (const [value, expected] of [['0', 1], ['-2', 1], ['7', 7], ['101', 100]]) assert.equal(wholeNumber(value, 1, 100), expected, value);
});

test('amounts read as money', () => {
    assert.equal(formatPence(1800), '£18');
    assert.equal(formatPence(850), '£8.50');
    assert.equal(formatPence(117600), '£1,176');
});

test('the launch price is only mentioned when there is one', () => {
    assert.match(launchNote({ label: 'Starter', price_pence: 1500, launch_price_pence: 1000 }, 3), /£10 a month for Starter for the first 3 months/);
    assert.equal(launchNote({ label: 'Starter', price_pence: 1500, launch_price_pence: null }, 3), '');
    assert.equal(launchNote({ label: 'Starter', price_pence: 1500, launch_price_pence: 1000 }, 0), '');
});

// ServerSizeGuideTest keeps this file the same as what the page is given.
const guide = JSON.parse(readFileSync(`${import.meta.dirname}/fixtures/size-guide.json`));
const suggest = (input) => suggestServers({ guide, sites: 1, kind: 'small', visits: 10000, filesGb: 2, ...input });
const shape = (input) => suggest(input).groups.map(({ count, sites, staging, size }) => [count, sites, staging, size.memory_gb]);

// The same answers as ServerSizeGuideTest, so the page and its first render never disagree.
test('servers and their size follow the websites, their visits, services and staging', () => {
    for (const [sites, kind, visits, services, staging, servers, memory] of [
        [1, 'small', 10000, [], false, 1, 4],
        [5, 'small', 10000, [], false, 1, 8],
        [5, 'small', 10000, [], true, 1, 8],
        [12, 'small', 10000, [], false, 1, 16],
        [20, 'small', 10000, [], false, 2, 16],
        [5, 'small', 10000, ['valkey', 'meilisearch'], false, 1, 16],
        [1, 'small', 1000000, [], false, 1, 4],
        [1, 'shop', 50000, [], false, 1, 8],
        [1, 'shop', 500000, [], false, 1, 32],
        [4, 'busy', 100000, ['valkey'], false, 1, 8],
        [3, 'shop', 250000, [], false, 1, 32],
        [20, 'small', 10000, ['valkey', 'meilisearch', 'rabbitmq', 'worker'], true, 3, 32],
    ]) {
        const result = suggest({ sites, kind, visits, services, staging });
        assert.deepEqual([result.suggested, result.groups[0].size.memory_gb, result.fits, result.groups[0].tooBig], [servers, memory, true, false], `${sites} ${kind} ${visits} ${services}`);
    }
});

test('it says what fills a server first', () => {
    assert.equal(suggest({ sites: 5 }).groups[0].usage.what, 'memory');
    assert.equal(suggest({ kind: 'shop', visits: 500000 }).groups[0].usage.what, 'processor');
    const priced = { ...guide, steps: guide.steps.map((step) => ({ ...step, disk_gb: 80, room: { ...step.room, disk_gb: 54 } })) };
    const files = suggest({ guide: priced, sites: 5, filesGb: 25 });
    assert.deepEqual([files.suggested, files.groups[0].sites, files.groups[0].usage.what], [3, 2, 'disk']);
});

test('fewer servers than suggested is called out, and more is not', () => {
    const one = suggest({ sites: 20, chosen: 1 });
    assert.deepEqual([one.suggested, one.servers, one.groups[0].sites, one.fits], [2, 1, 20, false]);
    const four = suggest({ sites: 20, chosen: 4 });
    assert.deepEqual([four.groups.length, four.groups[0].sites, four.groups[0].size.memory_gb, four.fits], [1, 5, 8, true]);
});

test('sites too big for any size on sale get the biggest and say so', () => {
    const result = suggest({ kind: 'shop', visits: 1000000 });
    assert.deepEqual([result.servers, result.groups[0].size.memory_gb, result.groups[0].tooBig], [1, 32, true]);
});

test('each server gets the size its own sites need, and an empty one the smallest', () => {
    assert.deepEqual(shape({ sites: 9, kind: 'shop', chosen: 2 }), [[1, 5, false, 16], [1, 4, false, 16]]);
    assert.deepEqual(shape({ sites: 13, chosen: 2, services: ['valkey'] }), [[1, 7, false, 16], [1, 6, false, 8]]);
    assert.deepEqual(shape({ sites: 1, chosen: 3 }), [[1, 1, false, 4], [2, 0, false, 4]]);
});

test('servers of different sizes are each charged at their own price, fee included', () => {
    const groups = [{ count: 3, costPence: 2000 }, { count: 3, costPence: 1000 }];
    const result = run({ sites: 9, groups, billedBy: 'lifna', fee: { percent: 15, minimum_pence: 200 } });
    assert.deepEqual([result.servers, result.plan.key, result.infrastructure, result.management], [6, 'agency', 9000, 1500]);
    assert.equal(run({ groups: [{ count: 1, costPence: 1000 }, { count: 1, costPence: null }] }).monthly, null);
});

test('staging on its own servers leaves the live ones as they were', () => {
    const apart = { staging: true, apart: true };
    assert.deepEqual(shape({ sites: 1, ...apart }), [[1, 1, false, 4], [1, 1, true, 4]]);
    assert.deepEqual(shape({ sites: 20, ...apart }), [[2, 10, false, 16], [1, 20, true, 16]]);
    assert.equal(suggest({ sites: 5, apart: true }).groups.length, 1);
});

test('traffic is compared with what comes with the servers', () => {
    assert.deepEqual(traffic(guide, { sites: 5, visits: 10000, servers: 1 }), { gb: 200, included: true, includedGb: 20000 });
    assert.equal(traffic(guide, { sites: 12, visits: 500000, servers: 1 }).included, false);
});

test('paying yearly is one payment for the plan with servers still monthly', () => {
    const yearlyPlans = [{ key: 'starter', servers: 1, price_pence: 1500, yearly_price_pence: 15000 }];
    const result = run({ plans: yearlyPlans, sites: 5, costPence: 1000, yearly: true });
    assert.deepEqual([result.paysYearly, result.subscription, result.serversMonthly, result.monthly, result.annual, result.saving, result.perSite], [true, 15000, 1000, null, 27000, 3000, 450]);
    assert.equal(run({ plans: yearlyPlans }).annual, 12 * 2300);
    assert.deepEqual([run({ yearly: true }).paysYearly, run({ yearly: true }).monthly], [false, 2300]);
});
