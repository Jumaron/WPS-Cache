(() => {
  "use strict";

  const root = document.querySelector(".wpsc-wrap");
  if (!root) return;

  const { strings } = wpsc_admin;
  const byId = (id) => document.getElementById(id);

  wpsc_admin.ajax = async function(action, values = {}) {
    const body = new URLSearchParams({ action, _ajax_nonce: wpsc_actions.nonce });
    for (const [key, value] of Object.entries(values)) {
      if (Array.isArray(value)) {
        for (const item of value) body.append(`${key}[]`, item);
      } else {
        body.append(key, value);
      }
    }

    const response = await fetch(wpsc_actions.ajax_url, { method: "POST", body });
    const result = await response.json().catch(() => null);
    if (result === -1 || response.status === 401) {
      throw new Error("Your session expired. Reload this page and try again.");
    }
    if (!response.ok || !result?.success) {
      const message = typeof result?.data === "string" ? result.data : result?.data?.message;
      throw new Error(message || (response.ok ? "WordPress returned an unexpected response." : `Request failed (HTTP ${response.status})`));
    }
    return result.data;
  };

  function setLabel(button, icon, label) {
    const glyph = document.createElement("span");
    glyph.className = `dashicons dashicons-${icon}`;
    glyph.setAttribute("aria-hidden", "true");
    button.replaceChildren(glyph, ` ${label}`);
  }

  function showPending(button, label) {
    const original = [...button.childNodes];
    const aria = button.getAttribute("aria-label");
    const width = button.style.width;
    button.classList.add("disabled");
    if (button.matches("a")) {
      button.style.width = `${button.offsetWidth}px`;
      button.setAttribute("aria-label", label);
    }
    setLabel(button, "update wpsc-spin", button.matches("a") ? "" : label);
    // History navigation can restore the page without running its scripts again.
    window.addEventListener("pageshow", () => {
      button.classList.remove("disabled");
      button.style.width = width;
      if (aria === null) button.removeAttribute("aria-label");
      else button.setAttribute("aria-label", aria);
      button.replaceChildren(...original);
    }, { once: true });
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

  function initNavigation() {
    const sidebar = byId("wpsc-sidebar");
    const toggle = root.querySelector("[data-wpsc-sidebar-toggle]");
    const search = byId("wpsc-search");
    const mobile = matchMedia("(max-width: 1080px)");
    const links = [...sidebar.querySelectorAll("a")];
    const keywords = links.map(link => link.textContent.trim().toLowerCase() + " " + link.dataset.terms);
    const groups = sidebar.querySelectorAll(".wpsc-nav-group");
    const empty = sidebar.querySelector(".wpsc-no-results");
    const isOpen = () => root.classList.contains("wpsc-open");
    const setOpen = (open) => {
      root.classList.toggle("wpsc-open", open);
      toggle.setAttribute("aria-expanded", String(open));
      root.querySelector("main").inert = open;
      if (open) sidebar.querySelector("button").focus();
      else if (mobile.matches) toggle.focus();
    };
    toggle.addEventListener("click", () => setOpen(!isOpen()));
    toggle.disabled = false;
    for (const close of root.querySelectorAll("[data-wpsc-sidebar-close]")) {
      close.addEventListener("click", () => setOpen(false));
    }
    mobile.addEventListener("change", () => {
      if (!mobile.matches && isOpen()) setOpen(false);
    });
    const filter = () => {
      const term = search.value.toLowerCase().trim();
      const words = term.split(/\s+/);
      links.forEach((link, index) => {
        link.hidden = !words.every(word => keywords[index].includes(word));
      });
      for (const group of groups) group.hidden = !!term;
      empty.hidden = links.some(link => !link.hidden);
    };
    search.addEventListener("input", filter);
    search.addEventListener("keydown", event => {
      const first = links.find(link => !link.hidden);
      if (event.key === "Enter") first?.click();
      if (event.key === "ArrowDown" && first) {
        event.preventDefault();
        first.focus();
      }
    });
    document.addEventListener("keydown", event => {
      if (event.key === "/" && !event.altKey && !event.ctrlKey && !event.metaKey &&
          !event.target.matches("input,textarea,select") && !event.target.isContentEditable) {
        event.preventDefault();
        if (mobile.matches) setOpen(true);
        search.focus();
      }
      if (event.key === "Escape") {
        if (sidebar.contains(event.target) && search.value) {
          event.preventDefault();
          search.value = "";
          filter();
          search.focus();
        } else if (isOpen()) setOpen(false);
      }
      if (event.key === "Tab" && isOpen()) {
        const first = sidebar.querySelector("button");
        const last = links.findLast(link => !link.hidden) || search;
        if (event.target === (event.shiftKey ? first : last)) {
          event.preventDefault();
          (event.shiftKey ? last : first).focus();
        }
      }
    });
    const jump = root.querySelector(".wpsc-jump");
    const sections = root.querySelectorAll(".wpsc-section");
    if (jump && sections.length > 1) {
      sections.forEach((section, index) => {
        jump.add(new Option(section.querySelector("h2").textContent, index));
      });
      jump.hidden = false;
      jump.addEventListener("change", () => {
        const section = sections[jump.value];
        if (!section) return;
        section.tabIndex = -1;
        section.focus({ preventScroll: true });
        section.scrollIntoView();
        jump.value = "";
      });
    }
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
      const fields = group.querySelectorAll("input[type=url],input[type=number],[data-requires-parent]");
      const update = () => {
        const visible = any ? checks.some((check) => check()) : checks.every((check) => check());
        group.hidden = !visible;
        group.classList.toggle("is-visible", visible);
        group.inert = !visible;
        // Invalid hidden fields cannot receive focus. Omit them to retain the
        // saved value. Dependent switches still submit their hidden "0" input.
        for (const field of fields) {
          field.disabled = false;
          if (field.closest(".wpsc-conditional[hidden]")) {
            field.disabled = field.hasAttribute("data-requires-parent") || !field.validity.valid;
          }
        }
      };
      for (const input of controls) input.addEventListener("change", update);
      group.closest("form").addEventListener("reset", () => setTimeout(update, 0));
      window.addEventListener("pageshow", event => { if (event.persisted) update(); });
      update();
    }
  }

  function initForms() {
    const settings = root.querySelector(".wpsc-settings");
    if (settings) {
      const reset = settings.querySelector('[type="reset"]');
      const status = settings.querySelector(".wpsc-change-status");
      const footer = settings.querySelector(".wpsc-sticky-footer");
      const controls = [...settings.querySelectorAll("input:not([type=hidden]),textarea")];
      const changed = input => !input.disabled && (input.matches("[type=checkbox],[type=radio]")
        ? input.checked !== input.defaultChecked
        : input.value !== input.defaultValue);
      const revealField = () => {
        const field = document.activeElement;
        if (!settings.classList.contains("is-dirty") || !field?.matches(".wpsc-settings :is(input,textarea)")) return;
        const edge = footer.getBoundingClientRect().top;
        if (edge < innerHeight && field.getBoundingClientRect().bottom > edge - 8) {
          field.scrollIntoView({ block: "nearest" });
        }
      };
      const sync = () => {
        const dirty = controls.some(changed);
        if (settings.classList.contains("is-dirty") === dirty) return;
        settings.classList.toggle("is-dirty", dirty);
        reset.hidden = !dirty;
        status.textContent = dirty ? strings.unsaved : "";
        if (dirty) requestAnimationFrame(revealField);
      };
      const restore = () => {
        // Inputs can be changed before a deferred script loads or restored by
        // the browser. Prefer the focused choice, then a newly checked one.
        for (const input of settings.querySelectorAll("[data-exclusive]:checked")) {
          const other = byId(input.dataset.exclusive);
          if (!input.checked || !other?.checked) continue;
          const keepOther = other === document.activeElement ||
            (input !== document.activeElement && input.defaultChecked && !other.defaultChecked);
          (keepOther ? input : other).checked = false;
        }
        for (const input of controls) {
          if (input.getAttribute("role") === "switch" && input.getAttribute("aria-checked") !== String(input.checked)) {
            updateSwitch(input);
          }
        }
        sync();
      };
      settings.addEventListener("input", event => {
        // Once a field differs, a full form scan is only needed on reverting.
        if (settings.classList.contains("is-dirty") && changed(event.target)) return;
        sync();
      });
      settings.addEventListener("focusin", revealField);
      settings.addEventListener("change", event => {
        const input = event.target;
        if (input.matches('[role="switch"]')) {
          updateSwitch(input);
          const other = input.checked && input.dataset.exclusive && byId(input.dataset.exclusive);
          if (other?.checked) {
            other.checked = false;
            other.dispatchEvent(new Event("change", { bubbles: true }));
          }
        }
        sync();
      });
      settings.addEventListener("reset", () => {
        for (const button of settings.querySelectorAll(".wpsc-password-toggle")) {
          if (byId(button.getAttribute("aria-controls")).type === "text") togglePassword(button);
        }
        setTimeout(restore, 0);
      });
      restore();
      window.addEventListener("pageshow", event => { if (event.persisted) restore(); });
    }
    root.addEventListener("submit", event => {
      if (!event.target.matches(".wpsc-form")) return;
      const button = event.submitter || event.target.querySelector('button[type="submit"]');
      if (!button) return;
      if (button.classList.contains("disabled")) {
        event.preventDefault();
        return;
      }
      showPending(button, button.dataset.loadingText || strings.saving);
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
        showPending(trigger, trigger.dataset.loadingText || strings.purging);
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
        notice?.remove();
        announce(strings.notice_dismissed);
      }
    });
  }

  initNavigation();
  initForms();
  initConditions();
  initConfirmButtons();
  initTools();
})();
