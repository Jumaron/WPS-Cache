<?php

declare(strict_types=1);

namespace WPSCache\Admin\Settings\Tabs;

use WPSCache\Admin\Settings\SettingsRenderer;

interface SettingsTab
{
    public function render(SettingsRenderer $renderer): void;
}
