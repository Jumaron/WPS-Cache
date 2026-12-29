<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

final readonly class TabManager
{
    /** @var array<string, array{string, string, string, string}> Label, group, description, search terms. */
    private array $tabs;

    public function __construct()
    {
        $this->tabs = [
            'dashboard' => [__('Dashboard', 'wps-cache'), '', '', 'overview performance hits misses preload purge object drop-in server'],
            'monitoring' => [__('Monitoring', 'wps-cache'), '', 'Track site availability and measure how pages load for visitors.', 'uptime metrics rum lighthouse pagespeed test lab vitals'],
            'cache' => [__('Cache', 'wps-cache'), 'Caching', 'Manage cached pages, preloading and object storage.', 'html redis memcached preload schedule source sitemap batch exclusions lifetime concurrency'],
            'delivery' => [__('Cache delivery', 'wps-cache'), 'Caching', 'Set cache rules, handle expired pages and configure reverse proxies.', 'query cookies mobile devices rest api purge url server rules apache nginx varnish exclusions stale'],
            'cdn' => [__('CDN & edge', 'wps-cache'), 'Caching', 'Serve assets from a CDN and manage Cloudflare cache purges.', 'cloudflare token domain origin'],
            'css_js' => [__('CSS & JavaScript', 'wps-cache'), 'Optimization', 'Reduce file sizes and control how styles and scripts load.', 'minify minification js defer delay unused combine async critical profiles exclusions triggers loading rules'],
            'experience' => [__('HTML & fonts', 'wps-cache'), 'Optimization', 'Adjust page rendering, web fonts and resource hints.', 'frontend prefetch dns preload gravatar minification minify lazy render links navigation'],
            'media' => [__('Media loading', 'wps-cache'), 'Optimization', 'Control when images, videos and embeds load.', 'lazy loading iframe youtube vimeo maps lcp dimensions backgrounds responsive placeholders srcset'],
            'images' => [__('Image processing', 'wps-cache'), 'Optimization', 'Optimize uploads and manage existing files in your media library.', 'images webp avif compress alt text openai s3 offload bulk restore adaptive quality automation'],
            'tweaks' => [__('WordPress tweaks', 'wps-cache'), 'Optimization', 'Turn off unused WordPress features and reduce background requests.', 'security heartbeat woo commerce emoji embeds jquery xml rpc rss'],
            'database' => [__('Database', 'wps-cache'), 'Management', 'Choose what to clean up now or on a schedule.', 'cleanup revisions drafts spam transients tables'],
            'tools' => [__('Tools', 'wps-cache'), 'Management', 'Test changes, restore settings and check server support.', 'test mode preview presets rollback import export diagnostics developer'],
        ];
    }

    public function getCurrentTab(): string
    {
        $tab = $_GET['tab'] ?? null;
        return is_string($tab) && isset($this->tabs[$tab]) ? $tab : 'dashboard';
    }

    /** @return array{string, string} */
    public function heading(string $key): array
    {
        [$label, , $description] = $this->tabs[$key] ?? $this->tabs['dashboard'];
        return [$label, $description];
    }

    public static function url(string $tab): string
    {
        return add_query_arg(['page' => 'wps-cache', 'tab' => $tab], admin_url('admin.php'));
    }

    public function renderSidebar(string $current): void
    {
        ?>
        <div class="wpsc-brand">
            <svg width="32" height="32" viewBox="0 0 32 32" fill="currentColor" aria-hidden="true">
                <path d="M2 19.5 16 27l14-7.5v4L16 31 2 23.5Z"/>
                <path d="M2 12.5 16 20l14-7.5v4L16 24 2 16.5Z" opacity=".8"/>
                <path d="M2 9 16 1.5 30 9 16 16.5Z"/>
            </svg>
            WPS Cache
            <button type="button" class="wpsc-icon-btn" data-wpsc-sidebar-close aria-label="Close navigation"><?php echo Icon::svg('close'); ?></button>
        </div>
        <label class="wpsc-search">
            <?php echo Icon::svg('search'); ?>
            <input id="wpsc-search" type="search" aria-label="Search navigation" placeholder="Find settings" autocomplete="off" aria-controls="wpsc-nav">
            <kbd aria-hidden="true">/</kbd>
        </label>
        <nav class="wpsc-nav" id="wpsc-nav" aria-label="WPS Cache">
            <?php
            $lastGroup = '';
            foreach ($this->tabs as $key => [$label, $group, , $terms]) {
                if ($group !== $lastGroup) {
                    echo '<span class="wpsc-nav-group">' . esc_html($group) . '</span>';
                    $lastGroup = $group;
                }
                $active = $current === $key;
                ?>
                <a href="<?php echo esc_url(self::url($key)); ?>" class="wpsc-nav-item<?php echo $active ? ' active' : ''; ?>"
                   data-terms="<?php echo esc_attr($terms); ?>" <?php if ($active): ?>aria-current="page"<?php endif; ?>>
                    <?php echo Icon::svg($key), esc_html($label); ?>
                </a>
                <?php
            }
            ?>
        </nav>
        <span class="wpsc-no-results" role="status" hidden>No matching pages</span>
        <div class="wpsc-version">WPS Cache <span>v<?php echo esc_html(WPSC_VERSION); ?></span></div>
        <?php
    }
}
