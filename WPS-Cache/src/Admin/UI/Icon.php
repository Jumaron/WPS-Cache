<?php

declare(strict_types=1);

namespace WPSCache\Admin\UI;

/** Small, decorative line icons. Each control supplies its own accessible label. */
final class Icon
{
    private const array PATHS = [
        'sun' => 'M16.5 12a4.5 4.5 0 1 1-9 0 4.5 4.5 0 1 1 9 0ZM12 2v2m0 16v2M2 12h2m16 0h2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41m0-14.14-1.41 1.41M6.34 17.66l-1.41 1.41',
        'moon' => 'M20.9 13A9 9 0 1 1 11 3.1a7.4 7.4 0 0 0 9.9 9.9Z',
        'dashboard' => 'M3 4a1 1 0 0 1 1-1h5a1 1 0 0 1 1 1v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1zM14 4q0-1 1-1h5q1 0 1 1v5q0 1-1 1h-5q-1 0-1-1zM3 15q0-1 1-1h5q1 0 1 1v5q0 1-1 1H4q-1 0-1-1zM14 15q0-1 1-1h5q1 0 1 1v5q0 1-1 1h-5q-1 0-1-1z',
        'monitoring' => 'M2 12h5l3-9 4 18 3-9h5',
        'cache' => 'm2 7 10-5 10 5-10 5zM2 12l10 5 10-5M2 17l10 5 10-5',
        'delivery' => 'M4 13a8 8 0 1 1 16 0M3 17h18M12 13l4-5M6 21h12',
        'css_js' => 'm7 7-5 5 5 5M17 7l5 5-5 5M14 4l-4 16',
        'experience' => 'M4 4h16q2 0 2 2v12q0 2-2 2H4q-2 0-2-2V6q0-2 2-2ZM2 9h20M9 10v9',
        'media' => 'M5 3h14q2 0 2 2v14q0 2-2 2H5q-2 0-2-2V5q0-2 2-2ZM10 8l6 4-6 4z',
        'images' => 'M5 3h14q2 0 2 2v14q0 2-2 2H5q-2 0-2-2V5q0-2 2-2ZM8 7a1.5 1.5 0 1 0 .01 0M4 19l5-5 2 2 5-6 5 5',
        'cdn' => 'M7 19a5 5 0 0 1-1.6-9.75A7 7 0 0 1 19 10.1 4.5 4.5 0 0 1 18 19Z',
        'database' => 'M4 6a8 3.5 0 1 0 16 0 8 3.5 0 1 0-16 0v12a8 3.5 0 0 0 16 0V6M4 12a8 3.5 0 0 0 16 0',
        'tweaks' => 'M3 7h3m5 0h10M3 17h10m5 0h3M6 7a2.5 2.5 0 1 0 5 0 2.5 2.5 0 1 0-5 0M13 17a2.5 2.5 0 1 0 5 0 2.5 2.5 0 1 0-5 0',
        'tools' => 'M21 5a6.3 6.3 0 0 1-8 8L6 20a2 2 0 1 1-3-3l7-7A6.3 6.3 0 0 1 18 2l-4 4 3 3z',
        'search' => 'M3 10.5a7.5 7.5 0 1 0 15 0 7.5 7.5 0 1 0-15 0M16 16l5 5',
        'close' => 'm5 5 14 14M19 5 5 19',
        'trash' => 'M3 6h18M9 6V3h6v3m4 0-1 14q0 1-1 1H7q-1 0-1-1L5 6m5 4v7m4-7v7',
        'refresh' => 'M3 4v6h6M21 20v-6h-6M3.3 10a9 9 0 0 1 16.9-2M20.7 14a9 9 0 0 1-16.9 2',
        'bolt' => 'M13.5 2 4 14h7l-.5 8L20 10h-7z',
        'next' => 'm9 6 6 6-6 6',
        'up-right' => 'M5 19 19 5M6 5h13v13',
        'check' => 'm4 12 5 5L20 6',
        'lock' => 'M5 10h14v11H5zM8 10V7a4 4 0 0 1 8 0v3M12 14v3',
        'clock' => 'M2.5 12a9.5 9.5 0 1 0 19 0 9.5 9.5 0 1 0-19 0M12 6v6l4 2',
    ];

    public static function svg(string $name): string
    {
        $path = self::PATHS[$name];
        return '<svg class="wpsc-icon" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $path . '"/></svg>';
    }
}
