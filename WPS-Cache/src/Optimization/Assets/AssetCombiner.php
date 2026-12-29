<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

use WPSCache\Config\Settings;
use WPSCache\Contracts\Module;
use WPSCache\Contracts\Purgeable;
use WPSCache\Optimization\OptimizationMode;
use WPSCache\Support\AbstractFilesystemModule;

/** Opt-in aggregation of consecutive, independent local scripts or styles. */
final class AssetCombiner extends AbstractFilesystemModule implements Module, Purgeable
{
    private const MAX_FILE_SIZE = 2 * 1024 * 1024;
    private const MAX_BUNDLE_SIZE = 4 * 1024 * 1024;

    private readonly string $directory;
    private bool $booted = false;

    /** @var array<string, array<string, string>> */
    private array $replacements = [];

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
        foreach (['css' => 'style', 'js' => 'script'] as $type => $asset) {
            if (empty($this->settings[$type . '_combine'])) {
                continue;
            }
            add_action('wp_enqueue_scripts', function () use ($type, $asset): void {
                // Core has resolved dependencies, moved footer groups and processed late inline data.
                add_filter("print_{$asset}s_array", function (array $handles) use ($type, $asset): array {
                    $registry = $GLOBALS["wp_{$asset}s"] ?? null;
                    $this->replacements[$type] = [];
                    if (is_object($registry)) {
                        $this->combine($registry, $type, $handles);
                    }
                    return $handles;
                }, PHP_INT_MAX);
                add_filter("{$asset}_loader_src", function (mixed $source, string $handle) use ($type): mixed {
                    return is_string($source) && $source !== '' ? ($this->replacements[$type][$handle] ?? $source) : $source;
                }, 1, 2);
            }, 999);
        }
        $this->booted = true;
    }

    /** Explicit callers can still ask to replace handles directly in a standalone queue. */
    public function styles(): void
    {
        global $wp_styles;
        if (is_object($wp_styles)) {
            $this->combine($wp_styles, 'css');
        }
    }

    public function scripts(): void
    {
        global $wp_scripts;
        if (is_object($wp_scripts)) {
            $this->combine($wp_scripts, 'js');
        }
    }

    public function purge(): void
    {
        $this->recursiveDelete($this->directory);
    }

    /** @param string[]|null $printing */
    private function combine(object $registry, string $type, ?array $printing = null): void
    {
        $handles = $printing ?? $registry->queue ?? [];
        if (count($handles) < 2) {
            return;
        }
        $required = array_fill_keys($registry->done ?? [], true);
        foreach ($registry->registered as $item) {
            foreach ($item->deps ?? [] as $dependency) {
                $required[$dependency] = true;
            }
        }

        $paths = new LocalAssetPath();
        $exclusions = LocalAssetPath::exclusions($this->settings, $type);
        $queue = [];
        $batch = [];
        $bytes = 0;
        $footer = false;
        foreach ($handles as $handle) {
            $item = $registry->registered[$handle] ?? null;
            $source = $item->src ?? null;
            $extra = (array) ($item->extra ?? []);
            $nextFooter = $type === 'js' && (bool) ($registry->groups[$handle] ?? (($item->args ?? null) === 1 || !empty($extra['group'])));
            $simple = is_string($source) && $source !== '' && !isset($required[$handle]) && empty($item->deps)
                && empty($item->textdomain) && !isset($registry->args[$handle])
                && ($type === 'js' ? array_diff_key($extra, ['group' => true]) === [] : ($extra === [] && ($item->args ?? 'all') === 'all'))
                && !$this->isExcluded((string) $handle, $source, $exclusions);
            $path = $simple ? $paths->resolve($source, $type) : null;
            $stat = $path !== null ? @stat($path) : false;
            $size = $stat['size'] ?? 0;
            $eligible = $size > 0 && $size <= self::MAX_FILE_SIZE;
            if ($batch !== [] && (!$eligible || $footer !== $nextFooter || $bytes + $size > self::MAX_BUNDLE_SIZE)) {
                array_push($queue, ...$this->bundle($registry, $type, $batch, $footer, $printing !== null));
                $batch = [];
                $bytes = 0;
            }
            if (!$eligible) {
                $queue[] = $handle;
                continue;
            }
            $bytes += $size;
            $footer = $nextFooter;
            $version = $item->ver ?? null;
            if ($version !== null && empty($version)) {
                $version = $registry->default_version ?? false;
            }
            $batch[$handle] = [$path, $source, $stat['mtime'], $size, $version, $stat['ctime'], $stat['ino']];
        }
        if ($batch !== []) {
            array_push($queue, ...$this->bundle($registry, $type, $batch, $footer, $printing !== null));
        }
        if ($printing === null) {
            $registry->queue = $queue;
        }
    }

    /**
     * @param array<string, array{string, string, int, int, mixed, int, int}> $batch
     * @return list<string>
     */
    private function bundle(object $registry, string $type, array $batch, bool $footer, bool $printing): array
    {
        $handles = array_keys($batch);
        if (count($handles) < 2) {
            return $handles;
        }
        $minify = !empty($this->settings[$type . '_minify']);
        $name = $this->generateCacheKey(serialize([WPSC_VERSION, $minify, $batch])) . '.' . $type;
        $path = $this->directory . $name;
        if (!is_file($path) || is_link($path) || !@filesize($path)) {
            if (is_file($path . '.skip')) {
                return $handles;
            }
            $minifier = $minify ? ($type === 'js' ? new JsMinifier($this->settings) : new CssMinifier($this->settings)) : null;
            $content = '';
            foreach ($batch as [$file, $source, , $size]) {
                $chunk = LocalAssetPath::read($file, $size);
                if ($chunk === null) {
                    return $handles;
                }
                $chunk = $this->prepare($chunk, $source, $type, $minifier);
                if ($chunk === null || strlen($content) + strlen($chunk) > self::MAX_BUNDLE_SIZE) {
                    $this->atomicWrite($path . '.skip', '1');
                    return $handles;
                }
                $content .= $chunk;
            }
            if (!$this->atomicWrite($path, $content)) {
                return $handles;
            }
        }

        $url = content_url('/cache/wps-cache/combined/' . $name);
        if ($printing) {
            // Let core mark every original handle done. No dequeue, registration or dependency changes.
            foreach ($handles as $index => $handle) {
                $this->replacements[$type][$handle] = $index === 0 ? $url : '';
            }
            return $handles;
        }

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

    private function prepare(string $chunk, string $source, string $type, ?AssetMinifier $minifier): ?string
    {
        if ($type === 'css') {
            if (preg_match('/@(?:charset|namespace|import)\b|sourceMappingURL/i', $chunk) !== 0) {
                return null;
            }
            if (str_starts_with($chunk, "\xEF\xBB\xBF")) {
                $chunk = substr($chunk, 3);
            }
        } elseif (!JsMinifier::canMove($chunk)
            || preg_match('~\A(?:\xEF\xBB\xBF)?(?:\s++|//[^\r\n]*+|/\*.*?\*/)*+["\']~s', $chunk) !== 0) {
            // A top-level directive such as "use strict" belongs to its original script alone.
            return null;
        }
        if ($minifier && stripos($source, '.min.' . $type) === false) {
            $chunk = $minifier->compact($chunk);
        }
        if ($type === 'js') {
            return $chunk . "\n;\n";
        }
        $css = StylesheetUrls::relocate($chunk, $source);
        return $css === null ? null : $css . "\n";
    }

    /** @param list<string> $exclusions */
    private function isExcluded(string $handle, string $source, array $exclusions): bool
    {
        return LocalAssetPath::excluded($handle, $source, $exclusions);
    }
}
