<?php

declare(strict_types=1);

namespace WPSCache\Tests\Unit\Cli;

use WPSCache\Tests\Framework\TestCase;

final class CommandsTest extends TestCase
{
    public function testGlobalUrlOptionCannotTurnATargetedPurgeIntoAFullFlush(): void
    {
        $directory = $this->temporaryDirectory('cli-purge');
        $bootstrap = var_export(dirname(__DIR__, 2) . '/bootstrap.php', true);
        $script = <<<'PHP'
            <?php
            declare(strict_types=1);

            use WPSCache\Bootstrap\Application;

            define('WP_CLI', true);
            define('ABSPATH', __DIR__ . '/');
            define('WP_CONTENT_DIR', __DIR__ . '/wp-content');
            final class WP_CLI
            {
                public static array $commands = [];
                public static function add_command(string $name, callable $handler): void { self::$commands[$name] = $handler; }
                public static function success(string $message): void {}
                public static function error(string $message): never { throw new RuntimeException($message); }
            }
            PHP;
        $script .= "\nrequire {$bootstrap};\n";
        $script .= <<<'PHP'
            Application::boot();
            $home = WPSC_CACHE_DIR . 'html/example.test/';
            mkdir($home . 'page/', 0755, true);
            $purge = WP_CLI::$commands['wps-cache purge'];
            foreach (['--url', '--target'] as $option) {
                file_put_contents($home . 'index.html', 'keep');
                file_put_contents($home . 'page/index.html', 'remove');
                $page = home_url('/page/');
                $_SERVER['argv'] = ['wp', 'wps-cache', 'purge', $option . '=' . $page];
                // WP-CLI removes global options before calling the command.
                $purge([], $option === '--target' ? ['target' => $page] : []);
                if (!is_file($home . 'index.html') || is_file($home . 'page/index.html')) {
                    throw new RuntimeException($option . ' purged the wrong entries.');
                }
            }
            $_SERVER['argv'] = ['wp', '--url=' . home_url('/'), 'wps-cache', 'purge'];
            $purge([], []);
            if (is_file($home . 'index.html')) {
                throw new RuntimeException('Global site selection prevented full purge.');
            }
            $database = WP_CLI::$commands['wps-cache database'];
            try {
                $database([], ['all' => false]);
                throw new LogicException('A negated flag selected all maintenance tasks.');
            } catch (RuntimeException $error) {
                if (!str_contains($error->getMessage(), 'Select --all')) {
                    throw $error;
                }
            }
            $commands = array_keys(WP_CLI::$commands);
            sort($commands);
            echo json_encode($commands);
            PHP;

        $file = $directory . '/cli.php';
        file_put_contents($file, $script);
        $result = $this->runPhp([PHP_BINARY, $file]);
        $this->assertSame([
            'wps-cache database', 'wps-cache images', 'wps-cache preload', 'wps-cache purge', 'wps-cache status',
        ], json_decode($result, true));
    }
}
