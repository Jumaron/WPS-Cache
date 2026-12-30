(() => {
  "use strict";

  const byId = (id) => document.getElementById(id);
  const { ajax } = wpsc_admin;
  const button = byId("wpsc-start-preload");
  if (!button) return;
  const container = byId("wpsc-preload-progress");
  const status = byId("wpsc-preload-status");
  const percent = byId("wpsc-preload-percent");
  const bar = byId("wpsc-preload-bar");
  const stop = byId("wpsc-stop-preload");
  let stopping = false;
  stop.addEventListener("click", () => {
    stopping = true;
    stop.disabled = true;
    status.textContent = "Finishing active requests…";
  });
  const errors = byId("wpsc-preload-errors");
  const list = errors.querySelector("ul");
  const concurrency = Math.max(1, Math.min(10, Number(button.dataset.concurrency) || 2));
  const confirmExit = (event) => {
    event.preventDefault();
    event.returnValue = "";
  };

  button.addEventListener("click", async () => {
    const original = [...button.childNodes];
    window.addEventListener("beforeunload", confirmExit);
    button.disabled = true;
    stopping = false;
    stop.disabled = false;
    stop.hidden = false;
    button.textContent = wpsc_actions.preload_loading;
    container.hidden = false;
    errors.hidden = true;
    errors.open = false;
    list.replaceChildren();
    status.textContent = wpsc_actions.preload_start;
    bar.value = 0;
    percent.textContent = "0%";

    try {
      const urls = await ajax("wpsc_get_preload_urls");
      if (!Array.isArray(urls)) throw new Error("Invalid URL list.");
      if (!urls.length) {
        status.textContent = "No URLs found.";
        return;
      }

      let next = 0;
      let processed = 0;
      let failed = 0;
      status.textContent = `Processing 0/${urls.length}`;
      const size = Math.max(1, Number(button.dataset.batch) || 1);
      const finish = (url, error) => {
        if (error) {
          failed++;
          if (failed <= 10) {
            const item = document.createElement("li");
            item.textContent = `${url} — ${error}`;
            list.append(item);
            errors.hidden = false;
          } else if (failed === 11) {
            const more = document.createElement("li");
            more.textContent = "Showing the first 10 failures.";
            list.append(more);
          }
        }
        processed++;
        bar.value = Math.round(processed / urls.length * 100);
        percent.textContent = `${bar.value}%`;
        if (!stopping) status.textContent = `Processing ${processed}/${urls.length}`;
      };
      const worker = async () => {
        while (!stopping && next < urls.length) {
          const batch = urls.slice(next, next + size);
          next += batch.length;
          while (!stopping && batch.length) {
            try {
              const results = await ajax("wpsc_process_preload_url", { urls: batch });
              if (!Array.isArray(results) || !results.length || results.length > batch.length ||
                  results.some(error => typeof error !== "string")) {
                throw new Error("Invalid preload results.");
              }
              // Slow pages can end the server's time slice early.
              for (const error of results) finish(batch.shift(), error);
            } catch (error) {
              for (const url of batch) finish(url, error.message);
              break;
            }
          }
        }
      };
      await Promise.all(Array.from({ length: Math.min(concurrency, urls.length) }, worker));
      if (stopping && processed < urls.length) {
        status.textContent = `Stopped after ${processed} of ${urls.length} URLs. ${failed} failed.`;
        return;
      }
      status.textContent = failed ? `${failed} of ${processed} URLs failed.` : wpsc_actions.preload_complete;
      if (!failed) button.textContent = wpsc_actions.preload_done;
    } catch (error) {
      status.textContent = `Error: ${error.message}`;
    } finally {
      stop.hidden = true;
      window.removeEventListener("beforeunload", confirmExit);
      setTimeout(() => {
        button.replaceChildren(...original);
        button.disabled = false;
      }, 1500);
    }
  });
})();
