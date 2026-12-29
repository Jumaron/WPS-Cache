<?php

declare(strict_types=1);

namespace WPSCache\Contracts;

/**
 * A component that owns generated or remote cache state.
 */
interface Purgeable
{
    /** Clear this layer only. Throw on failure so the coordinator can report it.
     * @throws \Throwable
     */
    public function purge(): void;
}
