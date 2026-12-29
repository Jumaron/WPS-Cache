(() => {
  "use strict";

  const byId = (id) => document.getElementById(id);
  const { ajax } = wpsc_admin;
  const button = byId("wpsc-start-image-bulk");
  if (!button) return;
  const container = byId("wpsc-image-progress");
  const bar = byId("wpsc-image-bar");
  const status = byId("wpsc-image-status");
  const restore = byId("wpsc-restore-image");
  const id = byId("wpsc-restore-image-id");
  const stop = byId("wpsc-stop-image-bulk");
  let stopping = false;
  stop.addEventListener("click", () => {
    stopping = true;
    stop.disabled = true;
    status.textContent = "Finishing the current file…";
  });

  const setBusy = (busy) => {
    button.disabled = busy;
    restore.disabled = busy;
    container.hidden = false;
  };

  restore.addEventListener("click", async () => {
    if (!id.value || !id.reportValidity()) return;
    setBusy(true);
    bar.hidden = true;
    status.textContent = "Restoring…";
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
    stopping = false;
    stop.disabled = false;
    stop.hidden = false;
    bar.hidden = false;
    status.textContent = "Checking the media library…";
    bar.value = 0;
    let processed = 0;
    let failed = 0;
    try {
      let total = 0;
      let after = 0;
      for (;;) {
        const batch = await ajax("wpsc_image_batch", { after });
        total = batch.total ?? total;
        for (const id of batch.ids) {
          if (stopping) break;
          if (id <= after) throw new Error("The media library did not advance.");
          after = id;
          try {
            await ajax("wpsc_image_optimize", { id });
          } catch {
            failed++;
          }
          processed++;
          bar.value = total ? Math.min(100, Math.round(processed / total * 100)) : 100;
          status.textContent = `${processed}/${Math.max(total, processed)}`;
        }
        if (stopping || !batch.more || !batch.ids.length) break;
      }
      if (stopping) {
        status.textContent = `Stopped after ${processed} files. ${failed} failed.`;
        return;
      }
      status.textContent = failed ? `${failed} of ${processed} files failed.` : wpsc_actions.image_complete;
      bar.value = 100;
    } catch (error) {
      status.textContent = `Error: ${error.message}`;
    } finally {
      stop.hidden = true;
      setBusy(false);
    }
  });
})();
