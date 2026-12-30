<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

final class Theme
{
    /** Set the palette before WordPress paints either the site or network screen. */
    public static function initialize(): void
    {
        wp_print_inline_script_tag(<<<'JS'
        (() => {
          const key = "wpsc-theme";
          const system = matchMedia("(prefers-color-scheme: dark)");
          let preference, switches = [];
          function apply() {
            const dark = preference === "dark" || (preference !== "light" && system.matches);
            document.documentElement.dataset.wpscTheme = dark ? "dark" : "light";
            for (const button of switches) {
              button.setAttribute("aria-checked", String(dark));
              button.title = dark ? button.dataset.light : button.dataset.dark;
            }
          }
          function read() {
            try { preference = localStorage.getItem(key); } catch {}
            apply();
          }
          read();
          system.addEventListener("change", apply);
          window.addEventListener("storage", event => {
            if (event.key === key || event.key === null) read();
          });
          window.addEventListener("pageshow", event => { if (event.persisted) read(); });
          document.addEventListener("DOMContentLoaded", () => {
            switches = document.querySelectorAll(".wpsc-wrap .wpsc-theme");
            apply();
            for (const button of switches) {
              button.addEventListener("click", () => {
                preference = button.getAttribute("aria-checked") === "true" ? "light" : "dark";
                apply();
                try { localStorage.setItem(key, preference); } catch {}
              });
            }
          });
        })();
        JS, ['id' => 'wpsc-theme']);
    }

    public static function render(): void
    {
        ?>
        <button type="button" class="wpsc-theme" role="switch" aria-checked="false"
                aria-label="<?php echo esc_attr(__('Dark mode', 'wps-cache')); ?>"
                data-light="<?php echo esc_attr(__('Switch to light mode', 'wps-cache')); ?>"
                data-dark="<?php echo esc_attr(__('Switch to dark mode', 'wps-cache')); ?>">
            <?php echo Icon::svg('sun'), Icon::svg('moon'); ?>
        </button>
        <?php
    }
}
