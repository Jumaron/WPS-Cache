(() => {
  "use strict";

  const root = document.querySelector(".wpsc-wrap");
  if (!root) return;

  const { strings } = wpsc_admin;
  const byId = (id) => document.getElementById(id);

  async function ajax(action, values = {}) {
    const body = new URLSearchParams({ action, _ajax_nonce: wpsc_admin.nonce });
    for (const [key, value] of Object.entries(values)) {
      if (Array.isArray(value)) {
        for (const item of value) body.append(`${key}[]`, item);
      } else {
        body.append(key, value);
      }
    }

    const response = await fetch(wpsc_admin.ajax_url, { method: "POST", body });
    const result = await response.json();
    if (!response.ok || !result?.success) {
      const message = typeof result?.data === "string" ? result.data : result?.data?.message;
      throw new Error(message || `Request failed (HTTP ${response.status})`);
    }
    return result.data;
  }

  function setLabel(button, icon, label) {
    const glyph = document.createElement("span");
    glyph.className = `dashicons dashicons-${icon}`;
    glyph.setAttribute("aria-hidden", "true");
    button.replaceChildren(glyph, ` ${label}`);
  }

  function announce(message) {
    let announcer = byId("wpsc-a11y-speak");
    if (!announcer) {
      announcer = document.createElement("div");
      announcer.id = "wpsc-a11y-speak";
      announcer.className = "screen-reader-text";
      announcer.setAttribute("role", "status");
      root.append(announcer);
    }
    announcer.textContent = message;
  }

  function initSidebar() {
    const sidebar = byId("wpsc-sidebar");
    const toggle = root.querySelector("[data-wpsc-sidebar-toggle]");
    const close = root.querySelector("[data-wpsc-sidebar-close]");
    if (!sidebar || !toggle) return;

    const mobile = window.matchMedia("(max-width: 960px)");
    const active = sidebar.querySelector(".wpsc-nav-item.active");
    const setOpen = (open) => {
      document.body.classList.toggle("wpsc-sidebar-open", open);
      sidebar.inert = mobile.matches && !open;
      toggle.setAttribute("aria-expanded", String(open));
      toggle.setAttribute("aria-label", open ? "Close navigation" : "Open navigation");
      if (open) active?.focus({ preventScroll: true });
    };
    setOpen(false);
    if (active && mobile.matches) {
      active.parentElement.scrollTop = Math.max(0, active.offsetTop - sidebar.clientHeight / 2);
    }
    toggle.addEventListener("click", () => {
      setOpen(!document.body.classList.contains("wpsc-sidebar-open"));
    });
    close?.addEventListener("click", () => {
      setOpen(false);
      toggle.focus();
    });
    sidebar.addEventListener("click", (event) => {
      if (event.target.closest(".wpsc-nav-item")) setOpen(false);
    });
    document.addEventListener("keydown", (event) => {
      if (event.key === "Escape" && document.body.classList.contains("wpsc-sidebar-open")) {
        setOpen(false);
        toggle.focus();
      }
    });
    mobile.addEventListener("change", () => setOpen(false));
  }

  function updateSwitch(input) {
    input.setAttribute("aria-checked", String(input.checked));
    const row = input.closest(".wpsc-setting-row");
    if (!row) return;
    row.classList.toggle("is-enabled", input.checked);
    const state = row.querySelector(".wpsc-toggle-state");
    if (state) state.textContent = input.checked ? strings.on : strings.off;
  }

  function initConditions() {
    // Parse once and subscribe only to the inputs that control each group.
    for (const group of root.querySelectorAll("[data-wpsc-conditional]")) {
      let rules;
      try {
        rules = JSON.parse(group.dataset.wpscConditional);
      } catch {
        continue;
      }

      const controls = [];
      const checks = [];
      for (const [key, accepted] of Object.entries(rules)) {
        const inputs = Array.from(document.getElementsByName(`wpsc_settings[${key}]`))
          .filter((input) => input.type !== "hidden");
        if (!inputs.length) continue;
        controls.push(...inputs);
        const first = inputs[0];
        checks.push(() => {
          if (first.type === "checkbox") return accepted.includes(first.checked ? "1" : "0");
          if (first.type === "radio") return inputs.some((item) => item.checked && accepted.includes(item.value));
          return accepted.includes(first.value);
        });
      }
      // A setting on another tab keeps its server-rendered visibility.
      if (!checks.length) continue;

      const any = group.dataset.wpscConditionOperator === "any";
      const update = () => {
        const visible = any ? checks.some((check) => check()) : checks.every((check) => check());
        group.hidden = !visible;
        group.classList.toggle("is-visible", visible);
        group.inert = !visible;
      };
      for (const input of controls) input.addEventListener("change", update);
      update();
    }
  }

  function initForms() {
    for (const input of root.querySelectorAll('input[role="switch"]')) updateSwitch(input);
    root.addEventListener("change", (event) => {
      const input = event.target;
      input.closest("form.wpsc-form")?.classList.add("is-dirty");
      if (input.matches('input[role="switch"]')) updateSwitch(input);
    });
    root.addEventListener("submit", (event) => {
      if (!event.target.matches("form.wpsc-form")) return;
      const button = event.submitter || event.target.querySelector('button[type="submit"]');
      if (!button) return;
      if (button.classList.contains("disabled")) {
        event.preventDefault();
        return;
      }
      button.classList.add("disabled");
      setLabel(button, "update wpsc-spin", button.dataset.loadingText || strings.saving);
    });
  }

  function initConfirmButtons() {
    for (const trigger of document.querySelectorAll(".wpsc-purge-trigger a, .wpsc-confirm-trigger")) {
      trigger.removeAttribute("onclick");
      trigger.addEventListener("click", (event) => {
        if (trigger.classList.contains("disabled") || !confirm(trigger.dataset.confirm || strings.purge_confirm)) {
          event.preventDefault();
          return;
        }
        trigger.classList.add("disabled");
        trigger.style.width = `${trigger.offsetWidth}px`;
        const text = trigger.dataset.loadingText || strings.purging;
        trigger.setAttribute("aria-label", text);
        setLabel(trigger, "update wpsc-spin", "");
      });
    }
  }

  function togglePassword(button) {
    const input = byId(button.getAttribute("aria-controls"));
    if (!input) return;
    const show = input.type === "password";
    input.type = show ? "text" : "password";
    button.title = show ? strings.hide_password : strings.show_password;
    button.setAttribute("aria-label", button.title);
    const icon = button.querySelector(".dashicons");
    icon?.classList.toggle("dashicons-visibility", !show);
    icon?.classList.toggle("dashicons-hidden", show);
  }

  async function copy(button) {
    const target = byId(button.dataset.copyTarget);
    if (!target || button.disabled) return;
    button.disabled = true;
    try {
      await navigator.clipboard.writeText(target.value);
    } catch {
      target.select();
      let copied = false;
      try {
        copied = document.execCommand("copy");
      } catch {
        // Leave the text selected for a manual copy.
      }
      if (!copied) {
        button.disabled = false;
        announce("Copy failed. Copy the selected text manually.");
        return;
      }
    }
    const original = [...button.childNodes];
    button.style.width = `${button.offsetWidth}px`;
    button.classList.replace("wpsc-btn-secondary", "wpsc-btn-primary");
    setLabel(button, "yes", strings.copied);
    announce(strings.copied);
    setTimeout(() => {
      button.disabled = false;
      button.replaceChildren(...original);
      button.style.width = "";
      button.classList.replace("wpsc-btn-primary", "wpsc-btn-secondary");
    }, 2000);
  }

  function initTools() {
    root.addEventListener("click", (event) => {
      const button = event.target.closest("button");
      if (!button) return;
      if (button.matches(".wpsc-password-toggle")) togglePassword(button);
      if (button.matches(".wpsc-copy-trigger")) copy(button);
      if (button.matches(".wpsc-dismiss-btn")) {
        const notice = button.closest(".wpsc-notice");
        notice?.classList.add("is-dismissing");
        setTimeout(() => {
          notice?.remove();
          announce(strings.notice_dismissed);
        }, 300);
      }
    });
  }

  function initPreloader() {
    const button = byId("wpsc-start-preload");
    if (!button) return;
    const container = byId("wpsc-preload-progress");
    const status = byId("wpsc-preload-status");
    const percent = byId("wpsc-preload-percent");
    const bar = byId("wpsc-preload-bar");
    const concurrency = Math.max(1, Math.min(10, Number(wpsc_admin.preload_concurrency) || 2));
    const confirmExit = (event) => {
      event.preventDefault();
      event.returnValue = "";
    };

    button.addEventListener("click", async () => {
      const original = [...button.childNodes];
      window.addEventListener("beforeunload", confirmExit);
      button.disabled = true;
      setLabel(button, "update wpsc-spin", strings.preload_loading);
      container.hidden = false;
      status.textContent = strings.preload_start;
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
        // A shared cursor avoids reindexing large sitemaps after every request.
        const worker = async () => {
          while (next < urls.length) {
            const url = urls[next++];
            try {
              await ajax("wpsc_process_preload_url", { url });
            } catch {
              failed++;
            }
            processed++;
            bar.value = Math.round(processed / urls.length * 100);
            percent.textContent = `${bar.value}%`;
            status.textContent = `Processing ${processed}/${urls.length} (${next - processed} active)`;
          }
        };
        await Promise.all(Array.from({ length: Math.min(concurrency, urls.length) }, worker));
        status.textContent = failed ? `${failed} of ${processed} URLs failed.` : strings.preload_complete;
        if (!failed) setLabel(button, "yes", strings.preload_done);
      } catch (error) {
        status.textContent = `Error: ${error.message}`;
      } finally {
        window.removeEventListener("beforeunload", confirmExit);
        setTimeout(() => {
          button.replaceChildren(...original);
          button.disabled = false;
        }, 1500);
      }
    });
  }

  function initDatabase() {
    const button = byId("wpsc-db-optimize");
    if (!button) return;
    const toggle = byId("wpsc-db-toggle-all");
    const status = byId("wpsc-db-status");
    const inputs = Array.from(root.querySelectorAll(".wpsc-db-checkbox"));
    const selected = () => inputs.filter((item) => item.checked);
    const refresh = () => {
      const count = selected().length;
      const all = count === inputs.length;
      button.disabled = !count || toggle.disabled;
      setLabel(toggle, all ? "dismiss" : "yes", all ? "Deselect All" : "Select All");
    };

    refresh();
    toggle.addEventListener("click", () => {
      const select = !inputs.every((item) => item.checked);
      for (const input of inputs) {
        input.checked = select;
        updateSwitch(input);
      }
      button.form.classList.add("is-dirty");
      refresh();
      announce(select ? "All items selected" : "All items deselected");
    });
    button.form.addEventListener("change", (event) => {
      if (event.target.matches(".wpsc-db-checkbox")) refresh();
    });
    button.addEventListener("click", async () => {
      const items = selected().map((item) => item.dataset.key);
      if (!items.length) return;
      const original = [...button.childNodes];
      button.disabled = true;
      toggle.disabled = true;
      status.textContent = "";
      setLabel(button, "update wpsc-spin", button.dataset.loadingText);
      try {
        const message = await ajax("wpsc_manual_db_cleanup", { items });
        setLabel(button, "yes", "Cleaned!");
        status.classList.remove("is-error");
        status.textContent = message;
        setTimeout(() => window.location.reload(), 1500);
      } catch (error) {
        button.replaceChildren(...original);
        status.classList.add("is-error");
        status.textContent = `Error: ${error.message}`;
        toggle.disabled = false;
        refresh();
      }
    });
  }

  function initImageBulk() {
    const button = byId("wpsc-start-image-bulk");
    if (!button) return;
    const container = byId("wpsc-image-progress");
    const bar = byId("wpsc-image-bar");
    const status = byId("wpsc-image-status");
    const restore = byId("wpsc-restore-image");
    const id = byId("wpsc-restore-image-id");

    const setBusy = (busy) => {
      button.disabled = busy;
      restore.disabled = busy;
      container.hidden = false;
    };

    restore.addEventListener("click", async () => {
      if (!id.value || !id.reportValidity()) return;
      setBusy(true);
      try {
        status.textContent = await ajax("wpsc_image_restore", { id: id.value });
      } catch (error) {
        status.textContent = `Restore error: ${error.message}`;
      } finally {
        setBusy(false);
      }
    });

    button.addEventListener("click", async () => {
      setBusy(true);
      bar.value = 0;
      let processed = 0;
      let failed = 0;
      try {
        for (let page = 1; ; page++) {
          const batch = await ajax("wpsc_image_batch", { page });
          for (const id of batch.ids) {
            try {
              await ajax("wpsc_image_optimize", { id });
            } catch {
              failed++;
            }
            processed++;
            bar.value = batch.total ? Math.round(processed / batch.total * 100) : 100;
            status.textContent = `${processed}/${batch.total}`;
          }
          if (page >= batch.pages) break;
        }
        status.textContent = failed ? `${failed} of ${processed} files failed.` : strings.image_complete;
        bar.value = 100;
      } catch (error) {
        status.textContent = `Error: ${error.message}`;
      } finally {
        setBusy(false);
      }
    });
  }

  function initLabTest() {
    const button = byId("wpsc-run-lab");
    const result = byId("wpsc-lab-result");
    if (!button || !result) return;
    button.addEventListener("click", async () => {
      button.disabled = true;
      result.textContent = "Running…";
      try {
        const response = await fetch(wpsc_admin.rest_url, {
          headers: { "X-WP-Nonce": wpsc_admin.rest_nonce },
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.message || `HTTP ${response.status}`);
        result.textContent = JSON.stringify(data, null, 2);
      } catch (error) {
        result.textContent = `Error: ${error.message}`;
      } finally {
        button.disabled = false;
      }
    });
  }

  initSidebar();
  initForms();
  initConditions();
  initConfirmButtons();
  initTools();
  initPreloader();
  initDatabase();
  initImageBulk();
  initLabTest();
})();
