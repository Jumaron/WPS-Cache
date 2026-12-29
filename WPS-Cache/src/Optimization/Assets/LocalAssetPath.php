<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Assets;

/** Shared eligibility and filesystem checks for local scripts and styles. */
final readonly class LocalAssetPath
{
    private string $site;
    private string $sitePath;
    private string $scheme;
    private string $root;

    public function __construct()
    {
        $this->site = rtrim(site_url(), '/');
        $this->sitePath = (string) parse_url($this->site, PHP_URL_PATH);
        $this->scheme = (string) parse_url($this->site, PHP_URL_SCHEME);
        $this->root = rtrim(realpath(ABSPATH) ?: ABSPATH, '/\\') . DIRECTORY_SEPARATOR;
    }

    /** @param array<string, mixed> $settings
     *  @return list<string>
     */
    public static function exclusions(array $settings, string $type): array
    {
        $rules = (array) ($settings["excluded_{$type}_minify"] ?? []);
        // Rewriting the filename would hide these scripts from the HTML execution rules.
        if ($type === 'js' && (!empty($settings['js_defer']) || !empty($settings['js_delay']))) {
            $rules = array_merge($rules, (array) ($settings['excluded_js_execution'] ?? []));
        }
        return array_values(array_filter($rules, 'is_string'));
    }

    /** @param list<string> $rules */
    public static function excluded(string $handle, string $source, array $rules): bool
    {
        if ($rules === []) {
            return false;
        }
        $decoded = rawurldecode($source);
        foreach ($rules as $rule) {
            $rule = trim($rule);
            if ($rule === '') {
                continue;
            }
            if (stripos($handle, $rule) !== false || stripos($decoded, $rule) !== false || stripos($source, $rule) !== false) {
                return true;
            }
            if (strpbrk($rule, '*?') !== false) {
                $pattern = '~' . str_replace(['\*', '\?'], ['.*', '.'], preg_quote($rule, '~')) . '~i';
                if (preg_match($pattern, $handle) !== 0 || preg_match($pattern, $decoded) !== 0) {
                    return true;
                }
            }
        }
        return false;
    }

    public function resolve(string $source, string $extension): ?string
    {
        if (str_starts_with($source, '//')) {
            $source = $this->scheme . ':' . $source;
        }
        $prefix = str_starts_with($source, '/') ? $this->sitePath : $this->site;
        if (!str_starts_with($source, $prefix . '/')) {
            return null;
        }
        // Only a static version can be represented safely in the generated filename.
        $relative = substr($source, strlen($prefix) + 1);
        $query = strpos($relative, '?');
        if ($query !== false) {
            if (!preg_match('/^\?ver=[a-z0-9._%+~-]*$/iD', substr($relative, $query))) {
                return null;
            }
            $relative = substr($relative, 0, $query);
        }
        $relative = rawurldecode($relative);
        if (strpbrk($relative, "\0\\:#?") !== false || str_contains($relative, '..')
            || str_contains($relative, '/cache/wps-cache/') || !str_ends_with(strtolower($relative), '.' . $extension)) {
            return null;
        }
        $path = realpath($this->root . $relative);

        return $path !== false && str_starts_with($path, $this->root)
            && str_ends_with(strtolower($path), '.' . $extension) && is_file($path) ? $path : null;
    }

    /** Bound reads even if a deployment replaces the file between stat and open. */
    public static function read(string $path, int $size): ?string
    {
        $content = @file_get_contents($path, false, null, 0, $size + 1);
        return is_string($content) && strlen($content) === $size ? $content : null;
    }
}
