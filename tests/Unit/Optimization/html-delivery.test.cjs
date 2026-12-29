// Execute generated loaders in Node with fixed DOM doubles. No browser or network calls.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');

const pages = JSON.parse(execFileSync('php', ['-r', String.raw`
    require 'tests/phpstan-bootstrap.php';
    require WPSC_PLUGIN_DIR . 'autoload.php';
    require 'tests/Framework/WordPress.php';
    $input = '<html><head></head><body><script src="/one.js"></script></body></html>';
    $results = [];
    foreach (['consent', 'idle', 'interaction'] as $strategy) {
        $optimizer = new WPSCache\Optimization\Html\JavaScriptOptimizer([
            'js_delay' => true, 'js_delay_strategy' => $strategy,
            'js_delay_timeout' => $strategy === 'consent' ? 0 : 8000,
        ]);
        $results[$strategy] = $optimizer->process($input);
    }
    WPTestState::$admin = true;
    $results['profile'] = (new WPSCache\Optimization\Html\RenderedCssOptimizer(['css_rendered_profiles' => true]))->process($input);
    echo json_encode($results, JSON_THROW_ON_ERROR);
`], { cwd: resolve(__dirname, '../../..'), encoding: 'utf8' }));

const code = html => html.match(/<script id="wpsc-(?:bootloader|rendered-css-audit)">([\s\S]*?)<\/script>/)[1];
for (const strategy of ['consent', 'idle', 'interaction']) {
    const listeners = new Map(), timers = new Map(), inserted = [];
    function script(id, src, type) {
        return {
            attributes: [{ name: 'id', value: id }, { name: 'onload', value: 'ready()' }],
            nonce: 'retained', dataset: { wpscSrc: src, wpscType: type }, text: src ? '' : 'run()',
            isConnected: true, replaceWith(el) { inserted.push(el); this.isConnected = false; },
        };
    }
    const scripts = [script('one', '/one.js'), script('two', '', 'module'), script('three', '')];
    const page = {
        setTimeout(callback, ms) { timers.set(ms, callback); return ms; },
        clearTimeout(ms) { timers.delete(ms); },
        document: {
            readyState: 'complete',
            querySelectorAll: () => scripts,
            createElement: () => ({
                setAttribute(name, value) { this[name] = value; },
                addEventListener(name, callback) { this[name] = callback; },
            }),
        },
        window: {
            addEventListener(name, callback) { listeners.set(name, callback); },
            removeEventListener(name) { listeners.delete(name); },
            requestIdleCallback(callback) { listeners.set('idle', callback); },
        },
    };
    vm.runInNewContext(code(pages[strategy]), page);
    assert.deepEqual(inserted, []);
    if (strategy === 'consent') {
        assert.equal(timers.size, 0);
        assert.equal(listeners.size, 1);
    } else assert.ok(timers.has(8000));
    const boot = listeners.get({ consent: 'wpsc:consent', idle: 'idle', interaction: 'pointerdown' }[strategy]);
    boot();
    assert.equal(timers.size, 0);
    assert.equal(inserted.length, 1);
    assert.equal(inserted[0].src, '/one.js');
    assert.equal(inserted[0].onload, 'ready()');
    assert.equal(inserted[0].nonce, 'retained');
    inserted[0].error();
    assert.equal(inserted.length, 2);
    assert.equal(inserted[1].type, 'module');
    inserted[1].load();
    boot();
    assert.deepEqual(inserted.map(s => s.id), ['one', 'two', 'three']);
}

let run, request;
const style = (selectorText, cssText) => ({ type: 1, selectorText, cssText });
const page = {
    URL, location: new URL('https://example.test/'),
    CSSRule: { STYLE_RULE: 1, IMPORT_RULE: 3, NAMESPACE_RULE: 10 },
    window: {
        addEventListener(name, callback) { assert.equal(name, 'load'); run = callback; },
        requestIdleCallback(callback) { callback(); },
    },
    document: {
        head: { contains: () => true },
        styleSheets: [{
            ownerNode: { matches: () => false }, href: 'https://example.test/app.css', media: { mediaText: 'all' },
            cssRules: [
                style(':is(.a, .b)', ':is(.a, .b){color:red}'),
                style('.unused', '.unused{color:blue}'),
                { type: 7, cssText: '@keyframes spin{to{opacity:1}}' },
            ],
        }],
        querySelectorAll(selector) {
            if (selector === '.unused') return [];
            assert.equal(selector, ':is(.a, .b)');
            return [{ getBoundingClientRect: () => ({ top: 0, bottom: 10, left: 0, right: 10, width: 10, height: 10 }) }];
        },
    },
    innerHeight: 768, innerWidth: 1024,
    fetch(endpoint, options) { request = { endpoint, ...options }; return Promise.resolve(); },
};
vm.runInNewContext(code(pages.profile), page);
assert.equal(request, undefined);
run();
assert.equal(request.keepalive, undefined);
assert.equal(request.headers['X-WP-Nonce'], 'nonce-wp_rest');
const first = JSON.parse(request.body).sheets[0];
assert.equal(first.critical, ':is(.a, .b){color:red}');
assert.equal(first.used, ':is(.a, .b){color:red}@keyframes spin{to{opacity:1}}');
console.log('Script scheduling and rendered CSS capture passed.');
