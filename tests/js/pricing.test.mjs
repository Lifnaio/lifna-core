import assert from 'node:assert/strict';
import test from 'node:test';
import { estimate, formatPence, launchNote, recommendPlan, suggestServers, wholeNumber } from '../../resources/js/lib/pricing.js';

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

const steps = [
    { holds: 2, memory_gb: 4 },
    { holds: 6, memory_gb: 8 },
    { holds: 12, memory_gb: 16 },
    { holds: 24, memory_gb: 32 },
];
const suggest = (input) => suggestServers({ steps, sites: 1, weight: 1, stagingWeight: 0.5, sitesPerServer: 12, ...input });

// The same answers as ServerSizeGuideTest, so the page and its first render never disagree.
test('servers and their size follow the websites, how busy they are and staging', () => {
    for (const [sites, weight, staging, servers, memory] of [
        [1, 1, false, 1, 4], [5, 1, false, 1, 8], [5, 1, true, 1, 16], [12, 1, false, 1, 16], [20, 1, false, 2, 16], [20, 1, true, 2, 32],
        [1, 5.5, true, 1, 8], [4, 5.5, false, 1, 32], [1, 11, true, 1, 16], [3, 11, false, 2, 32],
    ]) {
        const result = suggest({ sites, weight, staging });
        assert.deepEqual([result.suggested, result.groups[0].size.memory_gb, result.fits, result.groups[0].tooBig], [servers, memory, true, false], `${sites} × ${weight}`);
    }
});

test('fewer servers than suggested is called out, and more is not', () => {
    const one = suggest({ sites: 20, chosen: 1 });
    assert.deepEqual([one.suggested, one.servers, one.groups[0].sites, one.fits], [2, 1, 20, false]);
    const four = suggest({ sites: 20, chosen: 4 });
    assert.deepEqual([four.groups.length, four.groups[0].sites, four.groups[0].size.memory_gb, four.fits], [1, 5, 8, true]);
});

test('sites too big for any size on sale get the biggest and say so', () => {
    const result = suggest({ steps: steps.slice(0, 2), weight: 11 });
    assert.deepEqual([result.servers, result.groups[0].size.memory_gb, result.groups[0].tooBig], [1, 8, true]);
});

test('each server gets the size its own sites need, and an empty one the smallest', () => {
    const shape = (input) => suggest(input).groups.map(({ count, sites, size }) => [count, sites, size.memory_gb]);
    assert.deepEqual(shape({ sites: 9, weight: 5.5, chosen: 6 }), [[3, 2, 16], [3, 1, 8]]);
    assert.deepEqual(shape({ sites: 1, chosen: 3 }), [[1, 1, 4], [2, 0, 4]]);
});

test('servers of different sizes are each charged at their own price, fee included', () => {
    const groups = [{ count: 3, costPence: 2000 }, { count: 3, costPence: 1000 }];
    const result = run({ sites: 9, groups, billedBy: 'lifna', fee: { percent: 15, minimum_pence: 200 } });
    assert.deepEqual([result.servers, result.plan.key, result.infrastructure, result.management], [6, 'agency', 9000, 1500]);
    assert.equal(run({ groups: [{ count: 1, costPence: 1000 }, { count: 1, costPence: null }] }).monthly, null);
});

test('staging on its own servers leaves the live ones as they were', () => {
    const shape = (input) => suggest({ staging: true, apart: true, ...input }).groups.map(({ count, sites, staging, size }) => [count, sites, staging, size.memory_gb]);
    assert.deepEqual(shape({ sites: 1 }), [[1, 1, false, 4], [1, 1, true, 4]]);
    assert.deepEqual(shape({ sites: 20 }), [[2, 10, false, 16], [1, 20, true, 16]]);
    assert.deepEqual(shape({ sites: 60, chosen: 5 }), [[5, 12, false, 16], [2, 30, true, 32]]);
    assert.deepEqual(suggest({ sites: 5, apart: true }).groups.length, 1);
});
