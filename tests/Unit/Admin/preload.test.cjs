const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const script = fs.readFileSync(path.join(__dirname, "../../../WPS-Cache/assets/js/dashboard.js"), "utf8");

async function preload(concurrency, respond) {
  const elements = {};
  const urls = Array.from({ length: 19 }, (_, i) => "/page-" + i);
  const errors = [];
  const node = id => elements[id] ||= {
    dataset: { concurrency, batch: 8 },
    childNodes: [],
    addEventListener(event, callback) { this[event] = callback; },
    querySelector() { return this; },
    replaceChildren() {},
    append(item) { errors.push(item.textContent); },
  };
  const button = node("wpsc-start-preload");
  const stop = node("wpsc-stop-preload");
  const ajax = async (action, data) => {
    if (action === "wpsc_get_preload_urls") return urls;
    assert.equal(action, "wpsc_process_preload_url");
    return respond(data.urls, stop);
  };
  vm.runInNewContext(script, {
    document: { getElementById: node, createElement: () => ({}) },
    window: { addEventListener() {}, removeEventListener() {} },
    wpsc_actions: { preload_complete: "Complete" }, wpsc_admin: { ajax },
    setTimeout: fn => fn(),
  });
  await button.click();
  assert.ok(stop.hidden && !button.disabled);
  return { status: node("wpsc-preload-status").textContent, errors, urls };
}

(async () => {
  const seen = [];
  const partial = await preload(2, batch => {
    assert.ok(batch.length <= 8);
    seen.push(...batch.slice(0, 3));
    return batch.slice(0, 3).map(url => url === "/page-4" ? "HTTP 404" : "");
  });
  assert.deepEqual(seen.sort(), partial.urls.sort());
  assert.equal(partial.status, "1 of 19 URLs failed.");
  assert.deepEqual(partial.errors, ["/page-4 — HTTP 404"]);

  const stopped = await preload(1, (batch, stop) => {
    stop.click();
    return [""];
  });
  assert.equal(stopped.status, "Stopped after 1 of 19 URLs. 0 failed.");
  const invalid = await preload(1, () => []);
  assert.equal(invalid.status, "19 of 19 URLs failed.");
  assert.equal(invalid.errors.length, 11);
  console.log("Preload continuation, per-page errors, stop and malformed responses passed.");
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
