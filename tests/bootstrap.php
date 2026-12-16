<?php

if (! defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wordpress/');
}

if (! defined('WP_CONTENT_DIR')) {
    define('WP_CONTENT_DIR', ABSPATH . 'wp-content');
    if (! is_dir(WP_CONTENT_DIR)) {
        @mkdir(WP_CONTENT_DIR, 0755, true);
    }
}

if (! is_dir(ABSPATH . 'wp-admin/includes')) {
    @mkdir(ABSPATH . 'wp-admin/includes', 0755, true);
}
if (! is_dir(ABSPATH . 'wp-includes')) {
    @mkdir(ABSPATH . 'wp-includes', 0755, true);
}
foreach ([
    'file.php',
    'misc.php',
    'class-wp-upgrader.php',
    'class-language-pack-upgrader.php',
    'class-wp-upgrader-skin.php',
    'class-automatic-upgrader-skin.php',
    'plugin.php',
    'theme.php',
    'class-core-upgrader.php',
    'class-wp-ajax-upgrader-skin.php',
    'update.php',
    'revision.php',
    'plugin-install.php',
] as $stubFile) {
    if (! file_exists(ABSPATH . 'wp-admin/includes/' . $stubFile)) {
        @touch(ABSPATH . 'wp-admin/includes/' . $stubFile);
    }
}
if (! file_exists(ABSPATH . 'wp-includes/update.php')) {
    @touch(ABSPATH . 'wp-includes/update.php');
}


if (! defined('CLOCKWORK_COMPANION_VERSION')) {
    if (preg_match("/define\\('CLOCKWORK_COMPANION_VERSION',\\s*'([^\x27]+)'\\)/", file_get_contents(dirname(__DIR__) . '/clockwork-companion.php'), $matches)) {
        define('CLOCKWORK_COMPANION_VERSION', $matches[1]);
    } else {
        define('CLOCKWORK_COMPANION_VERSION', '1.36.0');
    }
}

if (! defined('CLOCKWORK_RENEGADE_DIR')) {
    define('CLOCKWORK_RENEGADE_DIR', dirname(__DIR__));
}

if (! defined('CLOCKWORK_COMPANION_DIR')) {
    define('CLOCKWORK_COMPANION_DIR', dirname(__DIR__));
}

if (! defined('CLOCKWORK_COMPANION_FILE')) {
    define('CLOCKWORK_COMPANION_FILE', dirname(__DIR__) . '/clockwork-companion.php');
}

if (! defined('CLOCKWORK_COMPANION_NAMESPACE')) {
    define('CLOCKWORK_COMPANION_NAMESPACE', 'clockwork/v1');
}

// In-memory options and hooks storage
$GLOBALS['wp_test_options'] = [];
$GLOBALS['wp_test_filters'] = [];
$GLOBALS['wp_test_actions'] = [];
$GLOBALS['wp_test_current_user'] = null;
$GLOBALS['wp_test_current_user_can'] = true;
$GLOBALS['wp_test_menu_pages'] = [];
$GLOBALS['wp_test_submenu_pages'] = [];

if (! class_exists('WP_User')) {
    class WP_User
    {
        public string $user_email = '';

        public int $ID = 0;

        public string $user_login = '';

        public string $display_name = '';

        /** @var array<int, string> */
        public array $roles = [];

        /**
         * Email stays the first argument: Menu::currentUserIsAgency() is the
         * oldest consumer of this stub and every existing test constructs
         * users positionally by email.
         *
         * @param  array<int, string>  $roles
         */
        public function __construct(
            string $email = '',
            int $id = 0,
            string $login = '',
            array $roles = [],
            string $displayName = ''
        ) {
            $this->user_email = $email;
            $this->ID = $id;
            $this->user_login = $login;
            $this->roles = $roles;
            $this->display_name = $displayName !== '' ? $displayName : $login;
        }
    }
}

// In-memory user store for the user-meta / get_userdata stubs below.
// Tests register users with $GLOBALS['wp_test_users'][$id] = new WP_User(...)
// and read/write meta through the normal WP functions.
$GLOBALS['wp_test_users'] = [];
$GLOBALS['wp_test_user_meta'] = [];

if (! function_exists('get_userdata')) {
    function get_userdata(int $userId): WP_User|false
    {
        return $GLOBALS['wp_test_users'][$userId] ?? false;
    }
}

if (! function_exists('user_can')) {
    function user_can(int|WP_User $userId, string $capability): bool
    {
        // Core accepts a user ID or a WP_User.
        $user = $userId instanceof WP_User ? $userId : ($GLOBALS['wp_test_users'][$userId] ?? null);
        if (! $user) {
            return false;
        }

        // Only the distinction the 2FA code actually leans on: administrators
        // have manage_options, editors do not.
        if ($capability === 'manage_options') {
            return in_array('administrator', $user->roles, true);
        }

        return true;
    }
}

if (! function_exists('get_user_meta')) {
    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        $value = $GLOBALS['wp_test_user_meta'][$userId][$key] ?? '';

        return $single ? $value : [$value];
    }
}

if (! function_exists('update_user_meta')) {
    function update_user_meta(int $userId, string $key, mixed $value): bool
    {
        // Lets a test simulate a failed write for one meta key.
        if (! empty($GLOBALS['wp_test_update_user_meta_fails'][$key])) {
            return false;
        }
        $GLOBALS['wp_test_user_meta'][$userId][$key] = $value;

        return true;
    }
}

if (! function_exists('delete_user_meta')) {
    function delete_user_meta(int $userId, string $key, mixed $value = ''): bool
    {
        unset($GLOBALS['wp_test_user_meta'][$userId][$key]);

        return true;
    }
}

if (! function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        $user = $GLOBALS['wp_test_current_user'] ?? null;

        return $user ? (int) $user->ID : 0;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $option, mixed $default = false): mixed
    {
        return $GLOBALS['wp_test_options'][$option] ?? $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $option, mixed $value, bool $autoload = true): bool
    {
        // Lets a test simulate a failed DB write for one option name.
        if (! empty($GLOBALS['wp_test_update_option_fails'][$option])) {
            return false;
        }
        $GLOBALS['wp_test_options'][$option] = $value;
        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option(string $option): bool
    {
        unset($GLOBALS['wp_test_options'][$option]);
        return true;
    }
}

if (! function_exists('get_transient')) {
    function get_transient(string $transient): mixed
    {
        return $GLOBALS['wp_test_transients'][$transient] ?? false;
    }
}

if (! function_exists('set_transient')) {
    function set_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['wp_test_transients'][$transient] = $value;
        return true;
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient(string $transient): bool
    {
        unset($GLOBALS['wp_test_transients'][$transient]);
        return true;
    }
}



if (! function_exists('delete_site_transient')) {
    function delete_site_transient(string $transient): bool
    {
        unset($GLOBALS['wp_test_transients']['site_' . $transient]);
        return true;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $tag, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['wp_test_filters'][$tag][] = $callback;
        return true;
    }
}

if (! function_exists('add_action')) {
    function add_action(string $tag, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['wp_test_actions'][$tag][] = $callback;
        $GLOBALS['wp_test_action_priorities'][$tag][] = $priority;
        return true;
    }
}

if (! function_exists('wp_set_current_user')) {
    function wp_set_current_user(int $id): void
    {
        $GLOBALS['wp_test_current_user_set'][] = $id;
    }
}

if (! function_exists('apply_filters')) {
    /**
     * Runs callbacks registered through the add_filter() stub above, in
     * registration order, so filter-driven behaviour is actually exercised
     * rather than silently skipped.
     */
    function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
    {
        foreach ($GLOBALS['wp_test_filters'][$tag] ?? [] as $callback) {
            $value = $callback($value, ...$args);
        }

        return $value;
    }
}

if (! function_exists('is_email')) {
    function is_email(string $email): string|false
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? false : $email;
    }
}

if (! function_exists('home_url')) {
    function home_url(string $path = ''): string
    {
        return ($GLOBALS['wp_test_home_url'] ?? 'https://example.test') . $path;
    }
}

if (! function_exists('esc_js')) {
    function esc_js(string $text): string
    {
        return addslashes($text);
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (! function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (! function_exists('sanitize_email')) {
    function sanitize_email(string $email): string
    {
        return filter_var(trim($email), FILTER_VALIDATE_EMAIL) ? trim($email) : '';
    }
}

if (! function_exists('sanitize_key')) {
    function sanitize_key(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
    }
}

if (! function_exists('esc_url_raw')) {
    function esc_url_raw(string $url): string
    {
        return filter_var($url, FILTER_SANITIZE_URL) ?: '';
    }
}

if (! function_exists('esc_url')) {
    function esc_url(string $url): string
    {
        return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('plugins_url')) {
    function plugins_url(string $path = '', string $plugin = ''): string
    {
        return 'https://example.com/wp-content/mu-plugins/' . ltrim($path, '/');
    }
}

if (! function_exists('admin_url')) {
    function admin_url(string $path = ''): string
    {
        return 'https://example.com/wp-admin/' . ltrim($path, '/');
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $capability): bool
    {
        // Defaults to true so the many tests that never think about
        // capabilities keep passing; set the global to false to exercise a
        // denial path.
        return $GLOBALS['wp_test_current_user_can'] ?? true;
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce(string $action): string
    {
        return 'test_nonce_' . md5($action);
    }
}

if (! function_exists('wp_verify_nonce')) {
    function wp_verify_nonce(string $nonce, string $action): bool
    {
        return $nonce === 'test_nonce_' . md5($action);
    }
}

if (! function_exists('wp_get_current_user')) {
    function wp_get_current_user(): ?WP_User
    {
        return $GLOBALS['wp_test_current_user'] ?? new WP_User('admin@clientdomain.com');
    }
}

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        public function __construct(
            protected string $method = 'GET',
            protected string $route = '',
            protected ?array $jsonParams = [],
            protected array $headers = [],
            protected string $body = ''
        ) {}

        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
        public function get_json_params(): ?array { return $this->jsonParams; }
        public function get_header(string $header): ?string {
            $normalized = str_replace('-', '_', strtolower($header));
            foreach ($this->headers as $k => $v) {
                if (str_replace('-', '_', strtolower($k)) === $normalized) {
                    return $v;
                }
            }
            return null;
        }
        public function set_body(string $body): void { $this->body = $body; }
        public function set_param(string $key, mixed $value): void { $this->jsonParams[$key] = $value; }
        public function get_body(): string { return $this->body ?: (!empty($this->jsonParams) ? json_encode($this->jsonParams) : ''); }
        public function get_param(string $key): mixed { return $this->jsonParams[$key] ?? null; }
        public function get_params(): array { return (array) $this->jsonParams; }
        protected array $queryParams = [];
        public function set_query_params(array $params): void { $this->queryParams = $params; }
        public function get_query_params(): array { return $this->queryParams; }
    }
}

// WordPress Comments stubs
$GLOBALS['wp_test_comments'] = [];

if (! function_exists('get_comments')) {
    function get_comments(array $args = []): array
    {
        $all = $GLOBALS['wp_test_comments'] ?? [];
        $status = $args['status'] ?? 'all';
        $filtered = [];
        foreach ($all as $c) {
            if ($status === 'all' || ($c->comment_approved ?? '') === $status) {
                $filtered[] = $c;
            }
        }
        $offset = (int) ($args['offset'] ?? 0);
        $number = (int) ($args['number'] ?? 20);
        return array_slice($filtered, $offset, $number);
    }
}

if (! function_exists('wp_count_comments')) {
    function wp_count_comments(): object
    {
        $counts = (object) [
            'approved' => 0,
            'moderated' => 0,
            'spam' => 0,
            'trash' => 0,
            'total_comments' => 0,
        ];
        foreach ($GLOBALS['wp_test_comments'] ?? [] as $c) {
            $counts->total_comments++;
            if (($c->comment_approved ?? '') === '1' || ($c->comment_approved ?? '') === 'approve') {
                $counts->approved++;
            } elseif (($c->comment_approved ?? '') === '0' || ($c->comment_approved ?? '') === 'hold') {
                $counts->moderated++;
            } elseif (($c->comment_approved ?? '') === 'spam') {
                $counts->spam++;
            } elseif (($c->comment_approved ?? '') === 'trash') {
                $counts->trash++;
            }
        }
        return $counts;
    }
}

if (! function_exists('wp_set_comment_status')) {
    function wp_set_comment_status(int $comment_id, string $status): bool
    {
        foreach ($GLOBALS['wp_test_comments'] ?? [] as $c) {
            if ((int) $c->comment_ID === $comment_id) {
                $c->comment_approved = ($status === 'approve') ? '1' : (($status === 'hold') ? '0' : $status);
                return true;
            }
        }
        return false;
    }
}

if (! function_exists('wp_trash_comment')) {
    function wp_trash_comment(int $comment_id): bool
    {
        return wp_set_comment_status($comment_id, 'trash');
    }
}

if (! function_exists('wp_spam_comment')) {
    function wp_spam_comment(int $comment_id): bool
    {
        return wp_set_comment_status($comment_id, 'spam');
    }
}

if (! function_exists('wp_delete_comment')) {
    function wp_delete_comment(int $comment_id, bool $force = false): bool
    {
        foreach ($GLOBALS['wp_test_comments'] ?? [] as $k => $c) {
            if ((int) $c->comment_ID === $comment_id) {
                unset($GLOBALS['wp_test_comments'][$k]);
                return true;
            }
        }
        return false;
    }
}

if (! function_exists('get_the_title')) {
    function get_the_title(int $post_id): string
    {
        return 'Post #' . $post_id;
    }
}

if (! function_exists('get_permalink')) {
    function get_permalink(int $post_id): string
    {
        return 'https://example.com/?p=' . $post_id;
    }
}

if (! function_exists('esc_sql')) {
    function esc_sql(string $data): string
    {
        $escaped = addslashes($data);

        // Mirror core: wpdb::_real_escape() ends with add_placeholder_escape(),
        // which swaps every "%" for a per-request token. A stub that skips
        // this hides exactly the bug DatabaseDumperTest exists to catch.
        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (is_object($wpdb) && method_exists($wpdb, 'add_placeholder_escape')) {
            return $wpdb->add_placeholder_escape($escaped);
        }

        return $escaped;
    }
}

if (! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public function __construct(
            public mixed $data = null,
            public int $status = 200,
            public array $headers = []
        ) {}

        public function get_data(): mixed { return $this->data; }
        public function get_status(): int { return $this->status; }
        protected ?string $matchedRoute = null;
        public function set_matched_route(string $route): void { $this->matchedRoute = $route; }
        public function get_matched_route(): ?string { return $this->matchedRoute; }
        public function header(string $key, string $value, bool $replace = true): void { $this->headers[$key] = $value; }
        /** @return array<string, string> */
        public function get_headers(): array { return $this->headers; }
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
    {
        $GLOBALS['wp_test_routes'][$namespace . $route] = $args;
        return true;
    }
}

// Autoload Companion classes
spl_autoload_register(function (string $class): void {
    $prefix = 'ClockworkCompanion\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';

    if (is_file($path)) {
        require_once $path;
    }
});

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public function __construct(
            protected string $code = '',
            protected string $message = '',
            protected mixed $data = null
        ) {}

        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
        public function get_error_data(): mixed { return $this->data; }
        // An error constructed with a code holds one error, as in core.
        public function has_errors(): bool { return $this->code !== ''; }
        /** @return array<int, string> */
        public function get_error_messages(): array { return $this->code !== '' ? [$this->message] : []; }
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $options = 0, int $depth = 512): string|false
    {
        return json_encode($data, $options, $depth);
    }
}

if (! defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

if (! defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (! defined('ARRAY_N')) {
    define('ARRAY_N', 'ARRAY_N');
}

if (! function_exists('delete_site_option')) {
    function delete_site_option(string $option): bool
    {
        // Network options live in their own store when a test enables multisite.
        if (! empty($GLOBALS['wp_test_is_multisite'])) {
            unset($GLOBALS['wp_test_site_options'][$option]);

            return true;
        }

        return delete_option($option);
    }
}

if (! function_exists('is_multisite')) {
    function is_multisite(): bool
    {
        // Single-site unless a test opts in.
        return ! empty($GLOBALS['wp_test_is_multisite']);
    }
}

if (! function_exists('wp_add_privacy_policy_content')) {
    function wp_add_privacy_policy_content(string $plugin_name, string $policy_text): void
    {
        $GLOBALS['wp_test_privacy_content'][$plugin_name] = $policy_text;
    }
}

if (! function_exists('wp_kses_post')) {
    function wp_kses_post(string $content): string
    {
        return $content;
    }
}

if (! class_exists('wpdb')) {
    class wpdb
    {
        public string $prefix = 'wp_';
        public string $options = 'wp_options';
        public string $comments = 'wp_comments';
        public string $posts = 'wp_posts';
        public string $postmeta = 'wp_postmeta';
        public string $commentmeta = 'wp_commentmeta';
        public string $termmeta = 'wp_termmeta';
        public string $terms = 'wp_terms';
        public string $users = 'wp_users';
        public array $queries = [];
        /** option_name => true for rows written via INSERT IGNORE */
        public array $insertedOptions = [];

        public function query(string $query): int
        {
            $this->queries[] = $query;
            // Emulate the unique option_name key for INSERT IGNORE.
            if (preg_match("/^INSERT IGNORE INTO \S+ \(option_name[^)]*\) VALUES \('([^']+)'/", $query, $m)) {
                if (isset($this->insertedOptions[$m[1]])) {
                    return 0;
                }
                $this->insertedOptions[$m[1]] = true;
            }
            return 1;
        }

        public function prepare(string $query, mixed ...$args): string
        {
            foreach ($args as $arg) {
                $query = preg_replace('/%[sd]/', "'".addslashes((string) $arg)."'", $query, 1);
            }

            return $query;
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function get_var(?string $query = null, int $x = 0, int $y = 0): mixed
        {
            return null;
        }

        public function get_results(?string $query = null, string $output = 'ARRAY_A'): array
        {
            return [];
        }

        public function get_col(?string $query = null, int $x = 0): array
        {
            return [];
        }

        public function db_version(): string
        {
            return '8.0.36';
        }

        public function db_server_info(): string
        {
            return 'MySQL 8.0.36';
        }

        // Gatekeeper: Store and Schema call these on the shared stub when a
        // test does not swap in tests/Fakes/GatekeeperWpdb.php.
        public function suppress_errors(bool $suppress = true): bool
        {
            return true;
        }

        public function get_charset_collate(): string
        {
            return '';
        }

        public function get_row(?string $query = null, string $output = 'ARRAY_A', int $y = 0): mixed
        {
            return null;
        }

        public function delete(string $table, array $where, array|string $where_format = []): int|false
        {
            return 1;
        }
    }
}

$GLOBALS['wpdb'] = new wpdb();

if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (! function_exists('_e')) {
    function _e(string $text, string $domain = 'default'): void
    {
        echo $text;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_attr__')) {
    function esc_attr__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_html_e')) {
    function esc_html_e(string $text, string $domain = 'default'): void
    {
        echo esc_html__($text, $domain);
    }
}

if (! function_exists('esc_attr_e')) {
    function esc_attr_e(string $text, string $domain = 'default'): void
    {
        echo esc_attr__($text, $domain);
    }
}

if (! function_exists('wp_kses')) {
    function wp_kses(string $content, array $allowed_html): string
    {
        return $content;
    }
}

if (! function_exists('wp_kses_post')) {
    function wp_kses_post(string $content): string
    {
        return $content;
    }
}

if (! function_exists('wp_parse_url')) {
    function wp_parse_url(string $url, int $component = -1): mixed
    {
        return $component === -1 ? parse_url($url) : parse_url($url, $component);
    }
}

if (! function_exists('_n')) {
    function _n(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        return $number === 1 ? $single : $plural;
    }
}

if (! function_exists('number_format_i18n')) {
    function number_format_i18n(int|float $number, int $decimals = 0): string
    {
        return number_format((float) $number, $decimals);
    }
}

if (! function_exists('wp_get_translation_updates')) {
    function wp_get_translation_updates(): array
    {
        return $GLOBALS['wp_test_translation_updates'] ?? [];
    }
}

if (! function_exists('WP_Filesystem')) {
    function WP_Filesystem(): bool
    {
        return true;
    }
}

if (! class_exists('Automatic_Upgrader_Skin')) {
    class Automatic_Upgrader_Skin
    {
        public array $messages = [];
        public function get_upgrade_messages(): array
        {
            return $this->messages;
        }
        public function get_errors(): object
        {
            return new class {
                public function has_errors(): bool { return false; }
                public function get_error_messages(): array { return []; }
            };
        }
    }
}

if (! class_exists('Language_Pack_Upgrader')) {
    class Language_Pack_Upgrader
    {
        public function __construct(public mixed $skin = null) {}

        public function bulk_upgrade(array $language_updates = [], array $args = []): mixed
        {
            if (isset($GLOBALS['wp_test_bulk_upgrade_result'])) {
                return $GLOBALS['wp_test_bulk_upgrade_result'];
            }
            return [true];
        }
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if (! function_exists('get_site_transient')) {
    function get_site_transient(string $transient): mixed
    {
        return get_transient($transient);
    }
}

if (! function_exists('get_plugins')) {
    function get_plugins(): array
    {
        return $GLOBALS['wp_test_plugins'] ?? [];
    }
}

if (! function_exists('wp_get_themes')) {
    function wp_get_themes(): array
    {
        return $GLOBALS['wp_test_themes'] ?? [];
    }
}

if (! function_exists('get_bloginfo')) {
    function get_bloginfo(string $show = 'name'): string
    {
        return '6.7';
    }
}

if (! function_exists('wp_get_theme')) {
    function wp_get_theme(): object
    {
        return new class {
            public function get(string $header): string { return '1.0'; }
            public function get_stylesheet(): string { return 'twentytwentyfour'; }
        };
    }
}

if (! function_exists('get_site_option')) {
    function get_site_option(string $option, mixed $default = false): mixed
    {
        // Network options live in their own store when a test enables multisite.
        if (! empty($GLOBALS['wp_test_is_multisite'])) {
            return $GLOBALS['wp_test_site_options'][$option] ?? $default;
        }

        return get_option($option, $default);
    }
}

if (! function_exists('get_stylesheet')) {
    function get_stylesheet(): string
    {
        return 'twentytwentyfive';
    }
}

if (! function_exists('get_template')) {
    function get_template(): string
    {
        return 'twentytwentyfive';
    }
}

if (! function_exists('get_users')) {
    function get_users(): array
    {
        return [];
    }
}

if (! function_exists('_get_cron_array')) {
    function _get_cron_array(): array
    {
        return [];
    }
}

if (! function_exists('is_plugin_active')) {
    function is_plugin_active(string $plugin): bool
    {
        return in_array($plugin, $GLOBALS['wp_test_active_plugins'] ?? [], true);
    }
}

if (! defined('WP_PLUGIN_DIR')) {
    define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
}

if (! function_exists('wp_delete_post_revision')) {
    function wp_delete_post_revision(int $id): bool
    {
        return true;
    }
}

if (! function_exists('wp_delete_post')) {
    function wp_delete_post(int $id, bool $force = false): bool
    {
        return true;
    }
}

if (! function_exists('activate_plugin')) {
    function activate_plugin(string $slug, string $redirect = '', bool $networkWide = false, bool $silent = false): mixed
    {
        if (isset($GLOBALS['wp_test_activate_plugin_error'])) {
            return $GLOBALS['wp_test_activate_plugin_error'];
        }
        $GLOBALS['wp_test_active_plugins'][] = $slug;
        if (! $networkWide && isset($GLOBALS['wp_test_options']['active_plugins']) && is_array($GLOBALS['wp_test_options']['active_plugins'])) {
            $current = $GLOBALS['wp_test_options']['active_plugins'];
            if (! in_array($slug, $current, true)) {
                $current[] = $slug;
            }
            sort($current);
            update_option('active_plugins', $current);
        }
        return null;
    }
}

if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete(string|int $key, string $group = ''): bool
    {
        $groupKey = $group . ':' . $key;
        unset($GLOBALS['wp_test_object_cache'][$groupKey], $GLOBALS['wp_test_object_cache_expire'][$groupKey]);
        return true;
    }
}

if (! function_exists('deactivate_plugins')) {
    function deactivate_plugins(string|array $plugins, bool $silent = false, ?bool $networkWide = null): void
    {
        $slugs = (array) $plugins;
        $active = $GLOBALS['wp_test_active_plugins'] ?? [];
        $GLOBALS['wp_test_active_plugins'] = array_values(array_diff($active, $slugs));
    }
}

if (! function_exists('delete_plugins')) {
    function delete_plugins(array $plugins): bool|\WP_Error
    {
        if (isset($GLOBALS['wp_test_delete_plugins_result'])) {
            return $GLOBALS['wp_test_delete_plugins_result'];
        }
        return true;
    }
}

if (! function_exists('plugins_api')) {
    function plugins_api(string $action, array|object $args = []): object
    {
        if (isset($GLOBALS['wp_test_plugins_api_result'])) {
            return $GLOBALS['wp_test_plugins_api_result'];
        }
        return (object) [
            'name'          => 'Classic Editor',
            'slug'          => 'classic-editor',
            'version'       => '1.6.5',
            'download_link' => 'https://downloads.wordpress.org/plugin/classic-editor.1.6.5.zip',
        ];
    }
}

if (! function_exists('is_plugin_active_for_network')) {
    function is_plugin_active_for_network(string $slug): bool
    {
        return ! empty($GLOBALS['wp_test_network_active_plugins'][$slug]);
    }
}

if (! function_exists('get_home_url')) {
    function get_home_url(?int $blog_id = null, string $path = '', ?string $scheme = null): string
    {
        return 'https://example.com' . $path;
    }
}

if (! function_exists('get_site_url')) {
    function get_site_url(?int $blog_id = null, string $path = '', ?string $scheme = null): string
    {
        return 'https://example.com' . $path;
    }
}

if (! function_exists('is_ssl')) {
    function is_ssl(): bool
    {
        return true;
    }
}

if (! function_exists('wp_upload_dir')) {
    function wp_upload_dir(?string $time = null, bool $create_dir = true, bool $refresh_cache = false): array
    {
        return [
            'path'    => WP_CONTENT_DIR . '/uploads/2026/09',
            'url'     => 'https://example.com/wp-content/uploads/2026/09',
            'subdir'  => '/2026/09',
            'basedir' => WP_CONTENT_DIR . '/uploads',
            'baseurl' => 'https://example.com/wp-content/uploads',
            'error'   => false,
        ];
    }
}

if (! class_exists('WP_Ajax_Upgrader_Skin')) {
    class WP_Ajax_Upgrader_Skin
    {
        public function get_errors(): \WP_Error
        {
            return new \WP_Error();
        }
    }
}

if (! class_exists('Plugin_Upgrader')) {
    class Plugin_Upgrader
    {
        public function __construct(public mixed $skin = null) {}

        public function install(string $package, array $args = []): bool|\WP_Error
        {
            if (isset($GLOBALS['wp_test_plugin_upgrader_install_result'])) {
                return $GLOBALS['wp_test_plugin_upgrader_install_result'];
            }
            return true;
        }

        public function plugin_info(): string
        {
            return 'classic-editor/classic-editor.php';
        }
    }
}

if (! function_exists('get_temp_dir')) {
    function get_temp_dir(): string
    {
        return sys_get_temp_dir();
    }
}

if (! function_exists('wp_generate_password')) {
    function wp_generate_password(int $length = 12, bool $special_chars = true, bool $extra_special_chars = false): string
    {
        return substr(bin2hex(random_bytes(8)), 0, $length);
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit(string $value): string
    {
        return rtrim($value, '/\\') . '/';
    }
}

if (! function_exists('get_user_meta')) {
    function get_user_meta(int $user_id, string $key = '', bool $single = false): mixed
    {
        return $single ? '' : [];
    }
}

if (! function_exists('update_user_meta')) {
    function update_user_meta(int $user_id, string $meta_key, mixed $meta_value, mixed $prev_value = ''): bool|int
    {
        return true;
    }
}

if (! function_exists('wp_unslash')) {
    function wp_unslash(mixed $val): mixed
    {
        return is_string($val) ? stripslashes($val) : $val;
    }
}

if (! function_exists('wp_remote_post')) {
    function wp_remote_post(string $url, array $args = []): array|\WP_Error
    {
        // A test can install a callable to answer (and inspect) requests.
        $GLOBALS['wp_test_remote_post_calls'][] = ['url' => $url, 'args' => $args];
        if (isset($GLOBALS['wp_test_remote_post']) && is_callable($GLOBALS['wp_test_remote_post'])) {
            return ($GLOBALS['wp_test_remote_post'])($url, $args);
        }

        return ['response' => ['code' => 200]];
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get(string $url, array $args = []): array|\WP_Error
    {
        // A test can install a callable to answer (and inspect) requests.
        $GLOBALS['wp_test_remote_get_calls'][] = ['url' => $url, 'args' => $args];
        if (isset($GLOBALS['wp_test_remote_get']) && is_callable($GLOBALS['wp_test_remote_get'])) {
            return ($GLOBALS['wp_test_remote_get'])($url, $args);
        }

        return ['response' => ['code' => 200]];
    }
}

if (! function_exists('wp_die')) {
    function wp_die($message = '', $title = '', $args = []) {
        $status = is_int($title) ? $title : (is_array($args) && isset($args['response']) ? $args['response'] : 500);
        throw new RuntimeException("wp_die [{$status}]: " . (is_scalar($message) ? $message : ''));
    }
}

if (! function_exists('wp_send_json_error')) {
    function wp_send_json_error(mixed $data = null, ?int $status_code = null, int $options = 0): void
    {
        $status = $status_code ?? 400;
        $message = is_array($data) ? ($data['message'] ?? json_encode($data)) : (string) $data;
        throw new RuntimeException("wp_send_json_error [{$status}]: {$message}");
    }
}

if (! function_exists('check_ajax_referer')) {
    function check_ajax_referer(string|int $action = -1, string|false $query_arg = false, bool $die = true): int|false
    {
        return 1;
    }
}

if (! function_exists('add_menu_page')) {
    function add_menu_page(string $page_title, string $menu_title, string $capability, string $menu_slug, ?callable $callback = null, string $icon_url = '', ?int $position = null): string
    {
        $GLOBALS['wp_test_menu_pages'][$menu_slug] = [
            'page_title' => $page_title,
            'menu_title' => $menu_title,
            'capability' => $capability,
            'callback' => $callback,
        ];
        return $menu_slug;
    }
}

if (! function_exists('add_submenu_page')) {
    function add_submenu_page(?string $parent_slug, string $page_title, string $menu_title, string $capability, string $menu_slug, ?callable $callback = null, ?int $position = null): string|false
    {
        $GLOBALS['wp_test_submenu_pages'][$parent_slug ?? ''][$menu_slug] = [
            'page_title' => $page_title,
            'menu_title' => $menu_title,
            'capability' => $capability,
            'callback' => $callback,
        ];
        return $menu_slug;
    }
}

if (! function_exists('remove_submenu_page')) {
    function remove_submenu_page(string $menu_slug, string $submenu_slug): array|false
    {
        if (isset($GLOBALS['wp_test_submenu_pages'][$menu_slug][$submenu_slug])) {
            $item = $GLOBALS['wp_test_submenu_pages'][$menu_slug][$submenu_slug];
            unset($GLOBALS['wp_test_submenu_pages'][$menu_slug][$submenu_slug]);
            return $item;
        }
        return false;
    }
}

if (! function_exists('wp_safe_redirect')) {
    function wp_safe_redirect(string $location, int $status = 302): bool
    {
        $GLOBALS['wp_test_last_redirect'] = $location;
        return true;
    }
}

if (! function_exists('wp_is_rest_endpoint')) {
    function wp_is_rest_endpoint(): bool
    {
        return ! empty($GLOBALS['wp_test_is_rest']);
    }
}

if (! function_exists('wp_doing_ajax')) {
    function wp_doing_ajax(): bool
    {
        return ! empty($GLOBALS['wp_test_doing_ajax']);
    }
}

if (! function_exists('wp_nonce_field')) {
    function wp_nonce_field(string|int $action = -1, string $name = '_wpnonce', bool $referer = true, bool $echo = true): string
    {
        $field = '<input type="hidden" name="' . esc_attr($name) . '" value="test_nonce" />';
        if ($echo) {
            echo $field;
        }
        return $field;
    }
}


// ---------------------------------------------------------------------------
// plugins-a stubs: login, SSO and security-header helpers. Every stub is
// guarded, so whichever bootstrap block defines a function first wins.
// ---------------------------------------------------------------------------

if (! function_exists('sanitize_user')) {
    function sanitize_user(string $username, bool $strict = false): string
    {
        return $strict ? (string) preg_replace('/[^a-z0-9 _.\-@]/i', '', $username) : trim($username);
    }
}

if (! function_exists('get_user_by')) {
    function get_user_by(string $field, int|string $value): WP_User|false
    {
        foreach ($GLOBALS['wp_test_users'] ?? [] as $user) {
            if (($field === 'id' && (int) $user->ID === (int) $value)
                || ($field === 'login' && $user->user_login === (string) $value)
                || ($field === 'email' && $user->user_email === (string) $value)) {
                return $user;
            }
        }

        return false;
    }
}

if (! function_exists('do_action')) {
    /** Records every fired action and runs callbacks added via add_action(). */
    function do_action(string $tag, mixed ...$args): void
    {
        $GLOBALS['wp_test_did_actions'][$tag][] = $args;
        foreach ($GLOBALS['wp_test_actions'][$tag] ?? [] as $callback) {
            $callback(...$args);
        }
    }
}

if (! function_exists('did_action')) {
    function did_action(string $tag): int
    {
        return count($GLOBALS['wp_test_did_actions'][$tag] ?? []);
    }
}

if (! function_exists('wp_set_auth_cookie')) {
    function wp_set_auth_cookie(int $userId, bool $remember = false, bool|string $secure = '', string $token = ''): void
    {
        $GLOBALS['wp_test_auth_cookie_set'][] = $userId;
    }
}

if (! function_exists('wp_clear_auth_cookie')) {
    function wp_clear_auth_cookie(): void
    {
    }
}

if (! function_exists('wp_login_url')) {
    function wp_login_url(string $redirect = ''): string
    {
        return 'https://example.com/wp-login.php';
    }
}

if (! function_exists('add_query_arg')) {
    function add_query_arg(mixed ...$args): string
    {
        if (is_array($args[0])) {
            $params = $args[0];
            $url = (string) ($args[1] ?? '');
        } else {
            $params = [(string) $args[0] => $args[1]];
            $url = (string) ($args[2] ?? '');
        }

        // Like core's build_query(): keys and values are NOT encoded.
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . implode('&', $pairs);
    }
}


if (! function_exists('is_user_logged_in')) {
    function is_user_logged_in(): bool
    {
        // Opt-in per test: many tests leave a current user behind.
        // (Also used by the plugins-b maintenance-bypass tests.)
        return ! empty($GLOBALS['wp_test_logged_in']);
    }
}

if (! function_exists('nocache_headers')) {
    function nocache_headers(): void
    {
        $GLOBALS['wp_test_nocache_headers'] = ($GLOBALS['wp_test_nocache_headers'] ?? 0) + 1;
    }
}

if (! function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
    {
        return trim(strip_tags($text));
    }
}

if (! function_exists('wp_normalize_path')) {
    function wp_normalize_path(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return (string) preg_replace('|(?<=.)/+|', '/', $path);
    }
}
if (! function_exists('wp_nonce_url')) {
    function wp_nonce_url(string $url, string|int $action = -1, string $name = '_wpnonce'): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . $name . '=' . wp_create_nonce((string) $action);
    }
}
if (! function_exists('get_sites')) {
    function get_sites(array $args = []): array
    {
        return $GLOBALS['wp_test_site_ids'] ?? [1];
    }
}

if (! function_exists('switch_to_blog')) {
    /** Points $wpdb's per-blog table names at the blog, as core does. */
    function switch_to_blog(int $blogId): bool
    {
        $GLOBALS['wp_test_blog_stack'][] = $blogId;
        $prefix = $blogId > 1 ? 'wp_' . $blogId . '_' : 'wp_';
        $GLOBALS['wpdb']->prefix = $prefix;
        $GLOBALS['wpdb']->options = $prefix . 'options';

        return true;
    }
}

if (! function_exists('restore_current_blog')) {
    function restore_current_blog(): bool
    {
        array_pop($GLOBALS['wp_test_blog_stack']);
        $GLOBALS['wpdb']->prefix = 'wp_';
        $GLOBALS['wpdb']->options = 'wp_options';

        return true;
    }
}

if (! function_exists('get_current_network_id')) {
    function get_current_network_id(): int
    {
        return 1;
    }
}
// ---- end plugins-a stubs ----

// ---- plugins-a stubs: updater helpers ----
foreach (['class-plugin-upgrader.php', 'class-plugin-upgrader-skin.php', 'class-theme-upgrader.php'] as $plugins_a_stub_file) {
    if (! file_exists(ABSPATH . 'wp-admin/includes/' . $plugins_a_stub_file)) {
        @touch(ABSPATH . 'wp-admin/includes/' . $plugins_a_stub_file);
    }
}

if (! function_exists('remove_filter')) {
    // Shared by plugins-a and plugins-b: removes every registration of the
    // callback (core keys by callback, so a callback is registered once).
    function remove_filter(string $tag, mixed $callback, int $priority = 10): bool
    {
        $removed = false;
        foreach ($GLOBALS['wp_test_filters'][$tag] ?? [] as $i => $registered) {
            if ($registered === $callback) {
                unset($GLOBALS['wp_test_filters'][$tag][$i]);
                $removed = true;
            }
        }

        return $removed;
    }
}

if (! function_exists('wp_update_plugins')) {
    function wp_update_plugins(array $extra = []): void
    {
        $GLOBALS['wp_test_update_plugins_calls'][] = $extra;
    }
}

if (! function_exists('wp_update_themes')) {
    function wp_update_themes(array $extra = []): void
    {
        $GLOBALS['wp_test_update_themes_calls'][] = $extra;
    }
}

if (! function_exists('set_site_transient')) {
    // Same storage the get_site_transient() stub reads.
    function set_site_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        return set_transient($transient, $value, $expiration);
    }
}

if (! function_exists('get_plugin_data')) {
    function get_plugin_data(string $file, bool $markup = true, bool $translate = true): array
    {
        return $GLOBALS['wp_test_plugin_data'][$file] ?? ['Version' => ''];
    }
}
if (! function_exists('download_url')) {
    /** Tests set $GLOBALS['wp_test_download_url'] to a callable returning a path or WP_Error. */
    function download_url(string $url, int $timeout = 300, bool $signatureVerification = false): string|\WP_Error
    {
        $GLOBALS['wp_test_download_url_calls'][] = $url;
        if (isset($GLOBALS['wp_test_download_url']) && is_callable($GLOBALS['wp_test_download_url'])) {
            return ($GLOBALS['wp_test_download_url'])($url);
        }

        return new \WP_Error('http_request_failed', 'No network in tests');
    }
}
// ---- end plugins-a updater stubs ----

// ---- plugins-a stubs: options-table double ----
if (! function_exists('maybe_unserialize')) {
    // Shared by plugins-a (options-table double) and plugins-b (backup
    // PluginState): serialized strings come back as values, including a
    // serialized false; anything else is returned unchanged.
    function maybe_unserialize(mixed $data): mixed
    {
        if (is_string($data)) {
            $un = @unserialize($data, ['allowed_classes' => false]);
            if ($un !== false || $data === 'b:0;') {
                return $un;
            }
        }

        return $data;
    }
}

if (! function_exists('maybe_serialize')) {
    function maybe_serialize(mixed $data): mixed
    {
        return is_array($data) || is_object($data) ? serialize($data) : $data;
    }
}
// ---- end plugins-a options-table double ----

// ===== plugins-b stubs =====

// -----------------------------------------------------------------------------
// -----------------------------------------------------------------------------
// Connection page credential reveal (ConnectionPageTest).
// -----------------------------------------------------------------------------

if (! function_exists('wp_send_json_success')) {
    function wp_send_json_success(mixed $data = null, ?int $status_code = null, int $options = 0): void
    {
        echo json_encode(['success' => true, 'data' => $data]);
    }
}

// Maintenance bypass tests use is_user_logged_in() from the plugins-a block
// above ($GLOBALS['wp_test_logged_in'], default logged out).

if (! function_exists('rest_get_url_prefix')) {
    function rest_get_url_prefix(): string
    {
        // Same as core: the default prefix, through the rest_url_prefix filter.
        return (string) apply_filters('rest_url_prefix', 'wp-json');
    }
}

// -----------------------------------------------------------------------------
// Contact-form lab mode: hooks must be removable so tests can check cleanup.
// -----------------------------------------------------------------------------

if (! function_exists('remove_action')) {
    function remove_action(string $tag, callable $callback, int $priority = 10): bool
    {
        $removed = false;
        foreach ($GLOBALS['wp_test_actions'][$tag] ?? [] as $i => $registered) {
            if ($registered === $callback) {
                unset($GLOBALS['wp_test_actions'][$tag][$i]);
                $removed = true;
            }
        }

        return $removed;
    }
}
// ===== end plugins-b stubs =====

// ===== gatekeeper stubs =====
// -----------------------------------------------------------------------------
// Gatekeeper (login lockouts): object cache, network options, lockout page,
// cron/deactivation and the agency admin page. Multisite stays off unless
// $GLOBALS['wp_test_is_multisite'] is set; network options then live in
// $GLOBALS['wp_test_site_options'] (see get_site_option above), other sites'
// options in $GLOBALS['wp_test_blog_options'][$blogId]. The object cache is
// "external" only while $GLOBALS['wp_test_using_ext_object_cache'] is truthy.
// -----------------------------------------------------------------------------

if (! function_exists('status_header')) {
    function status_header(int $code, string $description = ''): void
    {
        $GLOBALS['wp_test_status_header'] = $code;
    }
}

if (! function_exists('dbDelta')) {
    function dbDelta(string|array $queries = '', bool $execute = true): array
    {
        $GLOBALS['wp_test_dbdelta'][] = $queries;

        return [];
    }
}

if (! function_exists('wp_using_ext_object_cache')) {
    function wp_using_ext_object_cache(?bool $using = null): bool
    {
        if ($using !== null) {
            $GLOBALS['wp_test_using_ext_object_cache'] = $using;
        }

        return ! empty($GLOBALS['wp_test_using_ext_object_cache']);
    }
}

if (! function_exists('wp_cache_get')) {
    function wp_cache_get(string|int $key, string $group = '', bool $force = false, ?bool &$found = null): mixed
    {
        $groupKey = $group . ':' . $key;
        $found = isset($GLOBALS['wp_test_object_cache'][$groupKey]);

        return $found ? $GLOBALS['wp_test_object_cache'][$groupKey] : false;
    }
}

if (! function_exists('wp_cache_set')) {
    function wp_cache_set(string|int $key, mixed $data, string $group = '', int $expire = 0): bool
    {
        $groupKey = $group . ':' . $key;
        $GLOBALS['wp_test_object_cache'][$groupKey] = $data;
        $GLOBALS['wp_test_object_cache_expire'][$groupKey] = $expire;

        return true;
    }
}

if (! function_exists('wp_cache_add')) {
    function wp_cache_add(string|int $key, mixed $data, string $group = '', int $expire = 0): bool
    {
        $groupKey = $group . ':' . $key;
        if (isset($GLOBALS['wp_test_object_cache'][$groupKey])) {
            return false;
        }
        $GLOBALS['wp_test_object_cache'][$groupKey] = $data;
        $GLOBALS['wp_test_object_cache_expire'][$groupKey] = $expire;

        return true;
    }
}

if (! function_exists('wp_cache_incr')) {
    function wp_cache_incr(string|int $key, int $offset = 1, string $group = ''): int|false
    {
        $groupKey = $group . ':' . $key;
        if (! isset($GLOBALS['wp_test_object_cache'][$groupKey])) {
            return false;
        }
        $GLOBALS['wp_test_object_cache'][$groupKey] = (int) $GLOBALS['wp_test_object_cache'][$groupKey] + $offset;

        return $GLOBALS['wp_test_object_cache'][$groupKey];
    }
}

if (! function_exists('wp_cache_decr')) {
    function wp_cache_decr(string|int $key, int $offset = 1, string $group = ''): int|false
    {
        $groupKey = $group . ':' . $key;
        if (! isset($GLOBALS['wp_test_object_cache'][$groupKey])) {
            return false;
        }
        $GLOBALS['wp_test_object_cache'][$groupKey] = (int) $GLOBALS['wp_test_object_cache'][$groupKey] - $offset;

        return $GLOBALS['wp_test_object_cache'][$groupKey];
    }
}

if (! function_exists('wp_cache_add_global_groups')) {
    function wp_cache_add_global_groups(string|array $groups): void
    {
        foreach ((array) $groups as $group) {
            $GLOBALS['wp_test_global_cache_groups'][$group] = true;
        }
    }
}

if (! function_exists('update_site_option')) {
    function update_site_option(string $option, mixed $value): bool
    {
        if (! empty($GLOBALS['wp_test_is_multisite'])) {
            $GLOBALS['wp_test_site_options'][$option] = $value;

            return true;
        }

        return update_option($option, $value);
    }
}

if (! function_exists('get_main_site_id')) {
    function get_main_site_id(?int $network_id = null): int
    {
        return (int) ($GLOBALS['wp_test_main_site_id'] ?? 1);
    }
}

if (! function_exists('get_blog_option')) {
    function get_blog_option(?int $id, string $option, mixed $default = false): mixed
    {
        return $GLOBALS['wp_test_blog_options'][(int) $id][$option] ?? $default;
    }
}

if (! function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook(string $hook, array $args = [], bool $wp_error = false): int|false
    {
        $GLOBALS['wp_test_cleared_cron'][] = [$hook, $GLOBALS['wpdb']->prefix];

        return 1;
    }
}

if (! function_exists('register_deactivation_hook')) {
    function register_deactivation_hook(string $file, callable $callback): void
    {
        $GLOBALS['wp_test_deactivation_hooks'][$file][] = $callback;
    }
}

if (! function_exists('check_admin_referer')) {
    function check_admin_referer(string|int $action = -1, string $query_arg = '_wpnonce'): int|false
    {
        $GLOBALS['wp_test_checked_referers'][] = $action;
        if (! empty($GLOBALS['wp_test_admin_referer_fails'])) {
            throw new RuntimeException('check_admin_referer failed: ' . $action);
        }

        return 1;
    }
}

if (! function_exists('checked')) {
    function checked(mixed $checked, mixed $current = true, bool $echo = true): string
    {
        $result = ((string) $checked === (string) $current) ? ' checked="checked"' : '';
        if ($echo) {
            echo $result;
        }

        return $result;
    }
}

if (! function_exists('esc_textarea')) {
    function esc_textarea(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
// ===== end gatekeeper stubs =====
