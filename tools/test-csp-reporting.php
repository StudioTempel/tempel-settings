<?php

namespace Tempel {
    final class Hub_Client
    {
        public static array $bodies = array();
        public static array $codes = array();
        public static function is_connected(): bool { return true; }
        public static function cached_csp_config(): array { return self::config()['csp_reporting']; }
        public static function config(): array
        {
            return array('enabled' => false, 'csp_reporting' => array(
                'version' => 1, 'path' => '/api/tempel/v1/csp-reports', 'interval_seconds' => 86400,
            ));
        }
        public static function send_csp_reports(string $body): array
        {
            self::$bodies[] = $body;
            return array('code' => array_shift(self::$codes) ?: 200);
        }
    }
}

namespace {
    define('DB_NAME', 'tempel_test');
    class WP_REST_Request
    {
        public function __construct(private string $body, private string $type) {}
        public function get_body(): string { return $this->body; }
        public function get_header(string $name): string { return $this->type; }
    }
    class WP_REST_Response
    {
        public function __construct($body, public int $status) {}
    }
    class WP_Post
    {
        public string $post_status = 'publish';
        public string $post_password = '';
        public string $post_type = 'page';
    }
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
    function home_url($path) { return 'https://example.test' . $path; }
    function rest_url($path) { return home_url('/wp-json/' . $path); }
    function wp_unslash($value) { return $value; }
    function is_admin() { return false; }
    function is_feed() { return false; }
    function is_404() { return false; }
    function is_preview() { return false; }
    function is_user_logged_in() { return false; }
    function get_queried_object() { return null; }
    function post_password_required() { return false; }
    function esc_url_raw($url) { return $url; }
    function untrailingslashit($value) { return rtrim($value, '/'); }
    function url_to_postid($url) { return $url === home_url('/contact/') ? 1 : 0; }
    function get_post($id) { return new WP_Post(); }
    function is_post_type_viewable($type) { return true; }
    function get_permalink($post) { return home_url('/contact/'); }
    function wp_json_encode($value) { return json_encode($value); }
    function get_option($key, $default) { return $GLOBALS['options'][$key] ?? $default; }
    function update_option($key, $value, $autoload) { $GLOBALS['options'][$key] = $value; }
    function wp_next_scheduled($hook) { return $GLOBALS['scheduled'][$hook] ?? false; }
    function get_transient($key) { return $GLOBALS['storage'][$key] ?? false; }
    function set_transient($key, $value, $ttl) { $GLOBALS['storage'][$key] = $value; }
    function delete_transient($key) { unset($GLOBALS['storage'][$key]); }
    function wp_generate_uuid4() { return sprintf('08f75bdd-0194-43c2-9fb5-b5cc045e%04d', ++$GLOBALS['batches']); }
    function wp_clear_scheduled_hook($hook) { unset($GLOBALS['scheduled'][$hook]); }
    function wp_schedule_single_event($timestamp, $hook, $args = array()) { $GLOBALS['scheduled'][$hook] = $timestamp; }
    function is_wp_error($value) { return false; }
    function wp_remote_retrieve_response_code($value) { return $value['code']; }
    function wp_remote_retrieve_body($value) { return '{"received":true,"ignored":true}'; }
    function wp_remote_retrieve_header($value, $name) { return $name === 'retry-after' ? '900' : ''; }
    function check($condition, $message) { if (!$condition) throw new RuntimeException($message); echo "PASS: $message\n"; }

    $GLOBALS['batches'] = 0;
    $wpdb = new class {
        public string $options = 'wp_options';
        public function prepare($sql, ...$args) { return $sql; }
        public function get_var($sql) { return 1; }
    };
    require dirname(__DIR__) . '/src/includes/settings/csp-reporting.php';

    $collector = (new ReflectionClass(Tempel\Csp_Reporting::class))->newInstanceWithoutConstructor();
    $policy = "script-src 'none'";
    $headers = $collector->native_headers(array('Content-Security-Policy' => $policy));
    check($headers['Content-Security-Policy'] === $policy . '; report-uri https://example.test/wp-json/tempel/v1/csp-violations', 'Native reports preserve enforcement when the listener is blocked');
    $existing = array('Content-Security-Policy' => $policy . '; report-to existing');
    check($collector->native_headers($existing) === $existing, 'Existing reporting destination is preserved');

    $event = array('documentURI' => 'https://user:pass@example.test/contact/?email=private#hash', 'blockedURI' => 'https://cdn.test/widget.js?token=private#hash', 'disposition' => 'enforce', 'effectiveDirective' => 'script-src-elem', 'sample' => 'private sample');
    $record = static function (array $payload, string $type = 'text/plain') use ($collector): int {
        return $collector->receive(new WP_REST_Request(json_encode($payload), $type))->status;
    };
    check($record($event) === 204 && $record($event) === 204, 'Browser reports are accepted and grouped');
    check($record(array('csp-report' => array(
        'document-uri' => 'https://example.test/contact/', 'blocked-uri' => 'inline', 'effective-directive' => 'script-src-elem', 'disposition' => 'report',
    )), 'application/csp-report') === 204, 'Native inline report-only report is accepted');
    foreach (array('https://other.test/contact/', 'https://example.test/account/person/', 'https://example.test/contact/private-person/') as $url) {
        $record(array_replace($event, array('documentURI' => $url)));
    }
    $record(array_replace($event, array('effectiveDirective' => 'child-src')));
    $collector->send_daily();
    $body = Tempel\Hub_Client::$bodies[0];
    $reports = json_decode($body, true)['reports'];
    check(count($reports) === 2 && $reports[0]['count'] === 2 && $reports[1]['disposition'] === 'report', 'Private pages, foreign hosts and ambiguous fallback directives are excluded');
    check(!str_contains($body, 'private') && !str_contains($body, 'user:pass') && !str_contains($body, '#hash'), 'Credentials, query values, fragments and samples are removed');
    check($reports[0]['blocked_url'] === 'https://cdn.test/widget.js', 'Blocked script remains identifiable');
    $collector->send_manual();
    check(count(Tempel\Hub_Client::$bodies) === 1, 'Manual sync does not submit an empty report');
    $collector->send_daily();
    check(json_decode(Tempel\Hub_Client::$bodies[1], true)['reports'] === array(), 'A day without reports sends an empty snapshot');

    $record($event);
    Tempel\Hub_Client::$codes = array(429, 200);
    $collector->send_daily();
    check($GLOBALS['scheduled']['tempel_csp_send_retry'] >= time() + 899, 'Rate-limited Hub response respects Retry-After');
    $collector->send_retry();
    check(Tempel\Hub_Client::$bodies[2] === Tempel\Hub_Client::$bodies[3] && !get_transient('tempel_csp_pending'), 'Retry sends identical bytes and accepts a duplicate acknowledgement');

    $record($event);
    $collector->send_manual();
    check(count(Tempel\Hub_Client::$bodies) === 5 && Tempel\Csp_Reporting::status()['groups'] === 1, 'Manual sync preserves groups for the next daily snapshot');
    check(Tempel\Csp_Reporting::status()['last_sent'] > 0, 'Sync status records successful delivery');

    for ($i = 0; $i < 120; $i++) $record($event);
    check($record($event) === 429, 'Collector rejects traffic above the per-minute limit');
    check($collector->receive(new WP_REST_Request(str_repeat('x', 16385), 'text/plain'))->status === 413, 'Collector rejects oversized reports');
}
