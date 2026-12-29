<?php

declare(strict_types=1);

namespace WPSCache\Infrastructure\Server;

function headers_sent(): bool { return \WPTestState::$options['headers_sent'] ?? false; }
function headers_list(): array { return \WPTestState::$options['headers'] ?? []; }
function header(string $header): void { \WPTestState::$options['sent'][] = $header; }

namespace WPSCache\Cache\ReverseProxy;

function headers_sent(): bool { return \WPTestState::$options['headers_sent'] ?? false; }
function headers_list(): array { return \WPTestState::$options['headers'] ?? []; }
function header(string $header, bool $replace = true): void { \WPTestState::$options['sent'][] = $header; }
function get_queried_object_id(): int { return 7; }
function get_the_category(int $postId): array { return [(object) ['term_id' => 3], (object) ['term_id' => 3]]; }
