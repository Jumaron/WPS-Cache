<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Support\AbstractFilesystemModule;
use WPSCache\Optimization\OptimizationMode;

/** Opt-in aggregation for simple local enqueued assets; complex/inline handles stay untouched. */
final class AssetCombiner extends AbstractFilesystemModule implements Module, Purgeable
{
    private readonly string $directory;
    private bool $booted = false;

    public function __construct(Settings $settings)
    {
        parent::__construct($settings);
        $this->directory = WPSC_CACHE_DIR . 'combined/';
    }

    public function id(): string
    {
        return 'combined-assets';
    }

    public function boot(): void
    {
        if ($this->booted || is_admin() || !OptimizationMode::allows($this->settings)) {
            return;
        }
        if (!empty($this->settings['css_combine'])) {
            add_action('wp_enqueue_scripts', [$this, 'styles'], 999);
        }
        if (!empty($this->settings['js_combine'])) {
            add_action('wp_enqueue_scripts', [$this, 'scripts'], 999);
        }
        $this->booted = true;
    }

    public function styles(): void
    {
        global $wp_styles;
        if (!is_object($wp_styles)) {
            return;
        }
        $this->combine($wp_styles, 'css');
    }

    public function scripts(): void
    {
        global $wp_scripts;
        if (!is_object($wp_scripts)) {
            return;
        }
        $this->combine($wp_scripts, 'js');
    }

    public function purge(): void
    {
        $this->recursiveDelete($this->directory);
    }

    private function combine(object $registry, string $type): void
    {
        if (count($registry->queue ?? []) < 2) {
            return;
        }
        // A dequeued dependency is still printed by WordPress when resolving
        // another handle. Leave both sides of those edges in the registry.
        $required = [];
        foreach ($registry->registered as $item) {
            foreach ($item->deps ?? [] as $dependency) {
                $required[$dependency] = true;
            }
        }

        $paths = new LocalAssetPath();
        $exclusions = array_values(array_filter(
            (array) ($this->settings["excluded_{$type}_minify"] ?? []),
            static fn(mixed $value): bool => is_string($value) && trim($value) !== '',
        ));
        $queue = [];
        $batch = [];
        $footer = false;
        foreach ($registry->queue as $handle) {
            $item = $registry->registered[$handle] ?? null;
            $source = (string) ($item->src ?? '');
            $extra = (array) ($item->extra ?? []);
            $nextFooter = $type === 'js' && !empty($extra['group']);
            $simple = $source !== '' && !isset($required[$handle]) && empty($item->deps)
                && empty($item->textdomain) && empty($registry->args[$handle])
                && ($type === 'js' ? array_diff_key($extra, ['group' => true]) === [] : ($extra === [] && ($item->args ?? 'all') === 'all'))
                && !$this->isExcluded((string) $handle, $source, $exclusions);
            $path = $simple ? $paths->resolve($source, $type) : null;
            $stat = $path !== null ? @stat($path) : false;
            $eligible = $stat && $stat['size'] > 0 && $stat['size'] <= 2 * 1024 * 1024;

            // Never move an asset across an excluded handle or into a different
            // script group. Each contiguous run occupies its original position.
            if ($batch !== [] && (!$eligible || $footer !== $nextFooter)) {
                array_push($queue, ...$this->bundle($registry, $type, $batch, $footer));
                $batch = [];
            }
            if (!$eligible) {
                $queue[] = $handle;
                continue;
            }

            $footer = $nextFooter;
            $source = substr($source, 0, strcspn($source, '?#'));
            $batch[$handle] = [$path, $source, $stat['mtime'], $stat['size']];
        }
        if ($batch !== []) {
            array_push($queue, ...$this->bundle($registry, $type, $batch, $footer));
        }
        $registry->queue = $queue;
    }

    /**
     * @param array<string, array{string, string, int, int}> $batch
     * @return list<string>
     */
    private function bundle(object $registry, string $type, array $batch, bool $footer): array
    {
        $handles = array_keys($batch);
        if (count($handles) < 2) {
            return $handles;
        }
        // A warm bundle only needs source metadata. Never read or concatenate
        // the assets until their ordered signature changes.
        $name = $this->generateCacheKey(serialize($batch)) . '.' . $type;
        $path = $this->directory . $name;
        if (!is_file($path)) {
            $content = '';
            foreach ($batch as [$file, $source]) {
                $chunk = @file_get_contents($file);
                if ($chunk === false) {
                    return $handles;
                }
                $content .= $type === 'js' ? ";\n" . $chunk . "\n" : "\n" . StylesheetUrls::rebase($chunk, $source);
            }
            if (!$this->atomicWrite($path, $content)) {
                return $handles;
            }
        }

        $url = content_url('/cache/wps-cache/combined/' . $name);
        $bundle = 'wpsc-combined-' . substr($name, 0, 12);
        if (!$registry->add($bundle, $url, [], null, $type === 'css' ? 'all' : null)) {
            return $handles;
        }
        if ($footer) {
            $registry->add_data($bundle, 'group', 1);
        }
        $registry->dequeue($handles);
        $registry->enqueue($bundle);
        return [$bundle];
    }

    /** @param list<string> $exclusions */
    private function isExcluded(string $handle, string $source, array $exclusions): bool
    {
        if ($exclusions === []) {
            return false;
        }
        $candidate = strtolower($handle . ' ' . rawurldecode($source));
        foreach ($exclusions as $exclusion) {
            if (str_contains($candidate, strtolower(trim($exclusion)))) {
                return true;
            }
        }
        return false;
    }
}
