<?php

declare(strict_types=1);

final class WPTestState
{
    /** @var array<string, mixed> */
    public static array $options = [];
    /** @var array<string, mixed> */
    public static array $transients = [];
    /** @var array<string, array<int, list<array{0: callable, 1: int}>>> */
    public static array $hooks = [];
    public static array $actionsRun = [];
    /** @var array<string, int> */
    public static array $scheduled = [];
    /** @var array<string, string> */
    public static array $recurrences = [];
    /** @var array<string, array|WP_Error> */
    public static array $responses = [];
    public static array $permalinks = [];
    public static array $evicted = [];
    /** @var array<int, string> */
    public static array $attachmentFiles = [];
    /** @var array<int, array<string, mixed>> */
    public static array $postMeta = [];
    /** @var list<array{url: string, args: array<string, mixed>}> */
    public static array $remoteRequests = [];
    public static bool $admin = false;
    public static bool $externalObjectCache = true;
    public static bool $loggedIn = false;
    public static bool $singular = false;
    public static bool $cart = false;
    public static bool $checkout = false;
    public static bool $account = false;

    public static function reset(): void
    {
        self::$options = [];
        self::$transients = [];
        self::$hooks = [];
        self::$actionsRun = [];
        self::$scheduled = [];
        self::$recurrences = [];
        self::$responses = [];
        self::$permalinks = [];
        self::$evicted = [];
        $GLOBALS['wpdb'] = new WPDBStub();
        self::$attachmentFiles = [];
        self::$postMeta = [];
        self::$remoteRequests = [];
        self::$admin = false;
        self::$externalObjectCache = true;
        self::$loggedIn = false;
        self::$singular = false;
        self::$cart = false;
        self::$checkout = false;
        self::$account = false;
        $_GET = $_POST = $_COOKIE = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => 'example.test',
            'SERVER_SOFTWARE' => 'Apache',
        ];
    }
}

final class WooCommerce {}

final class WPDBStub
{
    public string $last_error = '';
    public array $batchIds = [];
    public string $options = 'wp_options';
    public string $posts = 'wp_posts';
    public string $comments = 'wp_comments';
    public string $term_relationships = 'wp_term_relationships';
    public string $postmeta = 'wp_postmeta';
    public string $commentmeta = 'wp_commentmeta';
    public string $sitemeta = 'wp_sitemeta';
    /** @var list<string> */
    public array $queries = [];

    public function get_col(string $query): array
    {
        $this->queries[] = $query;
        return array_shift($this->batchIds) ?? [];
    }

    public function query(string $query): int
    {
        $this->queries[] = $query;
        return 1;
    }
}

final class WP_Query
{
    public array $posts;

    public function __construct(array $args)
    {
        $size = $args['posts_per_page'];
        $this->posts = array_slice(array_keys(WPTestState::$permalinks), (($args['paged'] ?? 1) - 1) * $size, $size);
    }
}

final class WP_Error
{
    public function __construct(public string $code, public string $message, public array $data = []) {}
    public function get_error_message(): string { return $this->message; }
}

function get_permalink(int $id): string|false { return WPTestState::$permalinks[$id] ?? false; }
final class WP_REST_Response
{
    private array $links = [];

    public function get_links(): array { return $this->links; }
    public function add_link(string $relation, string $href, array $attributes = []): void {
        $this->links[$relation][] = compact('href', 'attributes');
    }
    public function __construct(private mixed $data = null, private int $status = 200, private array $headers = []) {}
    public function get_data(): mixed { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function set_status(int $status): void { $this->status = $status; }
    public function get_headers(): array { return $this->headers; }
    public function header(string $name, string $value, bool $replace = true): void { $this->headers[$name] = $value; }
}

function rest_ensure_response(mixed $value): WP_REST_Response {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response($value);
}
function get_option(string $key, mixed $default = false): mixed { return WPTestState::$options[$key] ?? $default; }
function update_option(string $key, mixed $value): bool { WPTestState::$options[$key] = $value; return true; }
function delete_option(string $key): bool { unset(WPTestState::$options[$key]); return true; }
function get_transient(string $key): mixed { return WPTestState::$transients[$key] ?? false; }
function set_transient(string $key, mixed $value, int $ttl = 0): bool { WPTestState::$transients[$key] = $value; return true; }
function delete_transient(string $key): bool { unset(WPTestState::$transients[$key]); return true; }
function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool { WPTestState::$hooks[$hook][$priority][] = [$callback, $acceptedArgs]; return true; }
function remove_action(string $hook, callable $callback, int $priority = 10): bool {
    foreach (WPTestState::$hooks[$hook][$priority] ?? [] as $index => [$registered]) {
        if ($registered === $callback) {
            unset(WPTestState::$hooks[$hook][$priority][$index]);
            return true;
        }
    }
    return false;
}
function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool { return add_action($hook, $callback, $priority, $acceptedArgs); }
function did_action(string $hook): int { return WPTestState::$actionsRun[$hook] ?? 0; }
function do_action(string $hook, mixed ...$args): void {
    WPTestState::$actionsRun[$hook] = did_action($hook) + 1;
    $groups = WPTestState::$hooks[$hook] ?? [];
    ksort($groups);
    foreach ($groups as $callbacks) {
        foreach ($callbacks as [$callback, $accepted]) {
            $callback(...array_slice($args, 0, $accepted));
        }
    }
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
    $groups = WPTestState::$hooks[$hook] ?? [];
    ksort($groups);
    foreach ($groups as $callbacks) {
        foreach ($callbacks as [$callback, $accepted]) {
            $value = $callback(...array_slice([$value, ...$args], 0, $accepted));
        }
    }
    return $value;
}

function register_activation_hook(string $file, callable $callback): void { add_action('activate_' . basename($file), $callback); }
function register_deactivation_hook(string $file, callable $callback): void { add_action('deactivate_' . basename($file), $callback); }
function wp_next_scheduled(string $hook): int|false { return WPTestState::$scheduled[$hook] ?? false; }
function wp_get_schedule(string $hook): string|false { return WPTestState::$recurrences[$hook] ?? false; }
function wp_schedule_event(int $timestamp, string $recurrence, string $hook): bool {
    WPTestState::$recurrences[$hook] = $recurrence;
    return wp_schedule_single_event($timestamp, $hook);
}
function wp_schedule_single_event(int $timestamp, string $hook): bool {
    WPTestState::$scheduled[$hook] = $timestamp;
    return true;
}
function wp_clear_scheduled_hook(string $hook): int { unset(WPTestState::$scheduled[$hook], WPTestState::$recurrences[$hook]); return 1; }
function wp_cache_flush(): bool { return true; }
function wp_using_ext_object_cache(): bool { return WPTestState::$externalObjectCache; }
function wp_cache_delete_multiple(array $keys, string $group): array {
    WPTestState::$evicted[$group] = array_merge(WPTestState::$evicted[$group] ?? [], $keys);
    return array_fill_keys($keys, true);
}
function wp_cache_set_last_changed(string $group): void {}
function is_multisite(): bool { return false; }
function is_admin(): bool { return WPTestState::$admin; }
function current_user_can(string $capability): bool { return WPTestState::$admin; }
function is_user_logged_in(): bool { return WPTestState::$loggedIn; }
function is_ssl(): bool { return true; }
function is_feed(): bool { return false; }
function is_trackback(): bool { return false; }
function is_singular(): bool { return WPTestState::$singular; }
function is_archive(): bool { return false; }
function is_home(): bool { return false; }
function is_category(): bool { return false; }
function is_tag(): bool { return false; }
function is_tax(): bool { return false; }
function is_cart(): bool { return WPTestState::$cart; }
function is_checkout(): bool { return WPTestState::$checkout; }
function is_account_page(): bool { return WPTestState::$account; }
function home_url(string $path = ''): string { return 'https://example.test' . ($path === '' ? '' : '/' . ltrim($path, '/')); }
function site_url(string $path = ''): string { return home_url($path); }
function get_home_url(): string { return home_url('/'); }
function content_url(string $path = ''): string { return 'https://example.test/wp-content' . ($path === '' ? '' : '/' . ltrim($path, '/')); }
function plugin_dir_path(string $file): string { return rtrim(dirname($file), '/\\') . '/'; }
function plugin_dir_url(string $file): string { return 'https://example.test/wp-content/plugins/WPS-Cache/'; }
function sanitize_text_field(mixed $value): string { return trim(strip_tags((string) $value)); }
function sanitize_key(mixed $value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)) ?? ''; }
function absint(mixed $value): int { return abs((int) $value); }
function esc_url_raw(mixed $value): string { return filter_var((string) $value, FILTER_VALIDATE_URL) ? (string) $value : ''; }
function esc_url(mixed $value): string { return (string) $value; }
function esc_attr(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5); }
function wp_json_encode(mixed $value, int $flags = 0): string|false { return json_encode($value, $flags); }
function wp_salt(string $scheme = 'auth'): string { return 'test-salt-' . $scheme; }
function wp_create_nonce(string $action = '-1'): string { return 'nonce-' . $action; }
function admin_url(string $path = ''): string { return 'https://example.test/wp-admin/' . ltrim($path, '/'); }
function rest_url(string $path = ''): string { return 'https://example.test/wp-json/' . ltrim($path, '/'); }
function add_query_arg(array|string $key, mixed $value = null, ?string $url = null): string {
    $args = is_array($key) ? $key : [(string) $key => $value];
    $target = is_array($key) ? (string) ($value ?? '') : (string) ($url ?? '');
    $separator = str_contains($target, '?') ? '&' : '?';
    return $target . ($args === [] ? '' : $separator . http_build_query($args));
}
function wp_get_upload_dir(): array {
    $directory = WP_CONTENT_DIR . '/uploads';
    @mkdir($directory, 0755, true);
    return ['basedir' => $directory, 'baseurl' => 'https://example.test/wp-content/uploads'];
}
function get_attached_file(int $attachmentId): string|false { return WPTestState::$attachmentFiles[$attachmentId] ?? false; }
function update_meta_cache(string $type, array $ids): array { return []; }
function wp_get_attachment_metadata(int $id): array|false { return WPTestState::$postMeta[$id]['_wp_attachment_metadata'] ?? false; }
function wp_update_attachment_metadata(int $id, array $metadata): bool { return (bool) update_post_meta($id, '_wp_attachment_metadata', $metadata); }
function get_post_meta(int $postId, string $key, bool $single = false): mixed { return WPTestState::$postMeta[$postId][$key] ?? ($single ? '' : []); }
function update_post_meta(int $postId, string $key, mixed $value): int|bool { WPTestState::$postMeta[$postId][$key] = $value; return true; }
function delete_post_meta(int $postId, string $key): bool { unset(WPTestState::$postMeta[$postId][$key]); return true; }
function wp_check_filetype(string $file): array { $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION)); return ['ext' => $extension, 'type' => $extension === 'png' ? 'image/png' : 'image/jpeg']; }
function wp_remote_request(string $url, array $args = []): array|WP_Error { WPTestState::$remoteRequests[] = ['url' => $url, 'args' => $args]; return WPTestState::$responses[$url] ?? ['response' => ['code' => 200], 'body' => '']; }
function wp_safe_remote_request(string $url, array $args = []): array { return wp_remote_request($url, $args); }
function wp_safe_remote_get(string $url, array $args = []): array|WP_Error { return wp_remote_request($url, $args + ['method' => 'GET']); }
function wp_safe_remote_post(string $url, array $args = []): array { return wp_remote_request($url, array_replace($args, ['method' => 'POST'])); }
function wp_remote_retrieve_response_code(array $response): int { return (int) ($response['response']['code'] ?? 0); }
function wp_remote_retrieve_header(array $response, string $key): string|array { return $response['headers'][strtolower($key)] ?? ''; }
function wp_remote_retrieve_body(array $response): string { return (string) ($response['body'] ?? ''); }
function is_wp_error(mixed $thing): bool { return $thing instanceof WP_Error; }
function get_bloginfo(string $show = ''): string { return $show === 'language' ? 'en-US' : ''; }
function __(string $value, string $domain = 'default'): string { return $value; }
function current_time(string $type): string { return '2026-08-14 12:00:00'; }
function current_datetime(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }
function flush_rewrite_rules(): void {}

WPTestState::reset();
