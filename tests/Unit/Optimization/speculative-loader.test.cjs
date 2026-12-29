// Run with node tests/Unit/Optimization/speculative-loader.test.cjs. No browser or network calls.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');
const { gzipSync } = require('node:zlib');

const html = execFileSync('php', ['-r', String.raw`
    require 'tests/phpstan-bootstrap.php';
    require WPSC_PLUGIN_DIR . 'autoload.php';
    require 'tests/Framework/WordPress.php';
    require 'tests/Unit/Optimization/tweaks-functions.php';
    WPTestState::$options = ['test_home_path' => '/site', 'permalink_structure' => '/%postname%/'];
    (new WPSCache\Optimization\Navigation\SpeculativeLoader(['speculative_loading' => true]))->boot();
    do_action('wp_footer');
`], { cwd: resolve(__dirname, '../../..'), encoding: 'utf8' });
const source = html.match(/<script id="wpsc-smart-speculation">([\s\S]*?)<\/script>/)[1];
const seen = [];
let timer;
let listener;
const page = {
    location: new URL('https://example.test/site/current/'),
    HTMLScriptElement: { supports: () => false },
    navigator: { connection: { saveData: true } },
    setTimeout(callback, ms) { assert.equal(ms, 200); timer = callback; },
    clearTimeout() { timer = undefined; },
    document: {
        addEventListener(name, callback) { assert.equal(name, 'mouseover'); listener = callback; },
        head: { appendChild(link) { assert.equal(link.rel, 'prefetch'); seen.push(link.href); } },
        createElement(name) { assert.equal(name, 'link'); return {}; },
    },
};

vm.runInNewContext(source, page);
assert.equal(listener, undefined);
page.navigator.connection.saveData = false;
page.HTMLScriptElement.supports = () => true;
vm.runInNewContext(source, page);
assert.equal(listener, undefined);
page.HTMLScriptElement.supports = undefined;
vm.runInNewContext(source, page);

function hover(href, optedOut = false, stillHovered = true) {
    const link = new URL(href, page.location);
    link.matches = () => stillHovered;
    link.closest = () => optedOut;
    listener({ target: { closest: () => link } });
    timer?.();
}

for (const url of [
    '/outside/', 'https://other.test/site/page', '/site/current/', '/site/post?ref=1',
    '/site/blog/#hash', '/site/checkout/pay', '/site/my-account', '/site/wp-admin/edit.php',
    '/site/cart', '/site/add-to-cart', '/site/logout/', '/site/wp-json/',
]) hover(url);
hover('/site/link', true);
hover('/site/link', false, false);
assert.deepEqual(seen, []);
hover('/site/article/');
hover('/site/article/');
assert.deepEqual(seen, ['https://example.test/site/article/']);
for (let i = 0; i < 80; i++) hover('/site/article/' + i);
assert.equal(seen.length, 8);
console.log('Speculation fallback checks passed.', gzipSync(source).length, 'gzip bytes for hover JS.');
