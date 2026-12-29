<?php

declare(strict_types=1);

namespace WPSCache\Contracts;

/** Transform a full HTML response. Return the input unchanged for ineligible documents. */
interface HtmlProcessor
{
    public function process(string $html): string;
}
