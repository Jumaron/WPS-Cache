(() => {
  "use strict";

  const byId = (id) => document.getElementById(id);
  const { ajax } = wpsc_admin;
  const button = byId("wpsc-db-optimize");
  if (!button) return;
  const toggle = byId("wpsc-db-toggle-all");
  const status = byId("wpsc-db-status");
  const inputs = Array.from(button.form.querySelectorAll(".wpsc-db-checkbox"));
  const selected = () => inputs.filter((item) => item.checked);
  const refresh = () => {
    const count = selected().length;
    const all = count === inputs.length;
    button.disabled = !count || toggle.disabled;
    toggle.textContent = all ? "Deselect all" : "Select all";
  };

  refresh();
  button.form.addEventListener("reset", () => {
    status.textContent = "";
    setTimeout(refresh, 0);
  });
  toggle.addEventListener("click", () => {
    const select = !inputs.every((item) => item.checked);
    for (const input of inputs) {
      input.checked = select;
      input.dispatchEvent(new Event("change", { bubbles: true }));
    }
    refresh();
    status.textContent = select ? "All tasks selected." : "All tasks deselected.";
  });
  button.form.addEventListener("change", (event) => {
    if (event.target.matches(".wpsc-db-checkbox")) refresh();
  });
  button.addEventListener("click", async () => {
    const items = selected().map((item) => item.dataset.key);
    if (!items.length || !confirm("Run the selected cleanup tasks now? Deleted data cannot be recovered.")) return;
    const original = [...button.childNodes];
    button.disabled = true;
    toggle.disabled = true;
    status.textContent = "";
    button.textContent = button.dataset.loadingText;
    try {
      const message = await ajax("wpsc_manual_db_cleanup", { items });
      button.textContent = "Cleaned";
      status.classList.remove("is-error");
      status.textContent = message;
      if (button.form.classList.contains("is-dirty")) {
        status.textContent += " Save changes or refresh to update counts.";
        button.replaceChildren(...original);
        toggle.disabled = false;
        refresh();
      } else setTimeout(() => window.location.reload(), 1500);
    } catch (error) {
      button.replaceChildren(...original);
      status.classList.add("is-error");
      status.textContent = `Error: ${error.message}`;
      toggle.disabled = false;
      refresh();
    }
  });
})();
