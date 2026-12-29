<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use WPSCache\Cache\Page\DeviceClassifier;
use WPSCache\Cache\Page\QueryPolicy;
use WPSCache\Config\Settings;
use WPSCache\Contracts\HtmlProcessor;
use WPSCache\Contracts\Module;
use WPSCache\Infrastructure\Filesystem\AtomicFileWriter;
use WPSCache\Infrastructure\Filesystem\CacheDirectory;
use WPSCache\Infrastructure\Http\SameOriginUrlGuard;
use WPSCache\Optimization\Assets\StylesheetUrls;

/** Administrator-captured, per-page CSS for a consecutive run of local stylesheets. */
final readonly class RenderedCssOptimizer implements HtmlProcessor, Module
{
    private const MAX_CRITICAL = 262144;
    private const MAX_USED = 786432;
    private const MAX_SOURCES = 128;

    /** @var array<string, mixed> */
    private array $settings;
    private string $root;
    private string $baseUrl;
    private string $origin;
    private SameOriginUrlGuard $guard;

    /** @param Settings|array<string, mixed> $settings */
    public function __construct(Settings|array $settings, ?string $root = null, ?string $baseUrl = null)
    {
        $this->settings = $settings instanceof Settings ? $settings->all() : $settings;
        $this->root = rtrim($root ?? WPSC_CACHE_DIR . 'rendered-css', '/\\') . DIRECTORY_SEPARATOR;
        $this->baseUrl = rtrim($baseUrl ?? content_url('cache/wps-cache/rendered-css'), '/');
        $this->origin = (string) preg_replace('~^(https?://[^/]+).*$~i', '$1', home_url('/'));
        $this->guard = new SameOriginUrlGuard($this->origin);
    }

    public function id(): string
    {
        return 'rendered-css';
    }

    public function boot(): void
    {
        if (!empty($this->settings['css_rendered_profiles'])) {
            add_action('rest_api_init', [$this, 'registerRoutes']);
        }
    }

    public function registerRoutes(): void
    {
        register_rest_route('wps-cache/v1', '/css-profile', [
            'methods' => 'POST',
            'callback' => [$this, 'recordProfile'],
            'permission_callback' => static fn(): bool => current_user_can('manage_options'),
        ]);
    }

    public function process(string $html): string
    {
        if (empty($this->settings['css_rendered_profiles']) || stripos($html, '</head>') === false
            || str_contains($html, 'wpsc-rendered-css-audit') || str_contains($html, 'wpsc-critical-css')) {
            return $html;
        }
        $capture = current_user_can('manage_options');
        if (!$capture && empty($this->settings['css_critical_rendered']) && empty($this->settings['css_linked_prune'])) {
            return $html;
        }
        $url = $this->requestPath();
        if ($url === '') {
            return $html;
        }
        $device = $this->device();
        // FrontendOptimizer requires a signed preview for authenticated requests. Capture the original cascade.
        if ($capture) {
            $script = $this->captureScript($url, $device);
            return HtmlDocument::rewrite($html, ['/body' => true], static fn(string $name, string $tag): string => $script . $tag);
        }
        $profile = $this->loadProfile($url, $device);
        if ($profile === null) {
            return $html;
        }
        $critical = !empty($this->settings['css_critical_rendered']) ? $profile['critical'] : '';
        $replacement = $critical !== ''
            ? '<style id="wpsc-critical-css" data-wpsc-critical>' . $this->safeInlineCss($critical) . '</style>' : '';
        $prune = !empty($this->settings['css_linked_prune']);
        if ($prune) {
            $href = esc_url($profile['used_url']);
            if ($href === '') {
                return $html;
            }
            $link = '<link rel="stylesheet" href="' . $href . '" data-wpsc-critical>';
            $replacement .= $critical === '' ? $link
                : '<link rel="preload" href="' . $href . '" as="style" data-wpsc-critical onload="this.onload=null;this.rel=\'stylesheet\'"><noscript>' . $link . '</noscript>';
        }
        return $replacement === '' ? $html : $this->replaceProfiledStylesheets($html, $profile['sources'], $replacement, $prune);
    }

    public function recordProfile(mixed $request): mixed
    {
        $token = is_object($request) && method_exists($request, 'get_param') ? $request->get_param('token') : null;
        if (!current_user_can('manage_options') || !is_string($token) || !hash_equals($this->token(), $token)) {
            return new \WP_Error('invalid_token', 'Invalid CSS profile token.', ['status' => 403]);
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
        if ($origin !== '' && !$this->guard->allows($origin)) {
            return new \WP_Error('invalid_origin', 'Cross-origin CSS profile denied.', ['status' => 403]);
        }
        $rateKey = 'wpsc_css_profile_rate_' . hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), wp_salt('nonce'));
        $rate = (int) get_transient($rateKey);
        if ($rate >= 10) {
            return new \WP_Error('rate_limited', 'CSS profile rate exceeded.', ['status' => 429]);
        }
        set_transient($rateKey, $rate + 1, MINUTE_IN_SECONDS);
        $payload = method_exists($request, 'get_json_params') ? $request->get_json_params() : [];
        if (!is_array($payload) || !$this->storeProfile($payload)) {
            return new \WP_Error('invalid_profile', 'The rendered CSS profile was rejected.', ['status' => 400]);
        }
        do_action('wpsc_css_profile_updated', $this->origin . $this->normalizePath($payload['url']));
        return rest_ensure_response(['stored' => true]);
    }

    /** @param array<string, mixed> $payload */
    public function storeProfile(array $payload): bool
    {
        $url = is_string($payload['url'] ?? null) ? $this->normalizePath($payload['url']) : '';
        $device = $payload['device'] ?? 'desktop';
        if ($url === '' || !in_array($device, ['desktop', 'mobile', 'tablet'], true)) {
            return false;
        }
        if (isset($payload['sheets'])) {
            $payload = $this->prepareSheets($payload['sheets']);
        }
        $critical = $this->sanitizeCss($payload['critical'] ?? '', self::MAX_CRITICAL);
        $used = $this->sanitizeCss($payload['used'] ?? '', self::MAX_USED);
        $sources = $payload['sources'] ?? [];
        if (!is_array($sources) || $sources === [] || count($sources) > self::MAX_SOURCES
            || $critical === null || $used === null || trim($used) === '') {
            return false;
        }
        $paths = [];
        foreach ($sources as $source) {
            $path = is_string($source) ? $this->sameOriginPath($source) : '';
            if ($path === '' || isset($paths[$path])) {
                return false;
            }
            $paths[$path] = true;
        }
        if (!CacheDirectory::ensure($this->root)) {
            return false;
        }
        $key = $this->profileKey($url, $device);
        $revision = substr(hash('sha256', $used), 0, 16);
        $css = $this->root . $key . '-' . $revision . '.css';
        $json = json_encode([
            'version' => 2, 'url' => $url, 'device' => $device, 'created' => time(),
            'critical' => $critical, 'sources' => array_keys($paths), 'revision' => $revision, 'bytes' => strlen($used),
        ], JSON_UNESCAPED_SLASHES);
        // Keep the previous pair valid until the new metadata is published.
        return is_string($json) && strlen($json) <= 1024 * 1024
            && AtomicFileWriter::cache($css, $used) && AtomicFileWriter::cache($this->root . $key . '.json', $json);
    }

    /** Rebase each captured stylesheet against its own source before concatenating. */
    private function prepareSheets(mixed $sheets): array
    {
        if (!is_array($sheets) || count($sheets) > self::MAX_SOURCES) {
            return [];
        }
        $payload = ['used' => '', 'critical' => '', 'sources' => []];
        foreach ($sheets as $sheet) {
            if (!is_array($sheet) || !is_string($sheet['href'] ?? null) || $this->sameOriginPath($sheet['href']) === '') {
                return [];
            }
            $payload['sources'][] = $sheet['href'];
            foreach (['critical' => self::MAX_CRITICAL, 'used' => self::MAX_USED] as $part => $limit) {
                $css = $this->sanitizeCss($sheet[$part] ?? null, $limit);
                $rebased = $css !== null ? StylesheetUrls::relocate($css, $sheet['href']) : null;
                if ($rebased === null || strlen($payload[$part]) + strlen($rebased) > $limit) {
                    return [];
                }
                $payload[$part] .= $rebased;
            }
        }
        return $payload;
    }

    /** @return array<string, mixed>|null */
    public function loadProfile(string $url, string $device): ?array
    {
        $url = $this->normalizePath($url);
        $key = $this->profileKey($url, $device);
        $file = $this->root . $key . '.json';
        $retention = max(1, min(365, (int) ($this->settings['css_profile_retention'] ?? 30))) * DAY_IN_SECONDS;
        if ($url === '' || !is_file($file) || is_link($file) || (int) @filemtime($file) < time() - $retention) {
            return null;
        }
        $profile = json_decode((string) @file_get_contents($file, false, null, 0, 1024 * 1024 + 1), true);
        if (!is_array($profile) || ($profile['version'] ?? 0) !== 2 || ($profile['url'] ?? null) !== $url
            || ($profile['device'] ?? null) !== $device || !is_string($profile['critical'] ?? null)
            || !is_array($profile['sources'] ?? null) || !array_is_list($profile['sources']) || $profile['sources'] === []
            || !is_string($profile['revision'] ?? null) || !preg_match('/^[a-f0-9]{16}$/D', $profile['revision'])) {
            return null;
        }
        $name = $key . '-' . $profile['revision'] . '.css';
        $css = $this->root . $name;
        if (!is_file($css) || is_link($css) || ($profile['bytes'] ?? null) !== @filesize($css)) {
            return null;
        }
        $profile['used_url'] = $this->baseUrl . '/' . $name;
        return $profile;
    }

    /** Keep the original cascade position. A missing, changed or interleaved source invalidates the run.
     * @param list<string> $sources
     */
    private function replaceProfiledStylesheets(string $html, array $sources, string $replacement, bool $prune): string
    {
        $index = 0;
        $invalid = false;
        $result = HtmlDocument::rewrite($html, ['link' => true, 'style' => true, '/head' => true], function (
            string $name, string $open, string $content, string $close,
        ) use ($sources, $replacement, $prune, &$index, &$invalid): string {
            $original = $open . $content . $close;
            if ($invalid || !isset($sources[$index])) {
                return $original;
            }
            $attrs = $name === 'link' ? HtmlDocument::attributes($open) : null;
            if ($attrs !== null && stripos($attrs['rel'] ?? '', 'stylesheet') === false) {
                return $original;
            }
            if ($attrs === null || !CssDeliveryOptimizer::eligible($attrs) || isset($attrs['integrity'])
                || $this->sameOriginPath($attrs['href']) !== $sources[$index]) {
                $invalid = $index > 0 || $name === '/head';
                return $original;
            }
            return ($index++ === 0 ? $replacement : '') . ($prune ? '' : $original);
        });
        return $invalid || $index !== count($sources) ? $html : $result;
    }

    private function captureScript(string $url, string $device): string
    {
        $config = wp_json_encode([
            'endpoint' => rest_url('wps-cache/v1/css-profile'), 'nonce' => wp_create_nonce('wp_rest'),
            'token' => $this->token(), 'url' => $url, 'device' => $device,
        ], JSON_HEX_TAG | JSON_HEX_AMP);
        $js = <<<'JS'
(()=>{
const config=__CONFIG__;
function collect(sheet){
    const rules=sheet.cssRules;
    if(!rules.length)return null;
    let critical="",used="";
    for(const rule of rules){
        const text=rule.cssText;
        if(rule.type===CSSRule.IMPORT_RULE||rule.type===CSSRule.NAMESPACE_RULE)return null;
        if(rule.type!==CSSRule.STYLE_RULE){used+=text;continue}
        const selector=rule.selectorText;
        let nodes;
        try{nodes=document.querySelectorAll(selector)}catch{used+=text;continue}
        if(!nodes.length&&!/[:\[]|\b(active|open|show|hidden|visible|is-|has-|loading|selected|error|success)/i.test(selector))continue;
        used+=text;
        for(const node of nodes){
            const r=node.getBoundingClientRect();
            if(r.width&&r.height&&r.bottom>0&&r.top<innerHeight&&r.right>0&&r.left<innerWidth){critical+=text;break}
        }
    }
    return {href:sheet.href,critical,used};
}
function run(){
    let best=[],group=[];
    for(const sheet of document.styleSheets){
        const node=sheet.ownerNode;
        try{
            if(!node||!document.head.contains(node)||!sheet.href||sheet.disabled||
                new URL(sheet.href).origin!==location.origin||!['','all'].includes(sheet.media.mediaText)||
                node.matches('[data-wpsc-keep],[data-wpsc-critical],[integrity],[title],#admin-bar-css,#dashicons-css')){
                group=[];continue;
            }
            const result=collect(sheet);
            if(!result){group=[];continue}
            group.push(result);
            if(group.length>best.length)best=group;
        }catch{group=[]}
    }
    if(!best.length||!best.some(s=>s.used))return;
    const {endpoint,nonce,...data}=config;
    fetch(endpoint,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-WP-Nonce":nonce},
        body:JSON.stringify({...data,sheets:best})}).catch(()=>{});
}
window.addEventListener("load",()=>window.requestIdleCallback?window.requestIdleCallback(run,{timeout:3000}):setTimeout(run,500),{once:true});
})();
JS;
        return HtmlDocument::inlineScript('wpsc-rendered-css-audit', str_replace('__CONFIG__', (string) $config, $js));
    }

    private function requestPath(): string
    {
        return $this->normalizePath((string) ($_SERVER['REQUEST_URI'] ?? '/'));
    }

    private function normalizePath(string $url): string
    {
        $path = $this->sameOriginPath($url);
        if ($path === '' || !str_contains($path, '?')) {
            return $path;
        }
        [$path, $query] = explode('?', $path, 2);
        parse_str($query, $parameters);
        unset($parameters['wpsc_preview'], $parameters['wpsc_refresh_css_profile']);
        $policy = new QueryPolicy($this->settings);
        if ($policy->shouldBypass($parameters, $query)) {
            return '';
        }
        $query = $policy->canonical($parameters);
        return $path . ($query === '' ? '' : '?' . $query);
    }

    private function sameOriginPath(string $url): string
    {
        if ($url === '' || strlen($url) > 4096 || str_starts_with($url, '//') || str_contains($url, '#')) {
            return '';
        }
        $absolute = str_starts_with($url, '/') ? $this->origin . $url : $url;
        if (!$this->guard->allows($absolute)) {
            return '';
        }
        $parts = parse_url($absolute);
        $path = $parts['path'] ?? '/';
        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private function device(): string
    {
        $mode = !empty($this->settings['html_cache']) ? (string) ($this->settings['cache_device_mode'] ?? 'mobile') : 'tablet';
        $suffix = DeviceClassifier::suffix((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), $mode);
        return $suffix === '' ? 'desktop' : substr($suffix, 1);
    }

    private function profileKey(string $url, string $device): string
    {
        return hash('sha256', home_url('/') . '|' . $device . '|' . $url);
    }

    private function token(): string
    {
        return hash_hmac('sha256', gmdate('Y-m-d') . '|rendered-css|' . home_url('/'), wp_salt('nonce'));
    }

    private function sanitizeCss(mixed $css, int $maximum): ?string
    {
        return is_string($css) && strlen($css) <= $maximum && preg_match('//u', $css) === 1 ? $css : null;
    }

    private function safeInlineCss(string $css): string
    {
        return str_ireplace(['</style', '</script'], ['<\\/style', '<\\/script'], $css);
    }
}
