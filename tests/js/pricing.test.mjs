import assert from 'node:assert/strict';
import test from 'node:test';
import { estimate, formatPence, launchNote, recommendPlan, toPence, wholeNumber } from '../../resources/js/lib/pricing.js';

const plans = [
    { key: 'starter', servers: 1, price_pence: 1500 },
    { key: 'professional', servers: 5, price_pence: 3500 },
    { key: 'agency', servers: 15, price_pence: 7500 },
];
const run = (input) => estimate({ plans, sites: 1, servers: 1, costPence: 800, billedBy: 'provider', fee: null, ...input });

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

test('empty, negative and wrong input never becomes an amount', () => {
    for (const value of ['', '-1', 'abc', '1e5']) assert.equal(toPence(value), null, value);
    assert.equal(toPence('8.50'), 850);
    assert.equal(toPence('0'), 0);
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
