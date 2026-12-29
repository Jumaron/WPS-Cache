<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use DOMDocument;
use DOMElement;
use WPSCache\Contracts\HtmlProcessor;

/** Opt-in script scheduling. Leave native loading strategies and framework data alone. */
final class JavaScriptOptimizer implements HtmlProcessor
{
    private const CRITICAL_EXCLUSIONS = [
        'jquery.js', 'jquery.min.js', 'jquery-core', 'jquery-migrate', 'wp-polyfill', '/plugins/wps-cache/',
    ];
    private const MIN_DELAY_SIZE = 100;
    private readonly string $exclusionRegex;

    /** @param array<string, mixed> $settings */
    public function __construct(private readonly array $settings)
    {
        $quoted = [];
        foreach (array_merge(self::CRITICAL_EXCLUSIONS, (array) ($settings['excluded_js_execution'] ?? [])) as $rule) {
            if (is_string($rule) && trim($rule) !== '') {
                $quoted[trim($rule)] = preg_quote(trim($rule), '~');
            }
        }
        $this->exclusionRegex = '~' . implode('|', $quoted) . '~i';
    }

    /** Compatibility entry point for callers that already own a document. */
    public function processDom(DOMDocument $dom): void
    {
        $body = $dom->getElementsByTagName('body')->item(0);
        $loader = null;
        foreach ($dom->getElementsByTagName('script') as $script) {
            $id = $script->getAttribute('id');
            if ($id !== '' && $dom->getElementById($id . '-after') !== null) {
                continue;
            }
            $result = $this->processScriptNode($script, $body !== null);
            if ($result === 'delayed' || $result === 'inline-deferred') {
                $loader = $result;
            }
        }
        if ($body && $loader !== null) {
            [$id, $code] = $this->bootloader($loader);
            $script = $dom->createElement('script');
            $script->setAttribute('id', $id);
            $script->appendChild($dom->createTextNode($code));
            $body->appendChild($script);
        }
    }

    public function process(string $html): string
    {
        if ((empty($this->settings['js_delay']) && empty($this->settings['js_defer']) && empty($this->settings['js_defer_inline']))
            || stripos($html, '<script') === false || str_contains($html, 'wpsc-bootloader') || str_contains($html, 'wpsc-inline-defer')) {
            return $html;
        }
        $paired = [];
        if (str_contains($html, '-js-after') && preg_match_all('~\bid\s*=\s*["\']([^"\']+-js)-after["\']~i', $html, $ids)) {
            $paired = array_fill_keys($ids[1], true);
        }
        $loader = null;
        $finished = false;
        $result = HtmlDocument::rewrite($html, ['script' => true, '/body' => true], function (
            string $name, string $open, string $code, string $close,
        ) use ($paired, &$loader, &$finished): string {
            if ($finished) {
                return $open . $code . $close;
            }
            if ($name === '/body') {
                $script = $loader === null ? '' : HtmlDocument::inlineScript(...$this->bootloader($loader));
                $finished = $loader === null || $script !== '';
                return $script . $open;
            }
            $ranges = [];
            $attributes = HtmlDocument::attributes($open, $ranges);
            if ($attributes === null || isset($paired[$attributes['id'] ?? ''])) {
                return $open . $code . $close;
            }
            $mode = $this->mode($attributes, $code);
            if ($mode === 'deferred') {
                $open = substr($open, 0, -1) . ' defer>';
            } elseif ($mode !== null) {
                $loader = $mode;
                // Remove only the two attributes being moved. Preserve every unrelated byte.
                foreach (array_reverse($ranges, true) as $attribute => [$offset, $length]) {
                    if ($attribute === 'src' || $attribute === 'type') {
                        $open = substr_replace($open, '', $offset, $length);
                    }
                }
                $open = substr($open, 0, -1) . ' type="wpsc-' . $mode . '" data-wpsc-type="' . esc_attr($attributes['type'] ?? 'text/javascript') . '"';
                if (isset($attributes['src'])) {
                    $open .= ' data-wpsc-src="' . esc_attr($attributes['src']) . '"';
                }
                $open .= '>';
            }
            return $open . $code . $close;
        });
        return $loader !== null && !$finished ? $html : $result;
    }

    private function processScriptNode(DOMElement $script, bool $hasBody): ?string
    {
        $attrs = [];
        foreach ($script->attributes as $attribute) {
            $attrs[strtolower($attribute->name)] = $attribute->value;
        }
        $mode = $this->mode($attrs, $script->textContent);
        if ($mode === 'deferred') {
            $script->setAttribute('defer', 'defer');
        } elseif ($mode !== null && $hasBody) {
            $script->setAttribute('type', 'wpsc-' . $mode);
            $script->setAttribute('data-wpsc-type', $attrs['type'] ?? 'text/javascript');
            if (isset($attrs['src'])) {
                $script->setAttribute('data-wpsc-src', $attrs['src']);
                $script->removeAttribute('src');
            }
        }
        return $mode;
    }

    /** @param array<string, string> $attributes */
    private function mode(array $attributes, string $code): ?string
    {
        $type = strtolower(trim($attributes['type'] ?? ''));
        $id = $attributes['id'] ?? '';
        $src = $attributes['src'] ?? '';
        if (!in_array($type, ['', 'text/javascript', 'application/javascript', 'module'], true)
            || array_intersect_key($attributes, [
                'async' => true, 'defer' => true, 'nomodule' => true, 'blocking' => true,
                'data-wp-strategy' => true, 'data-wpsc-keep' => true, 'data-wpsc-critical' => true,
                'data-wpsc-src' => true, 'data-wpsc-type' => true,
            ])
            || (isset($attributes['src']) && trim($src) === '')
            || preg_match('~^wpsc-|^jquery(?:-|$)|^wp-polyfill|-js-(?:before|after|extra|translations)$~i', $id)
            || ($src !== '' && $this->isExcluded($src)) || ($code !== '' && $this->isExcluded($code))) {
            return null;
        }
        if (!empty($this->settings['js_delay'])) {
            return $src !== '' || strlen($code) >= self::MIN_DELAY_SIZE ? 'delayed' : null;
        }
        if ($type === 'module') {
            return null;
        }
        if (!empty($this->settings['js_defer']) && $src !== '') {
            return 'deferred';
        }
        return !empty($this->settings['js_defer_inline']) && $src === '' && strlen($code) >= self::MIN_DELAY_SIZE
            ? 'inline-deferred' : null;
    }

    /** @return array{string, string} */
    private function bootloader(string $mode): array
    {
        if ($mode === 'inline-deferred') {
            return ['wpsc-inline-defer', <<<'JS'
document.addEventListener('DOMContentLoaded',function(){
    for(const old of document.querySelectorAll('script[type="wpsc-inline-deferred"]')){
        const el=document.createElement('script');
        for(const a of old.attributes)if(a.name!=='type'&&a.name!=='data-wpsc-type')el.setAttribute(a.name,a.value);
        if(old.nonce)el.nonce=old.nonce;
        el.type=old.dataset.wpscType||'text/javascript';
        el.text=old.text;
        old.replaceWith(el);
    }
},{once:true});
JS];
        }
        $timeout = max(0, min(30000, (int) ($this->settings['js_delay_timeout'] ?? 8000)));
        $strategy = $this->settings['js_delay_strategy'] ?? 'interaction';
        if (!in_array($strategy, ['interaction', 'idle', 'consent'], true)) {
            $strategy = 'interaction';
        }
        $code = <<<'JS'
(function(){
    var strategy = '__STRATEGY__';
    const events=['pointerdown','mousedown','mousemove','keydown','scroll','touchstart'];
    let fired=false,timer;
    function boot(){
        if(fired)return;
        fired=true;
        clearTimeout(timer);
        for(const event of events)window.removeEventListener(event,boot);
        window.removeEventListener('wpsc:consent',boot);
        const scripts=document.querySelectorAll('script[type="wpsc-delayed"]');
        let i=0;
        function next(){
            while(i<scripts.length){
                const old=scripts[i++];
                if(!old.isConnected)continue;
                const el=document.createElement('script');
                for(const a of old.attributes){
                    if(a.name==='type'||a.name==='data-wpsc-type'||a.name==='data-wpsc-src')continue;
                    el.setAttribute(a.name,a.value);
                }
                if(old.nonce)el.nonce=old.nonce;
                el.type=old.dataset.wpscType||'text/javascript';
                if(old.dataset.wpscSrc)el.src=old.dataset.wpscSrc;
                if(old.text)el.text=old.text;
                const wait=!!el.src||el.type.toLowerCase().trim()==='module';
                if(wait){
                    el.addEventListener('load',next,{once:true});
                    el.addEventListener('error',next,{once:true});
                }
                old.replaceWith(el);
                if(wait)return;
            }
        }
        next();
    }
    if(strategy==='idle'){
        const idle=()=>window.requestIdleCallback?window.requestIdleCallback(boot,{timeout:2000}):setTimeout(boot,50);
        if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',idle,{once:true});
        else idle();
    }else if(strategy==='consent'){
        window.addEventListener('wpsc:consent',boot,{once:true});
    }else{
        for(const event of events)window.addEventListener(event,boot,{passive:true});
    }
    __TIMER__
})();
JS;
        return ['wpsc-bootloader', str_replace(
            ['__STRATEGY__', '__TIMER__'],
            [$strategy, $timeout > 0 ? 'timer=setTimeout(boot, ' . $timeout . ');' : ''],
            $code,
        )];
    }

    private function isExcluded(string $value): bool
    {
        return preg_match($this->exclusionRegex, $value) !== 0;
    }
}
