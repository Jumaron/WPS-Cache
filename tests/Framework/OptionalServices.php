<?php

declare(strict_types=1);

// Static analysis signatures only. These optional libraries are supplied by the host.
namespace {
    class WP_CLI
    {
        public static function add_command(string $name, object $command): void {}
        public static function success(string $message): void {}
        public static function line(string $message): void {}
        public static function error(string $message): never { throw new RuntimeException($message); }
    }
}

namespace WP_CLI\Utils {
    interface ProgressBar
    {
        public function tick(): void;
        public function finish(): void;
    }

    function make_progress_bar(string $label, int $count): ProgressBar { throw new \LogicException(); }
}

namespace Predis {
    class Client
    {
        public function __construct(array $parameters) {}
        public function connect(): void {}
        public function ping(): mixed { throw new \LogicException(); }
        public function disconnect(): void {}
    }
}
