(() => {
  "use strict";

  const byId = (id) => document.getElementById(id);
  const button = byId("wpsc-run-lab");
  const result = byId("wpsc-lab-result");
  if (!button || !result) return;
  button.addEventListener("click", async () => {
    button.disabled = true;
    result.textContent = "Running…";
    try {
      const response = await fetch(wpsc_actions.rest_url, {
        headers: { "X-WP-Nonce": wpsc_actions.rest_nonce },
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.message || `HTTP ${response.status}`);
      const fields = data.metrics ? {
        "Performance": data.performance_score == null ? null : data.performance_score + "/100",
        "First contentful paint": data.metrics.fcp_ms,
        "Largest contentful paint": data.metrics.lcp_ms,
        "Speed index": data.metrics.speed_index_ms,
        "Total blocking time": data.metrics.tbt_ms,
        "Layout shift": data.metrics.cls?.toFixed(3),
      } : {
        "HTTP status": String(data.status),
        "Response time": data.total_ms,
        "Response size": (data.bytes / 1024).toFixed(1) + " KB",
        "Cache": data.cache_status || "Unknown",
      };
      const list = document.createElement("dl");
      list.className = "wpsc-capability-grid";
      for (const [label, value] of Object.entries(fields)) {
        const row = document.createElement("div");
        row.className = "wpsc-capability";
        const title = document.createElement("dt");
        title.textContent = label;
        const detail = document.createElement("dd");
        detail.textContent = typeof value === "number" ? Math.round(value) + " ms" : value ?? "—";
        row.append(title, detail);
        list.append(row);
      }
      const raw = document.createElement("details");
      const summary = document.createElement("summary");
      summary.textContent = "Full results";
      const code = document.createElement("pre");
      code.className = "wpsc-code-box";
      code.textContent = JSON.stringify(data, null, 2);
      raw.append(summary, code);
      result.replaceChildren(list, raw);
    } catch (error) {
      result.textContent = `Error: ${error.message}`;
    } finally {
      button.disabled = false;
    }
  });
})();
