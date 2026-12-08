<?php

namespace {
    if (PHP_SAPI !== 'cli') exit;

    define('ABSPATH', sys_get_temp_dir() . '/tempel-security-' . bin2hex(random_bytes(6)) . '/');
    define('WPINC', 'wp-includes');
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
    define('DB_NAME', 'tempel_test');

    mkdir(ABSPATH . 'wp-includes', 0700, true);
    mkdir(ABSPATH . 'wp-admin/includes', 0700, true);
    touch(ABSPATH . 'wp-admin/includes/admin.php');
    touch(ABSPATH . 'wp-admin/includes/class-wp-upgrader.php');
    mkdir(ABSPATH . 'uploads/nested', 0700, true);
    file_put_contents(ABSPATH . 'wp-includes/version.php', '<?php $wp_version = "6.9.4";');
    file_put_contents(ABSPATH . 'wp-admin/admin.php', 'clean');
    file_put_contents(ABSPATH . 'uploads/nested/index.php', "<?php\n// Silence is golden.");
    file_put_contents(ABSPATH . 'uploads/nested/test.php5', 'fixture');
    register_shutdown_function(static function (): void {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABSPATH, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir(ABSPATH);
    });

    class WP_Error { public function get_error_code() { return 'incorrect_password'; } }
    class WP_User
    {
        public function __construct(public int $ID, public string $user_login, public array $caps) {}
    }
    $GLOBALS['wpdb'] = new class {
        public $options = 'wp_options';
        public $last_error = '';
        public function prepare($sql, ...$args) { return $sql; }
        public function get_var($sql) { return 1; }
    };
    $GLOBALS['checksums'] = array(
        'wp-includes/version.php' => md5_file(ABSPATH . 'wp-includes/version.php'),
        'wp-admin/admin.php' => md5('clean'),
    );

    function get_option($key, $default = false) { return $GLOBALS['options'][$key] ?? $default; }
    function add_option($key, $value, ...$unused) { update_option($key, $value); }
    function update_option($key, $value, ...$unused) { $GLOBALS['options'][$key] = $value; }
    function delete_option($key) { unset($GLOBALS['options'][$key]); }
    function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
    function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; }
    function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
    function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
    function wp_schedule_single_event($time, $hook) { $GLOBALS['scheduled'][$hook] = $time; }
    function wp_unschedule_event($time, $hook) { unset($GLOBALS['scheduled'][$hook]); }
    function wp_salt($scheme) { return 'private-test-salt'; }
    function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
    function wp_json_encode($value) { return json_encode($value); }
    function wp_get_upload_dir() { return array('basedir' => ABSPATH . 'uploads'); }
    function wp_is_maintenance_mode() { return $GLOBALS['maintenance'] ?? false; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_remote_retrieve_response_code($value) { return $value['code']; }
    function wp_remote_retrieve_body($value) { return $value['body']; }
    function wp_remote_retrieve_header($value, $key) { return $value['headers'][$key] ?? ''; }
    function add_query_arg($args, $base) { return $base . '?' . http_build_query($args); }
    function untrailingslashit($value) { return rtrim($value, '/'); }
    function wp_safe_remote_get($url, $args) {
        return empty($GLOBALS['checksum_error']) ? array('code' => 200, 'body' => json_encode(array('checksums' => $GLOBALS['checksums']))) : new WP_Error();
    }
    function get_users($args) { return $GLOBALS['users'] ?? array(); }
    function is_multisite() { return false; }
    function user_can($user, $capability) { return in_array($capability, $user->caps, true); }
    function check($condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
        echo "PASS: $message\n";
    }
}

namespace Tempel {
    use WP_Error;
    use WP_User;

    final class Hub_Client
    {
        public static function is_connected(): bool { return true; }
        public static function security_reporting_config($refresh = false): ?array { return $GLOBALS['capability'] ?? array(); }
        public static function send_security_report($body) {
            $GLOBALS['sent'][] = $body;
            return $GLOBALS['reply'] ?? array('code' => 200, 'body' => '{"received":true}');
        }
    }

    require dirname(__DIR__) . '/src/includes/settings/hub-security-reporting.php';
    require dirname(__DIR__) . '/src/includes/settings/hub-security-file-scan.php';

    $reporter = (new \ReflectionClass(Hub_Security_Reporting::class))->newInstanceWithoutConstructor();
    $send = new \ReflectionMethod($reporter, 'send');
    $send->invoke($reporter);
    check(empty($GLOBALS['sent']), 'An older Hub never receives the new report');
    $GLOBALS['capability'] = array('max_body_bytes' => 262144);
    $admin = new WP_User(1, 'owner', array('manage_options'));
    $custom = new WP_User(2, 'custom', array('promote_users'));
    $regular = new WP_User(3, 'member', array());
    $GLOBALS['users'] = array($admin, $regular);
    $send->invoke($reporter);
    $report = json_decode(end($GLOBALS['sent']), true);
    check($report['administrators'] === array(array('id' => 1, 'login' => 'owner'))
        && $report['files'] === null && $report['login'] === null && $report['web'] === null, 'Initial snapshot contains the baseline and explicit unknowns');
    $GLOBALS['users'][] = $custom;
    $send->invoke($reporter);
    check(count(json_decode(end($GLOBALS['sent']), true)['administrators']) === 2, 'Custom elevated capabilities are recognized');
    $GLOBALS['users'][] = new WP_User(4, 'private@example.test', array('manage_options'));
    $send->invoke($reporter);
    check(json_decode(end($GLOBALS['sent']), true)['administrators'] === null, 'Administrator emails are never sent as logins');
    array_pop($GLOBALS['users']);

    file_put_contents(ABSPATH . 'wp-admin/admin.php', 'changed');
    while (Hub_Security_File_Scan::step()) {}
    $files = Hub_Security_File_Scan::snapshot(time(), 200);
    check($files['complete'] && array_column($files['findings'], 'kind') === array('core_modified', 'php_in_uploads'), 'Core edits and executable uploads are found, protective index is ignored');
    check($files['findings'][1]['sha256'] === hash('sha256', 'fixture'), 'Upload findings contain a real hash');

    Hub_Security_File_Scan::invalidate();
    check(Hub_Security_File_Scan::snapshot(time(), 200) === null, 'A core update invalidates an earlier checksum snapshot');
    $GLOBALS['checksum_error'] = true;
    while (Hub_Security_File_Scan::step()) {}
    check(Hub_Security_File_Scan::snapshot(time(), 200)['complete'] === false, 'Failed checksums never create a complete result');
    $GLOBALS['checksum_error'] = false;

    Hub_Security_File_Scan::invalidate();
    unlink(ABSPATH . 'uploads/nested/test.php5');
    file_put_contents(ABSPATH . 'wp-admin/admin.php', 'clean');
    while (Hub_Security_File_Scan::step()) {}
    $files = Hub_Security_File_Scan::snapshot(time(), 200);
    check($files['complete'] && $files['findings'] === array(), 'A full clean rescan can clear findings');

    Hub_Security_File_Scan::invalidate();
    for ($i = 0; $i < 155; ++$i) touch(ABSPATH . 'uploads/nested/image-' . $i . '.png');
    file_put_contents(ABSPATH . 'uploads/nested/last.phtml', 'fixture');
    check(Hub_Security_File_Scan::step(), 'A larger upload tree is split across background batches');
    while (Hub_Security_File_Scan::step()) {}
    $files = Hub_Security_File_Scan::snapshot(time(), 200);
    check($files['complete'] && count($files['findings']) === 1
        && $files['findings'][0]['path'] === 'uploads/nested/last.phtml', 'A resumed scan completes without skipping the upload finding');

    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    for ($i = 0; $i < 20; ++$i) $reporter->login_failed('private-user', new WP_Error());
    $_SERVER['REMOTE_ADDR'] = '192.0.2.20';
    $reporter->login_succeeded('owner', $admin);
    check(empty(get_transient('tempel_hub_security_logins')['alert']), 'Another source does not trigger a login alert');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    $reporter->login_succeeded('owner', $regular);
    check(empty(get_transient('tempel_hub_security_logins')['alert']), 'A non-administrator login does not trigger an alert');
    $reporter->login_succeeded('owner', $admin);
    $GLOBALS['reply'] = array('code' => 429, 'body' => '{}', 'headers' => array('retry-after' => '180'));
    check($send->invoke($reporter) >= 180, 'Rate limiting respects Retry-After');
    $body = end($GLOBALS['sent']);
    $login = json_decode($body, true)['login'];
    check($login['admin_success_after_failures'] && $login['failed_attempts'] === 20
        && !str_contains($body, '192.0.2.') && !str_contains($body, 'private-user'), 'Correlated login alert excludes local sources and raw logins');
    $GLOBALS['transients']['tempel_hub_security_pending']['retry_at'] = 0;
    $GLOBALS['reply'] = array('code' => 202, 'body' => '{"received":false}');
    $send->invoke($reporter);
    check(end($GLOBALS['sent']) === $body && !get_transient('tempel_hub_security_pending'), 'Retry resends exact bytes, and a duplicate acknowledgement stops retries');
}
