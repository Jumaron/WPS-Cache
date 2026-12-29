<?php

declare(strict_types=1);

namespace WPSCache\Contracts;

/**
 * A runtime component that registers its WordPress hooks when booted.
 */
interface Module
{
    /** Stable registry identifier, unique within a cache manager.
     * @return non-empty-string
     */
    public function id(): string;

    /** Called once per request after the module's prerequisites are available. */
    public function boot(): void;
}
