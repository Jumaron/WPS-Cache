// Compare observable values before and after the PHP transformation. No network or browser.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { resolve } = require('node:path');
const vm = require('node:vm');

const scripts = [
    'const ratio = 6 / /x/.test("x"); // comment\nratio;',
    'function f() { return /*! license */ 3; } f();',
    'function f() { return /*\n*/ 4; } f();',
    'let a = 1, b = 2; a + ++b + +a;',
    'let a = 1, b = 2; a - --b - -a;',
    'const x = 1 .toString(); x + " // string  " + 2;',
    'const re = /[a/b]+  spaces/g; re.test("aa  spaces");',
    '/[a/b]+/ instanceof RegExp; // comment',
    'const y = 2; const msg = `hello  world`; msg + y;',
    'const y = 2; const msg = `hello ${`name ${y}`}`; msg;',
    'let x = 4; if (x) /a  b/.test("a  b");',
    'const words = ["1", "2"];\nwords.map(x => +x).join(",");',
    'let x = 1; // comment\u2028x += 2; x;',
    'let x = 1; function f(){ return\nx; } f();',
    'const s = "foo\\\r\n   bar"; s;',
    'let n = 0; for (const x of /a  b/.exec("a  b")) n += x.length; n;',
];
const minified = JSON.parse(execFileSync('php', ['-r', String.raw`
    require 'tests/phpstan-bootstrap.php';
    require WPSC_PLUGIN_DIR . 'autoload.php';
    $module = new WPSCache\Optimization\Assets\JsMinifier([]);
    $scripts = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    echo json_encode(array_map($module->compact(...), $scripts), JSON_THROW_ON_ERROR);
`], { cwd: resolve(__dirname, '../../..'), input: JSON.stringify(scripts), encoding: 'utf8' }));
for (const [index, original] of scripts.entries()) {
    const actual = minified[index];
    assert.equal(vm.runInNewContext(actual), vm.runInNewContext(original), actual);
}
assert.ok(minified.filter((result, index) => result.length < scripts[index].length).length >= 10);
console.log('JavaScript minification behavior passed for', scripts.length, 'fixtures.');
