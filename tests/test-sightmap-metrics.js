'use strict';

// NODE_PATH=/tmp/rentfetch-sync-sightmap-tests/node_modules node --test tests/test-sightmap-metrics.js
// Install the test-only DOM dependency outside WordPress:
// npm install --prefix /tmp/rentfetch-sync-sightmap-tests --no-package-lock jsdom
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');
const script = fs.readFileSync(path.join(__dirname, '../assets/js/rentfetch-sightmap-metrics.js'), 'utf8');
const sdkUrl = 'https://sightmap.com/embed/api.js';
const plainUrl = 'https://sightmap.com/embed/map123?unit_number=201#details';
const unit = { id: '123', unitNumber: '201', price: 0, floorPlan: { id: '45', name: 'A1', bedroomCount: 0, bathroomCount: 1 } };
const tick = async () => { await new Promise(setImmediate); await new Promise(setImmediate); };

function page(t, html = '', options = {}) {
	const dom = new JSDOM(html, { url: 'https://leasing.test:8453/floor-plans/', runScripts: 'outside-only' });
	t.after(() => dom.window.close());
	const window = dom.window;
	const document = window.document;
	const instances = [];
	const calls = [];
	const sdk = { Embed: function (frame) {
		this.frame = frame;
		this.handlers = {};
		this.on = (name, handler) => {
			assert.equal(this.handlers[name], undefined, 'An event must be bound only once per iframe');
			this.handlers[name] = handler;
		};
		this.emit = (name, payload) => this.handlers[name](payload);
		instances.push(this);
	} };
	if (options.preloaded) window.SightMap = sdk;
	if (options.gtag) window.gtag = (...args) => calls.push(args);
	if (options.consent === false) window.rentfetchSightMapMetricsConsent = false;
	if (options.gpc) Object.defineProperty(window.navigator, 'globalPrivacyControl', { value: true });
	if (options.dnt) Object.defineProperty(window.navigator, 'doNotTrack', { value: '1' });
	window.eval(script);
	return {
		window, document, instances, calls,
		async load() {
			window.SightMap = sdk;
			document.querySelector(`script[src="${sdkUrl}"]`).dispatchEvent(new window.Event('load'));
			await tick();
		}
	};
}

test('no SDK or analytics queue on pages without maps; unrelated hosts and paths stay untouched', async t => {
	const sources = ['https://example.com/embed/a', 'https://sightmap.com.evil.test/embed/a', 'http://sightmap.com/embed/a', 'https://sightmap.com:444/embed/a', 'https://sightmap.com/embed/api.js', 'https://sightmap.com/other/a'];
	const p = page(t, sources.map(src => `<iframe src="${src}"></iframe>`).join(''));
	await tick();
	assert.equal(p.window.rentfetchSightMapMetrics.sdk, 'idle');
	assert.equal(p.document.scripts.length, 0);
	assert.equal(p.window.dataLayer, undefined);
	assert.deepEqual([...p.document.querySelectorAll('iframe')].map(frame => frame.getAttribute('src')), sources);
});

test('one SDK serves multiple maps; IDs remain unique and existing parameters survive', async t => {
	const p = page(t, `<div id="rentfetch-sightmap-1"></div><iframe id="custom-map" src="${plainUrl}"></iframe><iframe id="shared" src="${plainUrl}"></iframe><iframe id="shared" src="${plainUrl}"></iframe><iframe src="${plainUrl}"></iframe>`);
	assert.equal(p.document.querySelectorAll(`script[src="${sdkUrl}"]`).length, 1);
	assert.equal(p.document.querySelector('iframe').src, plainUrl, 'Wait for SDK before enabling/reloading active map');
	await p.load();
	const frames = [...p.document.querySelectorAll('iframe')];
	assert.equal(frames[0].id, 'custom-map');
	assert.equal(new Set([...p.document.querySelectorAll('[id]')].map(node => node.id)).size, 5);
	for (const frame of frames) {
		const url = new URL(frame.src);
		assert.equal(url.searchParams.get('enable_api'), '1');
		assert.equal(url.searchParams.get('origin'), 'https://leasing.test:8453');
		assert.equal(url.searchParams.get('unit_number'), '201');
		assert.equal(url.hash, '#details');
	}
	assert.equal(p.instances.length, 4);
	const before = frames.map(frame => frame.src);
	p.window.rentfetchSightMapMetrics.refresh();
	p.window.eval(script);
	await tick();
	assert.equal(p.instances.length, 4, 'Repeated scans and script execution must not duplicate listeners');
	assert.deepEqual(frames.map(frame => frame.src), before);
});

test('late popup insertion, deferred sources and src changes are detected without eager loading', async t => {
	const p = page(t);
	const popup = p.document.createElement('div');
	popup.innerHTML = `<iframe data-src="${plainUrl}" data-lazy-src="${plainUrl}"></iframe>`;
	p.document.body.appendChild(popup);
	await tick();
	const frame = popup.querySelector('iframe');
	assert.equal(p.document.scripts.length, 1, 'A deferred map can prepare the SDK without loading map content');
	assert.equal(frame.getAttribute('src'), null);
	assert.equal(frame.getAttribute('data-src'), plainUrl, 'Wait for SDK before enabling deferred API');
	await p.load();
	assert.equal(frame.getAttribute('src'), null, 'Preparing lazy URLs must not load the iframe');
	assert.equal(new URL(frame.getAttribute('data-src')).searchParams.get('enable_api'), '1');
	assert.equal(new URL(frame.getAttribute('data-lazy-src')).searchParams.get('origin'), 'https://leasing.test:8453');
	frame.src = frame.getAttribute('data-src');
	await tick();
	assert.equal(p.instances.length, 1);
	frame.src = 'https://sightmap.com/embed/second?floor=2';
	await tick();
	assert.equal(new URL(frame.src).searchParams.get('floor'), '2');
	assert.equal(new URL(frame.src).searchParams.get('enable_api'), '1');
	assert.equal(p.instances.length, 1);
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.window.dataLayer[0].sightmap_id, 'second');
});

test('GA gets bounded event context, direct or enveloped payloads, and no raw URLs or inventory', async t => {
	const p = page(t, `<div data-rentfetch-property-id="property-1" data-rentfetch-property-name="Park"><iframe src="${plainUrl}"></iframe></div>`, { preloaded: true, gtag: true });
	await tick();
	const payload = { unit, applyUrl: 'https://apply.test/?email=private@example.test', unknown: 'not forwarded' };
	p.instances[0].emit('metrics.unitDetails.apply.click', { name: 'metrics.unitDetails.apply.click', data: payload });
	const [command, name, params] = p.calls[0];
	assert.equal(command, 'event');
	assert.equal(name, 'sightmap_unitDetails_apply_click');
	assert.equal(params.unit_id, '123');
	assert.equal(params.unit_price, 0);
	assert.equal(params.bedrooms, 0);
	assert.equal(params.floorplan_name, 'A1');
	assert.equal(params.property_id, 'property-1');
	assert.equal(params.property_name, 'Park');
	assert.equal(params.applyUrl, undefined);
	assert.equal(params.unknown, undefined);
	assert.equal(p.window.dataLayer, undefined, 'Do not double-send through GTM when gtag exists');
	p.instances[0].emit('metrics.calculator.apply.click', { ...payload, applyLabel: 'x'.repeat(200) });
	assert.equal(p.calls[1][1], 'sightmap_calculator_apply_click');
	assert.equal(p.calls[1][2].sightmap_event, 'metrics.calculator.apply.click');
	assert.equal(p.calls[1][2].cta_label.length, 100);
	p.instances[0].emit('metrics.unitMatches.impression', { units: [unit, unit] });
	assert.equal(p.calls[2][2].unit_count, 2);
	assert.equal(p.calls[2][2].units, undefined);
});

test('GTM queue preserves existing entries and detects analytics installed after initialization', async t => {
	const p = page(t, `<iframe src="${plainUrl}"></iframe>`, { preloaded: true });
	p.window.dataLayer = [{ event: 'existing' }];
	await tick();
	p.instances[0].emit('metrics.filters.change', { filters: [
		{ label: 'Bedrooms', previousSelectedOptions: [{ label: 'Any' }], selectedOptions: [{ label: '2' }] },
		{ label: 'Bathrooms', previousSelectedOptions: [{ label: 'Any' }], selectedOptions: [{ label: 'Any' }] }
	] });
	assert.equal(p.window.dataLayer.length, 2);
	assert.equal(p.window.dataLayer[1].event, 'sightmap_filters_change');
	assert.equal(p.window.dataLayer[1].filter_name, 'Bedrooms');
	assert.equal(p.window.dataLayer[1].filter_value, '2');
	p.window.gtag = (...args) => p.calls.push(args);
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 1);
	assert.equal(p.window.dataLayer.length, 2);
});

test('removed maps cannot send; reinserting the same iframe reuses its listeners', async t => {
	const p = page(t, `<iframe src="${plainUrl}"></iframe>`, { preloaded: true, gtag: true });
	await tick();
	const frame = p.document.querySelector('iframe');
	frame.remove();
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 0);
	p.document.body.appendChild(frame);
	await tick();
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 1);
	assert.equal(p.instances.length, 1);
});

for (const options of [{ consent: false }, { gpc: true }, { dnt: true }]) {
	test(`privacy preference prevents SDK loading and iframe changes: ${JSON.stringify(options)}`, async t => {
		const p = page(t, `<iframe src="${plainUrl}"></iframe>`, options);
		await tick();
		assert.equal(p.document.scripts.length, 0);
		assert.equal(p.document.querySelector('iframe').src, plainUrl);
	});
}

test('per-map opt-out and consent changes block forwarding, even with an existing SDK', async t => {
	const optedOut = `${plainUrl.split('#')[0]}&disable_tracking`;
	const p = page(t, `<iframe src="${optedOut}"></iframe>`, { preloaded: true, gtag: true });
	await tick();
	assert.equal(p.instances.length, 0);
	const frame = p.document.querySelector('iframe');
	frame.src = plainUrl;
	await tick();
	p.window.rentfetchSightMapMetrics.setConsent(false);
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 0);
	p.window.rentfetchSightMapMetrics.setConsent(true);
	await tick();
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 1);
	frame.src = optedOut;
	p.instances[0].emit('metrics.unitMap.unit.click', { unit });
	assert.equal(p.calls.length, 1);
});

test('reuse a loading SDK script; a replaced or detached iframe is not configured after SDK load', async t => {
	const p = page(t, `<script src="${sdkUrl}"></script><iframe src="${plainUrl}"></iframe>`);
	assert.equal(p.document.scripts.length, 1);
	const frame = p.document.querySelector('iframe');
	frame.src = 'https://other.test/';
	await p.load();
	assert.equal(frame.src, 'https://other.test/');
	assert.equal(p.instances.length, 0);
});

test('blocked SDK fails quietly without altering the active map or retrying on mutations', async t => {
	const p = page(t, `<iframe src="${plainUrl}"></iframe>`);
	p.document.querySelector('script').dispatchEvent(new p.window.Event('error'));
	await tick();
	p.window.rentfetchSightMapMetrics.refresh();
	await tick();
	assert.equal(p.window.rentfetchSightMapMetrics.sdk, 'failed');
	assert.equal(p.instances.length, 0);
	assert.equal(p.document.scripts.length, 0);
	assert.equal(p.document.querySelector('iframe').src, plainUrl);
});

test('SDK timeout leaves the map usable', async t => {
	const dom = new JSDOM(`<iframe src="${plainUrl}"></iframe>`, { url: 'https://leasing.test/', runScripts: 'outside-only' });
	t.after(() => dom.window.close());
	let timeout;
	dom.window.setTimeout = callback => { timeout = callback; return 1; };
	dom.window.clearTimeout = () => {};
	dom.window.eval(script);
	timeout();
	await tick();
	assert.equal(dom.window.rentfetchSightMapMetrics.sdk, 'failed');
	assert.equal(dom.window.document.querySelector('iframe').src, plainUrl);
});

test('analytics tag exceptions and malformed optional payloads cannot interrupt SDK event dispatch', async t => {
	const p = page(t, `<iframe src="${plainUrl}"></iframe>`, { preloaded: true });
	await tick();
	p.window.gtag = () => { throw new Error('broken third-party tag'); };
	assert.doesNotThrow(() => p.instances[0].emit('metrics.unitDetails.apply.click', { unit }));
	assert.doesNotThrow(() => p.instances[0].emit('metrics.filters.change', { filters: [null] }));
});

test('current vendor SDK message contract forwards events from the correct iframe', { skip: !process.env.SIGHTMAP_SDK_PATH }, async t => {
	const dom = new JSDOM(`<iframe src="${plainUrl}"></iframe><iframe src="https://sightmap.com/embed/other"></iframe>`, { url: 'https://leasing.test/', runScripts: 'outside-only' });
	t.after(() => dom.window.close());
	const window = dom.window;
	window.eval(fs.readFileSync(process.env.SIGHTMAP_SDK_PATH, 'utf8'));
	window.eval(script);
	await tick();
	const frame = window.document.querySelector('iframe');
	window.dispatchEvent(new window.MessageEvent('message', {
		origin: 'https://sightmap.com', source: frame.contentWindow,
		data: { type: 'event', name: 'metrics.unitMap.unit.click', data: { name: 'metrics.unitMap.unit.click', data: { unit } } }
	}));
	assert.equal(window.dataLayer.length, 1, 'Second iframe must not forward the first iframe’s event');
	assert.equal(window.dataLayer[0].event, 'sightmap_unitMap_unit_click');
	assert.equal(window.dataLayer[0].unit_id, '123');
});
