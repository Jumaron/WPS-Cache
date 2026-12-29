// Run with node tests/Unit/Cache/fragment.test.cjs. No browser or network calls.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');
const { gzipSync } = require('node:zlib');

async function test(plain) {
    const html = execFileSync('php', ['-r', String.raw`
        namespace WPSCache\Cache\Fragment;
        require 'tests/phpstan-bootstrap.php';
        require 'tests/Framework/WordPress.php';
        require WPSC_PLUGIN_DIR . 'autoload.php';
        function rest_url($path) {
            return $GLOBALS['argv'][1] === 'plain' ? \home_url('/?rest_route=' . rawurlencode('/' . $path)) : \rest_url($path);
        }
        echo FragmentCache::placeholder('inventory');
        echo FragmentCache::placeholder('other');
        (new FragmentEndpoint(new \WPSCache\Config\Settings(['fragment_hole_punch' => true])))->renderLoader();
    `, plain ? 'plain' : 'pretty'], { cwd: resolve(__dirname, '../../..'), encoding: 'utf8' });
    const source = html.match(/<script id="wpsc-fragment-loader">([\s\S]+?)<\/script>/)[1];
    const [url, failed] = [...html.matchAll(/data-wpsc-fragment="([^"]+)"/g)].map(match => match[1]);
    const elements = [url, url, failed, url.replace('example.test', 'wrong.test'), url + '&extra=1', '/unrelated']
        .map(wpscFragment => ({dataset: {wpscFragment}, innerHTML: 'fallback'}));
    const calls = [];
    const fetch = async (target, options) => {
        calls.push(target);
        assert.equal(options.mode, 'same-origin');
        assert.equal(options.credentials, 'omit');
        assert.equal(options.redirect, 'error');
        assert.equal(options.cache, 'no-store');
        return {ok: target !== failed, json: async () => ({html: 'available'})};
    };
    vm.runInNewContext(source, {fetch, document: {querySelectorAll: () => elements}});
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(calls, [url, failed]);
    assert.deepEqual(elements.map(el => el.innerHTML), ['available', 'available', 'fallback', 'fallback', 'fallback', 'fallback']);
    assert.ok(source.includes('wps-cache'), 'Must be exempt from delayed inline execution');
    console.log(plain ? 'Plain permalinks' : 'Pretty permalinks', 'passed with', gzipSync(source).length, 'gzip bytes.');
}

Promise.all([test(false), test(true)]).catch(error => { console.error(error); process.exitCode = 1; });
