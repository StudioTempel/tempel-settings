<?php

namespace Tempel;

use WP_REST_Request;
use WP_REST_Response;

final class Csp_Reporting
{
    private const ROUTE = '/csp-violations';
    private const HUB_PATH = '/api/tempel/v1/csp-reports';
    private const DAILY = 'tempel_csp_send_daily';
    private const STATUS = 'tempel_csp_sync_status';
    private const MANUAL = 'tempel_csp_send_manual';
    private const RETRY = 'tempel_csp_send_retry';
    private const QUEUE = 'tempel_csp_queue';
    private const PENDING = 'tempel_csp_pending';
    private const RATE = 'tempel_csp_rate';
    private const SEND_RATE = 'tempel_csp_send_rate';
    private const DAY = 86400;
    private const MAX_REPORTS = 50;
    private bool $native = false;
    private bool $native_report_only = false;

    public function __construct()
    {
        add_action('rest_api_init', array($this, 'register_route'));
        add_filter('wp_headers', array($this, 'native_headers'), PHP_INT_MAX);
        add_action('wp_head', array($this, 'print_listener'), PHP_INT_MIN);
        add_action('admin_post_tempel_csp_sync', array($this, 'queue_manual_sync'));
        add_action(self::MANUAL, array($this, 'send_manual'));
        add_action(self::DAILY, array($this, 'send_daily'));
        add_action(self::RETRY, array($this, 'send_retry'));
        add_action('tempel_hub_connection_changed', array($this, 'reset'));
        if (Hub_Client::is_connected() && !wp_next_scheduled(self::DAILY)) {
            wp_schedule_event(time() + 60, 'daily', self::DAILY);
        }
    }

    private static function supported(array $config): bool
    {
        return ($config['version'] ?? null) === 1 && ($config['path'] ?? '') === self::HUB_PATH
            && ($config['interval_seconds'] ?? null) === self::DAY;
    }

    private function collecting(): bool
    {
        return Hub_Client::is_connected() && self::supported(Hub_Client::cached_csp_config());
    }

    private function public_page(): bool
    {
        $path = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $post = get_queried_object();
        return !$this->private_path($path) && !($post instanceof \WP_Post && $post->post_password !== '')
            && !is_admin() && !is_feed() && !is_404() && !is_preview()
            && !is_user_logged_in() && !post_password_required()
            && !(function_exists('is_cart') && is_cart())
            && !(function_exists('is_checkout') && is_checkout())
            && !(function_exists('is_account_page') && is_account_page());
    }

    public function native_headers(array $headers): array
    {
        if (!$this->collecting() || !$this->public_page()) return $headers;
        $endpoint = esc_url_raw(rest_url('tempel/v1' . self::ROUTE));
        $home = wp_parse_url(home_url('/'));
        $target = wp_parse_url($endpoint);
        foreach (array('scheme', 'host', 'port') as $part) {
            if (($home[$part] ?? null) !== ($target[$part] ?? null)) return $headers;
        }
        foreach ($headers as $name => $policy) {
            if (!in_array(strtolower($name), array('content-security-policy', 'content-security-policy-report-only'), true)
                || !is_string($policy) || trim($policy) === '' || str_contains($policy, ',')
                || preg_match('/(?:^|;)\s*report-(?:uri|to)\b/i', $policy)) continue;

            $headers[$name] = rtrim($policy, " \t;") . '; report-uri ' . $endpoint;
            if (strtolower($name) === 'content-security-policy') $this->native = true;
            else $this->native_report_only = true;
        }
        return $headers;
    }

    public function print_listener(): void
    {
        if ($this->native || !$this->collecting() || !$this->public_page()) return;
        wp_print_script_tag(array(
            'src' => add_query_arg('ver', TEMPEL_SETTINGS_VERSION, TEMPEL_SETTINGS_ASSET_URL . 'js/csp-reporting.js'),
            'data-endpoint' => rest_url('tempel/v1' . self::ROUTE),
            'data-native-report-only' => $this->native_report_only ? 'yes' : 'no',
        ));
    }

    public function register_route(): void
    {
        register_rest_route('tempel/v1', self::ROUTE, array(
            'methods' => 'POST',
            'callback' => array($this, 'receive'),
            'permission_callback' => '__return_true',
        ));
    }

    public function receive(WP_REST_Request $request): WP_REST_Response
    {
        $body = $request->get_body();
        if (strlen($body) > 16384) return new WP_REST_Response(null, 413);
        if (!$this->collecting()) return new WP_REST_Response(null, 204);
        $type = strtolower(trim(explode(';', $request->get_header('content-type'), 2)[0]));
        if (!in_array($type, array('text/plain', 'application/csp-report', 'application/reports+json'), true)) {
            return new WP_REST_Response(null, 415);
        }

        $data = json_decode($body, true, 12);
        if (!is_array($data)) return new WP_REST_Response(null, 400);
        return new WP_REST_Response(null, $this->locked('queue', function () use ($data, $type): int {
            $minute = intdiv(time(), 60);
            $rate = get_transient(self::RATE);
            $count = ($rate['minute'] ?? null) === $minute ? (int) $rate['count'] : 0;
            if ($count >= 120) return 429;
            set_transient(self::RATE, array('minute' => $minute, 'count' => $count + 1), 120);

            $queue = self::queue();
            $events = $type === 'application/reports+json' ? array_slice($data, 0, 10) : array($data);
            foreach ($events as $event) {
                if (!is_array($event)) continue;
                if ($type === 'application/reports+json' && ($event['type'] ?? '') !== 'csp-violation') continue;
                $report = $this->normalize($event['body'] ?? $event['csp-report'] ?? $event);
                if ($report === null) continue;
                $key = hash('sha256', wp_json_encode($report));
                if (!isset($queue[$key]) && count($queue) >= self::MAX_REPORTS) continue;
                $queue[$key] ??= array('first' => time(), 'report' => $report + array('count' => 0));
                $queue[$key]['report']['count'] = min(100000, $queue[$key]['report']['count'] + 1);
            }
            if ($queue) set_transient(self::QUEUE, $queue, self::DAY);
            else delete_transient(self::QUEUE);
            return 204;
        }) ?? 429);
    }

    private function normalize($event): ?array
    {
        if (!is_array($event)) return null;
        $directive = $event['effectiveDirective'] ?? $event['effective-directive'] ?? '';
        $disposition = $event['disposition'] ?? '';
        if (!in_array($directive, array('script-src', 'script-src-elem', 'script-src-attr', 'worker-src', 'child-src', 'default-src'), true)
            || !in_array($disposition, array('enforce', 'report'), true)) return null;

        $page = $this->safe_url($event['documentURI'] ?? $event['documentURL'] ?? $event['document-uri'] ?? '', true);
        $raw = $event['blockedURI'] ?? $event['blockedURL'] ?? $event['blocked-uri'] ?? '';
        if (!$page || !is_string($raw)) return null;
        $blocked = in_array($raw, array('inline', 'eval', 'wasm-eval', 'data', 'blob'), true) ? $raw : $this->safe_url($raw, false);
        // Neither CSP payload format provides a reliable resource destination for fallback directives.
        if ($blocked === '' || in_array($directive, array('child-src', 'default-src'), true)) return null;

        return array('page_url' => $page, 'blocked_url' => $blocked, 'directive' => $directive, 'disposition' => $disposition);
    }

    private function safe_url($value, bool $page): string
    {
        if (!is_string($value) || strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) return '';
        if (!$page && preg_match('/^(data|blob):/i', $value, $match)) return strtolower($match[1]);
        $parts = wp_parse_url($value);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, array('http', 'https'), true) || !preg_match('/^[a-z0-9.-]+$/', $host)) return '';

        $path = $parts['path'] ?? '/';
        $private = $this->private_path($path);
        $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (!$page) return $origin . ($private ? '/' : $path);

        $home = wp_parse_url(home_url('/'));
        if ($private || preg_replace('/^www\./', '', $host) !== preg_replace('/^www\./', '', strtolower($home['host'] ?? ''))) return '';
        if (untrailingslashit($path) === untrailingslashit($home['path'] ?? '/')) return $origin . $path;

        // Only canonical public content paths are accepted. Query-based or personalized routes are left out.
        $home_origin = $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '');
        $post_id = url_to_postid($home_origin . $path);
        if (!$post_id) return '';
        $post = get_post($post_id);
        if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
            || !is_post_type_viewable($post->post_type)
            || untrailingslashit((string) wp_parse_url(get_permalink($post), PHP_URL_PATH)) !== untrailingslashit($path)) return '';
        return $origin . $path;
    }

    private function private_path(string $path): bool
    {
        $decoded = rawurldecode($path);
        return (bool) preg_match('~(?:^|/)(?:wp-admin|wp-login(?:\.php)?|wp-json|login|inloggen|account|my-account|mijn-account|checkout|afrekenen|cart|winkelwagen|orders?|password|reset|profile|profiel|user|users|customer|klant)(?:/|$)|@|\d{6,}|[a-f0-9]{24,}|[%\\\\\x00-\x20\x7f]~i', $decoded);
    }

    public function reset(): void
    {
        foreach (array(self::DAILY, self::RETRY, self::MANUAL) as $hook) wp_clear_scheduled_hook($hook);
        foreach (array(self::QUEUE, self::PENDING, self::RATE, self::SEND_RATE) as $key) delete_transient($key);
        delete_option(self::STATUS);
        if (Hub_Client::is_connected()) wp_schedule_event(time() + 60, 'daily', self::DAILY);
    }

    private static function queue(): array
    {
        return array_filter((array) get_transient(self::QUEUE), static fn($item): bool => is_array($item) && $item['first'] > time() - self::DAY);
    }

    public static function status(): array
    {
        $saved = (array) get_option(self::STATUS, array());
        return array(
            'available' => Hub_Client::is_connected() && self::supported(Hub_Client::cached_csp_config()),
            'groups' => count(self::queue()),
            'next' => wp_next_scheduled(self::DAILY),
            'queued' => wp_next_scheduled(self::MANUAL),
            'last_sent' => (int) ($saved['last_sent'] ?? 0),
            'last_code' => $saved['last_code'] ?? null,
            'success' => (bool) ($saved['success'] ?? false),
            'retry' => wp_next_scheduled(self::RETRY),
        );
    }

    public function queue_manual_sync(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je mag deze synchronisatie niet starten.', 'tempel-settings'), '', array('response' => 403));
        check_admin_referer('tempel_csp_sync');
        $status = self::status();
        $result = 'empty';
        if (!$status['available']) {
            $result = 'error';
        } elseif (get_transient(self::PENDING)) {
            $result = 'pending';
        } elseif ($status['groups']) {
            $result = $status['queued'] || wp_schedule_single_event(time(), self::MANUAL) ? 'queued' : 'error';
            if ($result === 'queued' && function_exists('spawn_cron')) spawn_cron(time());
        }
        wp_safe_redirect(add_query_arg('tempel_csp_sync', $result, admin_url('admin.php?page=tempel-ai-settings')));
        exit;
    }

    public function send_manual(): void
    {
        $this->send(true, true);
    }

    public function send_daily(): void
    {
        $this->send(true);
    }

    public function send_retry(): void
    {
        $this->send(false);
    }

    private function send(bool $daily, bool $manual = false): void
    {
        $this->locked('send', function () use ($daily, $manual): void {
            if (!Hub_Client::is_connected()) return;
            $config = Hub_Client::config()['csp_reporting'] ?? array();
            if (!is_array($config) || !self::supported($config)) return;

            if ($manual && get_transient(self::PENDING)) return; // Do not bypass Retry-After or replace a batch awaiting retry.
            if ($daily) {
                $snapshot = $this->locked('queue', function () use ($config, $manual): array {
                    return $manual && !self::queue() ? array() : $this->snapshot($config, !$manual);
                }, 2);
                if ($snapshot === array()) return;
                if ($snapshot === null) {
                    if ($manual) { wp_schedule_single_event(time() + 60, self::MANUAL); return; }
                    if (!wp_next_scheduled(self::DAILY, array(true))) wp_schedule_single_event(time() + 60, self::DAILY, array(true));
                    return;
                }
                wp_clear_scheduled_hook(self::RETRY);
            } else {
                $snapshot = get_transient(self::PENDING);
                if (!is_array($snapshot)) return;
            }
            if ($snapshot['expires'] <= time()) {
                delete_transient(self::PENDING);
                return;
            }
            $now = time();
            $sent = array_values(array_filter((array) get_transient(self::SEND_RATE), static fn($at): bool => $at > $now - 3600));
            if (count($sent) >= 6) {
                $next = min($sent) + 3601;
                if ($next < $snapshot['expires']) wp_schedule_single_event($next, self::RETRY);
                return;
            }
            $sent[] = $now;
            set_transient(self::SEND_RATE, $sent, 3600);
            $response = Hub_Client::send_csp_reports($snapshot['body']);
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            $reply = $code === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;
            $success = $code === 200 && ($reply['received'] ?? false) === true;
            $sync = (array) get_option(self::STATUS, array());
            $sync['last_code'] = $code;
            $sync['success'] = $success;
            if ($success) $sync['last_sent'] = time();
            update_option(self::STATUS, $sync, false);
            if ($success) {
                delete_transient(self::PENDING);
                return;
            }
            $snapshot['attempts']++;
            if ($snapshot['attempts'] >= 4 || !($code === 0 || $code === 409 || $code === 429 || $code >= 500)) {
                delete_transient(self::PENDING);
                return;
            }
            $delay = 660 * (2 ** ($snapshot['attempts'] - 1));
            if ($code === 429) {
                $retry = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
                $delay = max($delay, ctype_digit($retry) ? (int) $retry : ((strtotime($retry) ?: time()) - time()));
            }
            if ($delay >= $snapshot['expires'] - time()) {
                delete_transient(self::PENDING);
                return;
            }
            set_transient(self::PENDING, $snapshot, $snapshot['expires'] - time());
            wp_schedule_single_event(time() + $delay, self::RETRY);
        }, 2);
    }

    private function snapshot(array $config, bool $consume): array
    {
        $end = time();
        $queue = array_slice(self::queue(), 0, max(0, min(self::MAX_REPORTS, (int) ($config['max_reports'] ?? self::MAX_REPORTS))));
        $payload = array(
            'version' => 1,
            'batch_id' => wp_generate_uuid4(),
            'window_started_at' => gmdate(DATE_ATOM, $end - self::DAY),
            'window_ended_at' => gmdate(DATE_ATOM, $end),
            'reports' => array(),
        );
        $limit = min(131072, (int) ($config['max_body_bytes'] ?? 131072));
        $expires = $end + self::DAY;
        $body = wp_json_encode($payload);
        foreach ($queue as $item) {
            $payload['reports'][] = $item['report'];
            $next = wp_json_encode($payload);
            if (!is_string($next) || strlen($next) > $limit) {
                array_pop($payload['reports']);
                continue;
            }
            $body = $next;
            $expires = min($expires, $item['first'] + self::DAY);
        }
        $snapshot = array('body' => $body, 'attempts' => 0, 'expires' => $expires);
        set_transient(self::PENDING, $snapshot, max(1, $expires - $end));
        if ($consume) delete_transient(self::QUEUE);
        return $snapshot;
    }

    private function locked(string $scope, callable $work, int $timeout = 0)
    {
        global $wpdb;
        $name = 'tempel_csp_' . md5(DB_NAME . '|' . $wpdb->options) . '_' . $scope;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $timeout)) !== 1) return null;
        try {
            return $work();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }
}
