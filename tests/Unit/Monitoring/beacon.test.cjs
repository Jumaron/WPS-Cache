// Run with node tests/Unit/Monitoring/beacon.test.cjs. No browser or network calls.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');
const { gzipSync } = require('node:zlib');

const html = execFileSync('php', ['-r', String.raw`
    require 'tests/phpstan-bootstrap.php';
    require 'tests/Framework/WordPress.php';
    require WPSC_PLUGIN_DIR . 'autoload.php';
    (new WPSCache\Monitoring\PerformanceMonitor(new WPSCache\Config\Settings(['rum_enable' => true])))->renderBeacon();
`], { cwd: resolve(__dirname, '../../..'), encoding: 'utf8' });
const source = html.match(/<script id="wpsc-rum">([\s\S]+?)<\/script>/)[1];

function visit(chance = 0, supported = ['layout-shift', 'largest-contentful-paint', 'event']) {
    const messages = [];
    const page = new EventTarget();
    const document = new EventTarget();
    document.images = [];
    document.hidden = false;
    const queue = [];
    let active = false;
    class PerformanceObserver {
        static supportedEntryTypes = supported;
        observe() { active = true; }
        takeRecords() { return queue.splice(0); }
        disconnect() { active = false; }
    }
    vm.runInNewContext(source, {
        Blob, Math: { max: Math.max, min: Math.min, floor: Math.floor, random: () => chance },
        window: { PerformanceObserver }, PerformanceObserver,
        document, addEventListener: page.addEventListener.bind(page),
        innerWidth: 800, innerHeight: 600, scrollY: 0,
        getComputedStyle: () => ({ visibility: 'visible' }),
        location: { origin: 'https://example.test', pathname: '/article/' },
        performance: { getEntriesByType: () => [{ responseStart: 55, startTime: 5 }] },
        navigator: { sendBeacon: (url, blob) => messages.push(blob) },
    });
    return {
        document, queue, messages, active: () => active,
        load() { page.dispatchEvent(new Event('load')); },
        hide() {
            document.hidden = true;
            document.dispatchEvent(new Event('visibilitychange'));
            page.dispatchEvent(new Event('pagehide'));
        },
    };
}

(async () => {
    const skipped = visit(.8);
    skipped.hide();
    assert.equal(skipped.active(), false);
    assert.equal(skipped.messages.length, 0);

    const page = visit();
    let reads = 0;
    page.document.images = Array.from({ length: 500 }, (_, i) => ({
        src: i ? 'https://example.test/file' + i + '.jpg?private=1' : 'https://elsewhere.test/skip',
        getBoundingClientRect() {
            reads++;
            return { width: 32, height: 32, top: 0, left: 0, bottom: 32, right: 32 };
        },
    }));
    page.load();
    assert.equal(reads, 20);
    assert.equal(page.messages.length, 0);
    const shift = (startTime, value, hadRecentInput = false) => ({ entryType: 'layout-shift', startTime, value, hadRecentInput });
    const interaction = (interactionId, duration) => ({ entryType: 'event', interactionId, duration });
    page.queue.push(
        { entryType: 'largest-contentful-paint', startTime: 720, url: 'https://example.test/main.jpg?key=private' },
        shift(500, .03), shift(600, .04), shift(650, .9, true), shift(1800, .05),
        interaction(0, 1000), interaction(1, 200), interaction(1, 320), interaction(2, 128),
    );
    for (let i = 3; i <= 50; i++) page.queue.push(interaction(i, 24));
    page.hide();
    assert.equal(page.active(), false);
    assert.equal(page.messages.length, 1);
    const sample = JSON.parse(await page.messages[0].text());
    assert.equal(sample.lcp, 720);
    assert.equal(sample.lcp_url, 'https://example.test/main.jpg');
    assert.equal(sample.inp, 128);
    assert.equal(sample.cls, .07);
    assert.equal(sample.ttfb, 50);
    assert.equal(sample.above_fold.length, 20);
    assert.doesNotMatch(JSON.stringify(sample), /private|elsewhere/);

    const stable = visit();
    stable.hide();
    const quiet = JSON.parse(await stable.messages[0].text());
    assert.equal(quiet.cls, 0);
    assert.equal(quiet.inp, undefined);
    const unsupported = visit(0, []);
    unsupported.hide();
    assert.equal(JSON.parse(await unsupported.messages[0].text()).cls, undefined);
    console.log(`Beacon checks passed. Rendered ${Buffer.byteLength(html)} bytes, ${gzipSync(html).length} gzip bytes.`);
})();
