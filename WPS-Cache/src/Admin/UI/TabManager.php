<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

final readonly class TabManager
{
    /** @var array<string, array{label: string, icon: string, group: string, title: string, description: string}> */
    private array $tabs;

    public function __construct()
    {
        $this->tabs = [
            'dashboard' => [
                'label' => __('Dashboard', 'wps-cache'),
                'icon' => 'dashicons-dashboard',
                'group' => 'Overview',
                'title' => 'Dashboard',
                'description' => 'A clear view of cache health and the fastest actions.',
            ],
            'cache' => [
                'label' => __('Cache', 'wps-cache'),
                'icon' => 'dashicons-database',
                'group' => 'Optimize',
                'title' => 'Cache',
                'description' => 'Configure page cache, object cache, and origin integrations.',
            ],
            'delivery' => [
                'label' => __('Cache Delivery', 'wps-cache'),
                'icon' => 'dashicons-randomize',
                'group' => 'Optimize',
                'title' => 'Cache delivery',
                'description' => 'Control cache identity, request safety, preload, and purging.',
            ],
            'css_js' => [
                'label' => __('CSS & JavaScript', 'wps-cache'),
                'icon' => 'dashicons-editor-code',
                'group' => 'Optimize',
                'title' => 'CSS & JavaScript',
                'description' => 'Make assets smaller and change when they execute.',
            ],
            'experience' => [
                'label' => __('Frontend', 'wps-cache'),
                'icon' => 'dashicons-layout',
                'group' => 'Optimize',
                'title' => 'Frontend optimization',
                'description' => 'Tune critical rendering, resource hints, and browser delivery.',
            ],
            'media' => [
                'label' => __('Media', 'wps-cache'),
                'icon' => 'dashicons-images-alt',
                'group' => 'Optimize',
                'title' => 'Media',
                'description' => 'Improve loading behavior for images, embeds, and video.',
            ],
            'images' => [
                'label' => __('Images', 'wps-cache'),
                'icon' => 'dashicons-format-image',
                'group' => 'Optimize',
                'title' => 'Image optimization',
                'description' => 'Compress, convert, adapt, and offload your media library.',
            ],
            'cdn' => [
                'label' => __('CDN & Edge', 'wps-cache'),
                'icon' => 'dashicons-cloud',
                'group' => 'Connect',
                'title' => 'CDN & Cloudflare',
                'description' => 'Connect global delivery and coordinate edge-cache purges.',
            ],
            'database' => [
                'label' => __('Database', 'wps-cache'),
                'icon' => 'dashicons-archive',
                'group' => 'Manage',
                'title' => 'Database cleanup',
                'description' => 'Schedule safe cleanup or run a targeted optimization now.',
            ],
            'monitoring' => [
                'label' => __('Monitoring', 'wps-cache'),
                'icon' => 'dashicons-chart-area',
                'group' => 'Manage',
                'title' => 'Monitoring',
                'description' => 'Track real-user performance, availability, and lab results.',
            ],
            'tweaks' => [
                'label' => __('WordPress Tweaks', 'wps-cache'),
                'icon' => 'dashicons-controls-volumeon',
                'group' => 'Manage',
                'title' => 'WordPress tweaks',
                'description' => 'Remove optional overhead and harden common WordPress surfaces.',
            ],
            'tools' => [
                'label' => __('Tools', 'wps-cache'),
                'icon' => 'dashicons-admin-tools',
                'group' => 'Manage',
                'title' => 'Tools & diagnostics',
                'description' => 'Preview, roll back, migrate, and inspect your configuration.',
            ],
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
        $tab = $this->tabs[$key] ?? $this->tabs['dashboard'];
        return [$tab['title'], $tab['description']];
    }

    public function renderSidebar(string $current): void
    {
        $baseUrl = admin_url('admin.php');
        $lastGroup = null;
        echo '<nav class="wpsc-nav">';
        foreach ($this->tabs as $key => $tab) {
            if ($tab['group'] !== $lastGroup) {
                $lastGroup = $tab['group'];
                echo '<span class="wpsc-nav-group">' . esc_html($lastGroup) . '</span>';
            }

            $active = $current === $key;
            $url = add_query_arg(['page' => 'wps-cache', 'tab' => $key], $baseUrl);
            ?>
            <a href="<?php echo esc_url($url); ?>" class="wpsc-nav-item<?php echo $active ? ' active' : ''; ?>"
               <?php if ($active): ?>aria-current="page"<?php endif; ?>>
                <span class="dashicons <?php echo esc_attr($tab['icon']); ?>" aria-hidden="true"></span>
                <span class="wpsc-nav-label"><?php echo esc_html($tab['label']); ?></span>
                <?php if ($active): ?><span class="wpsc-nav-indicator" aria-hidden="true"></span><?php endif; ?>
            </a>
            <?php
        }
        echo '</nav>';
    }
}
