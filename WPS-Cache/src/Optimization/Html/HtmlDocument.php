<?php

declare(strict_types=1);

namespace WPSCache\Optimization\Html;

use DOMDocument;

/** Isolate libxml state from other WordPress plugins and fail open on parse errors. */
final class HtmlDocument
{
    private const PREFIX = '<?xml encoding="utf-8" ?>';

    /** @param callable(DOMDocument): void $transform */
    public static function transform(string $html, callable $transform): string
    {
        if (!class_exists(DOMDocument::class)) {
            return $html;
        }
        $wasInternal = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $flags = LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
            if (!$document->loadHTML(self::PREFIX . $html, $flags)) {
                return $html;
            }
            $transform($document);
            $result = $document->saveHTML();
            return $result === false ? $html : str_replace(self::PREFIX, '', $result);
        } finally {
            if (!$wasInternal) {
                libxml_clear_errors();
                libxml_use_internal_errors(false);
            }
        }
    }
}
