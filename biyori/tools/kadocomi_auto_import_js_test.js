'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../assets/js/main.js'), 'utf8');
function setup(target = 2) {
    let now = 0, sequence = 0;
    const timers = new Map(), requests = [], replies = [];
    const element = () => ({textContent: '', disabled: false, dataset: {}, children: [],
        addEventListener(event, handler) { this[event] = handler; },
        appendChild(child) { this.children.push(child); }, replaceChildren() { this.children = []; }});
    const fields = Object.fromEntries(['start', 'stop', 'status', 'current', 'remaining', 'log'].map(key => [key, element()]));
    const counts = ['target', 'processed', 'registered', 'review', 'skipped', 'errors'].map(key => {
        const el = element(); el.dataset.autoCount = key; return el;
    });
    const panel = {dataset: {endpoint: '/auto', csrf: 'csrf', autoTarget: String(target)},
        querySelector(selector) { return fields[selector.slice(11, -1)]; },
        querySelectorAll() { return counts; }};
    const document = {querySelector: selector => selector === '[data-kadocomi-auto]' ? panel : null,
        querySelectorAll: () => [], createElement: element};
    vm.runInNewContext(source, {document, URLSearchParams,
        performance: {now: () => now},
        setTimeout(callback, delay) { const id = ++sequence; timers.set(id, {callback, due: now + delay}); return id; },
        clearTimeout(id) { timers.delete(id); },
        fetch(url, options) {
            assert.equal(options.method, 'POST'); assert.equal(options.body.get('csrf_token'), 'csrf');
            requests.push(options.body.get('action'));
            return new Promise(resolve => replies.push(data => resolve({ok: true, json: async () => ({ok: true, ...data})})));
        }});
    const flush = async () => { for (let i = 0; i < 12; i++) await Promise.resolve(); };
    return {fields, requests, counts, timers, flush,
        async reply(data) { assert.ok(replies.length); replies.shift()(data); await flush(); },
        async advance(ms) {
            now += ms;
            for (const [id, timer] of [...timers]) if (timer.due <= now) { timers.delete(id); timer.callback(); }
            await flush();
        }};
}
(async () => {
    for (const target of [0, 1, 499, 500]) {
        const initial = setup(target);
        assert.equal(initial.counts[0].textContent, String(target), 'preserve PHP target count');
        assert.equal(initial.fields.start.disabled, target === 0, 'initial disabled follows eligibility');
        assert.deepEqual(initial.requests, [], 'initialization never starts requests');
        if (target === 0) {
            await initial.fields.start.click();
            assert.deepEqual(initial.requests, [], 'zero target cannot start');
        }
    }
    let env = setup();
    assert.deepEqual(env.requests, [], 'page load must not start');
    void env.fields.start.click();
    await env.reply({status: 'started', run: 'one', ids: ['KC_1_S', 'KC_2_S']});
    assert.deepEqual(env.requests, ['start', 'process']);
    await env.reply({status: 'registered', external_work_id: 'KC_1_S', message: 'saved', remaining_seconds: 18});
    assert.equal(env.fields.remaining.textContent, '18', 'use server remaining, not 30 after completion');
    await env.advance(17000);
    assert.equal(env.fields.remaining.textContent, '1');
    assert.equal(env.requests.length, 2, 'no early fetch');
    env.fields.stop.click(); await env.reply({status: 'stopped'}); await env.advance(60000);
    assert.deepEqual(env.requests, ['start', 'process', 'stop'], 'stop during wait cancels next candidate');
    assert.equal(env.fields.start.disabled, false);

    env = setup(); void env.fields.start.click();
    await env.reply({status: 'started', run: 'two', ids: ['KC_1_S', 'KC_2_S']});
    env.fields.stop.click();
    assert.deepEqual(env.requests, ['start', 'process'], 'in-flight work finishes before stop POST');
    await env.reply({status: 'review_required', external_work_id: 'KC_1_S', message: '<script>unsafe</script>', remaining_seconds: 25});
    assert.equal(env.fields.log.children[0].textContent, 'KC_1_S：<script>unsafe</script>', 'results written as text');
    await env.reply({status: 'stopped'}); await env.advance(30000);
    assert.deepEqual(env.requests, ['start', 'process', 'stop']);

    env = setup(); void env.fields.start.click();
    await env.reply({status: 'started', run: 'three', ids: ['KC_1_S']});
    await env.reply({status: 'rate_limited', remaining_seconds: 17});
    assert.equal(env.counts.find(el => el.dataset.autoCount === 'processed').textContent, '0');
    await env.advance(17000);
    assert.deepEqual(env.requests, ['start', 'process', 'process']);
    await env.reply({status: 'registered', external_work_id: 'KC_1_S', message: 'saved', remaining_seconds: 30});
    assert.equal(env.fields.status.textContent, '完了しました。');
    assert.equal(env.counts.find(el => el.dataset.autoCount === 'registered').textContent, '1');
    assert.equal(env.fields.start.disabled, true, 'exhausted queue disables start');
    assert.deepEqual(setup().requests, [], 'reload does not resume');

    env = setup(); void env.fields.start.click(); env.fields.stop.click();
    await env.reply({status: 'started', run: 'four', ids: ['KC_1_S']});
    await env.reply({status: 'stopped'});
    assert.deepEqual(env.requests, ['start', 'stop'], 'stop while starting prevents initial fetch');
    console.log('PASS: JS start, countdown, rate-limit retry, stop while starting/waiting/processing, counts, reload.');
})().catch(error => { console.error(error); process.exitCode = 1; });
