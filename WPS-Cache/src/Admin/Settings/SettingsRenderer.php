<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings;

use WPSCache\Admin\UI\Icon;
use WPSCache\Config\Settings;
use WPSCache\Infrastructure\WordPress\ObjectCacheConflict;

/** Reusable form components bound to the settings for the current screen. */
final readonly class SettingsRenderer
{
    public function __construct(public Settings $settings)
    {
    }

    public function purgeButton(): void
    {
        $url = wp_nonce_url(admin_url('admin-post.php?action=wpsc_clear_cache'), 'wpsc_clear_cache');
        ?>
        <a href="<?php echo esc_url($url); ?>" class="wpsc-btn-secondary wpsc-confirm-trigger" data-loading-text="Purging…">
            <?php echo Icon::svg('trash'); ?> Purge cache
        </a>
        <?php
    }

    public function formStart(): void
    {
        echo '<form action="options.php" method="post" class="wpsc-form wpsc-settings">';
        settings_fields(Settings::OPTION);
    }

    public static function objectCacheLock(ObjectCacheConflict $conflict): void
    {
        ?>
        <div class="wpsc-object-lock">
            <div class="wpsc-lock-heading">
                <span class="wpsc-lock-badge"><?php echo Icon::svg('lock'); ?> Locked</span>
                <strong><?php echo esc_html($conflict->value); ?></strong>
            </div>
            <p>WordPress can use only one object cache. WPS Cache has locked its Redis and Memcached controls to protect your setup. Page caching works independently.</p>
            <?php if ($conflict === ObjectCacheConflict::RedisPlugin): ?>
                <?php $url = is_multisite() ? network_admin_url('settings.php?page=redis-cache') : admin_url('options-general.php?page=redis-cache'); ?>
                <a class="wpsc-link" href="<?php echo esc_url($url); ?>">Redis Object Cache settings <?php echo Icon::svg('up-right'); ?></a>
            <?php endif; ?>
        </div>
        <?php
    }

    /** Secondary forms share a page with settings_fields(), which already owns the _wpnonce ID. */
    public static function actionNonce(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
        wp_referer_field();
    }

    public function formEnd(): void
    {
        ?>
        <div class="wpsc-sticky-footer">
            <span role="status" class="wpsc-change-status"></span>
            <button type="reset" class="wpsc-btn-secondary" hidden>Discard changes</button>
            <button type="submit" name="submit" id="submit" class="wpsc-btn-primary">
                <?php echo Icon::svg('check'), esc_html__('Save changes', 'wps-cache'); ?>
            </button>
        </div>
        </form>
        <?php
    }

    public function renderCard(
        string $title,
        string $description,
        callable $contentCallback,
        ?string $icon = null,
        ?string $id = null,
    ): void {
        ?>
        <section class="wpsc-section"<?php if ($id): ?> id="<?php echo esc_attr($id); ?>"<?php endif; ?>>
            <div class="wpsc-section-header">
                <?php if ($icon): ?>
                    <span class="wpsc-section-icon"><?php echo Icon::svg($icon); ?></span>
                <?php endif; ?>
                <div class="wpsc-section-heading">
                    <h2 class="wpsc-section-title"><?php echo esc_html($title); ?></h2>
                    <?php if ($description): ?>
                        <p class="wpsc-section-desc"><?php echo esc_html($description); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="wpsc-section-body">
                <?php $contentCallback(); ?>
            </div>
        </section>
        <?php
    }

    /**
     * Hide a group until its controlling setting has the expected value.
     * Valid hidden values remain submitted so temporarily disabling a feature does
     * not erase a carefully tuned configuration.
     *
     * @param array<string, list<string>> $conditions
     */
    public function renderConditionalGroup(
        array $conditions,
        callable $contentCallback,
        string $operator = 'all',
        string $label = 'Feature settings',
    ): void {
        $operator = $operator === 'any' ? 'any' : 'all';
        $visible = $operator === 'all';
        foreach ($conditions as $key => $accepted) {
            $value = $this->settings->get($key);
            $current = is_bool($value) ? (string) (int) $value : (string) $value;
            $matches = in_array($current, $accepted, true);
            if (($operator === 'any' && $matches) || ($operator === 'all' && !$matches)) {
                $visible = $matches;
                break;
            }
        }
        $json = wp_json_encode($conditions);
        ?>
        <div class="wpsc-conditional<?php echo $visible ? ' is-visible' : ''; ?>"
             data-wpsc-conditional="<?php echo esc_attr(is_string($json) ? $json : '{}'); ?>"
             data-wpsc-condition-operator="<?php echo esc_attr($operator); ?>"
             role="group" aria-label="<?php echo esc_attr($label); ?>"
             <?php if (!$visible): ?>hidden<?php endif; ?>>
            <?php $contentCallback(); ?>
        </div>
        <?php
    }

    public function renderToggle(
        string $key,
        string $label,
        string $description,
        array $attrs = [],
    ): void {
        $checked = $this->settings->enabled($key);
        $descId = 'wpsc_' . esc_attr($key) . '_desc';
        ?>
        <div class="wpsc-setting-row wpsc-setting-row--toggle<?php echo $checked ? ' is-enabled' : ''; ?>">
            <div class="wpsc-setting-info">
                <label class="wpsc-setting-label" for="wpsc_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                <?php if ($description): ?>
                    <div class="wpsc-setting-sub" id="<?php echo $descId; ?>"><?php echo esc_html($description); ?></div>
                <?php endif; ?>
            </div>
            <div class="wpsc-setting-control wpsc-toggle-control">
                <span class="wpsc-toggle-state" aria-hidden="true"><?php echo $checked ? esc_html__('On', 'wps-cache') : esc_html__('Off', 'wps-cache'); ?></span>
                <input type="hidden" name="wpsc_settings[<?php echo esc_attr($key); ?>]" value="0">
                <label class="wpsc-switch">
                    <input type="checkbox" role="switch" id="wpsc_<?php echo esc_attr($key); ?>"
                        name="wpsc_settings[<?php echo esc_attr($key); ?>]"
                        value="1"
                        aria-checked="<?php echo $checked ? 'true' : 'false'; ?>"
                        <?php if ($description): ?>aria-describedby="<?php echo $descId; ?>"<?php endif; ?>
                        <?php echo $this->attributes($attrs); ?><?php checked($checked); ?>>
                    <span class="wpsc-slider"></span>
                </label>
            </div>
        </div>
        <?php
    }

    public function renderRadioGroup(
        string $key,
        string $label,
        string $description,
        array $options,
    ): void {
        $current = $this->settings->get($key, '');
        $descId = 'wpsc_' . esc_attr($key) . '_desc';
        ?>
        <fieldset class="wpsc-setting-row wpsc-setting-row--stacked">
            <legend class="wpsc-setting-info">
                <span class="wpsc-setting-label" id="wpsc_label_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></span>
                <?php if ($description): ?>
                    <span class="wpsc-setting-sub" id="<?php echo $descId; ?>"><?php echo esc_html($description); ?></span>
                <?php endif; ?>
            </legend>
            <div class="wpsc-radio-grid"<?php if ($description): ?> aria-describedby="<?php echo $descId; ?>"<?php endif; ?>>
                <?php foreach ($options as $optValue => $optLabel): ?>
                    <label class="wpsc-radio-card">
                        <input type="radio" name="wpsc_settings[<?php echo esc_attr($key); ?>]"
                               value="<?php echo esc_attr($optValue); ?>" <?php checked($current, $optValue); ?>>
                        <span class="wpsc-radio-card-content">
                            <span class="wpsc-radio-dot" aria-hidden="true"></span>
                            <strong><?php echo esc_html($optLabel); ?></strong>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <?php
    }

    public function renderInput(
        string $key,
        string $label,
        string $description,
        string $type = 'text',
        array $attrs = [],
    ): void {
        $value = $this->settings->get($key, '');
        if ($type === 'password') {
            if ($value !== '') {
                $attrs['placeholder'] = '••••••••';
            }
            $attrs['autocomplete'] = 'new-password';
            $value = '';
        }

        $descId = 'wpsc_' . esc_attr($key) . '_desc';
        ?>
        <div class="wpsc-setting-row wpsc-setting-row--input">
            <div class="wpsc-setting-info">
                <label class="wpsc-setting-label" for="wpsc_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                <?php if ($description): ?>
                    <div class="wpsc-setting-sub" id="<?php echo $descId; ?>"><?php echo esc_html($description); ?></div>
                <?php endif; ?>
            </div>
            <div class="wpsc-setting-control wpsc-input-wrap<?php echo $type === 'password' ? ' wpsc-input-wrap--password' : ''; ?>">
                <input type="<?php echo esc_attr($type); ?>" class="wpsc-input"
                       id="wpsc_<?php echo esc_attr($key); ?>"
                       name="wpsc_settings[<?php echo esc_attr($key); ?>]"
                       value="<?php echo esc_attr($value); ?>"
                       <?php if ($description): ?>aria-describedby="<?php echo $descId; ?>"<?php endif; ?>
                       <?php echo $this->attributes($attrs); ?>>
                <?php if ($type === 'password'): ?>
                    <button type="button" class="wpsc-icon-btn wpsc-password-toggle"
                            aria-controls="wpsc_<?php echo esc_attr($key); ?>"
                            aria-label="<?php esc_attr_e('Show password', 'wps-cache'); ?>"
                            title="<?php esc_attr_e('Show password', 'wps-cache'); ?>">
                        <span class="dashicons dashicons-visibility" aria-hidden="true"></span>
                    </button>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    public function renderTextarea(
        string $key,
        string $label,
        string $description,
        array $attrs = [],
    ): void {
        $value = $this->settings->get($key, '');
        if (is_array($value)) {
            $value = implode("\n", $value);
        }

        $descId = 'wpsc_' . esc_attr($key) . '_desc';
        ?>
        <div class="wpsc-setting-row wpsc-setting-row--stacked">
            <div class="wpsc-setting-info">
                <label class="wpsc-setting-label" for="wpsc_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label>
                <?php if ($description): ?>
                    <div class="wpsc-setting-sub" id="<?php echo $descId; ?>"><?php echo esc_html($description); ?></div>
                <?php endif; ?>
            </div>
            <div class="wpsc-setting-control">
                <textarea class="wpsc-textarea" id="wpsc_<?php echo esc_attr($key); ?>"
                          name="wpsc_settings[<?php echo esc_attr($key); ?>]" rows="4" spellcheck="false"
                          <?php if ($description): ?>aria-describedby="<?php echo $descId; ?>"<?php endif; ?>
                          <?php echo $this->attributes($attrs); ?>><?php echo esc_textarea($value); ?></textarea>
            </div>
        </div>
        <?php
    }

    /** @param array<string, string|int> $attributes */
    private function attributes(array $attributes): string
    {
        $html = '';
        foreach ($attributes as $name => $value) {
            $html .= esc_attr($name) . '="' . esc_attr((string) $value) . '" ';
        }
        return $html;
    }
}
