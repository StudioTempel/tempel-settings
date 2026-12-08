<?php

namespace Tempel;

use Tempel\Core\SecretStore;
use WP_Error;

/** Connects this site to the central Tempel Hub without exposing the OpenAI key. */
final class Hub_Client
{
    public const OPTION = 'tempel_hub_connection';
    private const DEFAULT_URL = 'https://hub.studiotempel.nl';
    private const LEGACY_HOST = 'crm.studiotempel.nl';
    private const AUTO_PAIR_HOOK = 'tempel_hub_auto_pair';
    private const AUTO_PAIR_VERSION_OPTION = 'tempel_hub_auto_pair_version';
    private const AUTO_PAIR_ATTEMPT_OPTION = 'tempel_hub_auto_pair_attempt';
    private const AUTO_PAIR_RETRY_INTERVAL = 15 * MINUTE_IN_SECONDS;
    private const STATUS_HOOK = 'tempel_hub_sync_status';
    private const STATUS_OPTION = 'tempel_hub_status';
    private const STATUS_VERSION_OPTION = 'tempel_hub_status_version';
    private const INVENTORY_REPORT_OPTION = 'tempel_hub_inventory_report';
    private const INVENTORY_CHANGE_OPTION = 'tempel_hub_inventory_change';
    private const STATUS_INTERVAL = HOUR_IN_SECONDS;
    private const STATUS_RETRY_INTERVAL = 15 * MINUTE_IN_SECONDS;

    public function __construct()
    {
        add_action('admin_post_tempel_hub_pair', array($this, 'pair'));
        add_action('admin_post_tempel_hub_disconnect', array($this, 'disconnect'));
        add_action('admin_post_tempel_hub_refresh_config', array($this, 'refresh_config'));
        add_action('admin_post_tempel_hub_sync_status', array($this, 'manual_status_sync'));
        add_action('rest_api_init', array($this, 'register_challenge_route'));
        add_action(self::AUTO_PAIR_HOOK, array($this, 'auto_pair'));
        add_action(self::STATUS_HOOK, array($this, 'sync_status'));
        add_action('upgrader_process_complete', array($this, 'software_upgraded'), 20, 2);
        add_action('activated_plugin', array($this, 'software_changed'), 20, 0);
        add_action('deactivated_plugin', array($this, 'software_changed'), 20, 0);
        add_action('deleted_plugin', array($this, 'software_deleted'), 20, 2);
        add_action('deleted_theme', array($this, 'software_deleted'), 20, 2);
        add_action('switch_theme', array($this, 'software_changed'), 20, 0);
        add_action('_core_updated_successfully', array($this, 'software_changed'), 5, 0);

        // This object is itself created during `init`, so schedule immediately
        // instead of registering another callback on the action already running.
        $this->schedule_auto_pair();
        $this->schedule_status_reporting();
    }

    public static function is_connected(): bool
    {
        $settings = self::settings();
        return $settings['site_id'] !== '' && $settings['site_secret'] !== '';
    }

    public static function is_enabled(): bool
    {
        $config = self::config();
        return self::is_connected() && (bool) ($config['enabled'] ?? true);
    }

    /** @return array<string, mixed> */
    public static function requires_publication_review(): bool
    {
        $config = self::config();
        $publication = $config['templeton']['content_boundaries']['publication'] ?? array();
        return ($publication['draft_required'] ?? false) === true
            || ($publication['human_review_required'] ?? false) === true;
    }

    public static function config(bool $force = false): array
    {
        $cached = $force ? false : get_transient('tempel_hub_config');
        if (is_array($cached)) return $cached;
        $stored = get_option(self::OPTION, array());
        $fallback = is_array($stored['config'] ?? null) ? $stored['config'] : array();
        return self::fetch_config() ?? $fallback;
    }

    private static function fetch_config(): ?array
    {
        if (!self::is_connected()) return null;
        $response = self::signed_request('GET', '/api/tempel/v1/config', '', 15);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return null;
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !is_bool($body['enabled'] ?? null)) return null;
        self::store_config($body);
        return $body;
    }

    public static function security_reporting_config(bool $refresh = false): ?array
    {
        $stored = $refresh ? null : get_option(self::OPTION, array());
        $config = $refresh ? self::fetch_config() : ($stored['config'] ?? null);
        if (!is_array($config)) return null;

        $capability = $config['security_reporting'] ?? null;
        return is_array($capability)
            && ($capability['schema_version'] ?? null) === 1
            && ($capability['path'] ?? '') === '/api/tempel/v1/security-reports'
            ? $capability : array();
    }

    public static function send_security_report(string $body)
    {
        return self::signed_request('POST', '/api/tempel/v1/security-reports', $body, 20);
    }

    public static function cached_csp_config(): array
    {
        $stored = get_option(self::OPTION, array());
        $config = $stored['config']['csp_reporting'] ?? array();
        return is_array($config) ? $config : array();
    }

    public static function send_csp_reports(string $body)
    {
        return self::signed_request('POST', '/api/tempel/v1/csp-reports', $body, 20);
    }

    /** @return array{schema_version:int,version:int,published_at:string,enabled:bool,applied_by:string,rules:array<int,array<string,mixed>>}|array{} */
    public static function templeton(): array
    {
        $templeton = self::config()['templeton'] ?? null;
        if (!is_array($templeton)) return array();
        $rules = array();
        foreach ((array) ($templeton['rules'] ?? array()) as $rule) {
            if (!is_array($rule)) continue;
            $operation = sanitize_key((string) ($rule['operation'] ?? '*'));
            if ($operation === '') $operation = '*';
            $rules[] = array(
                'id' => sanitize_text_field((string) ($rule['id'] ?? '')),
                'title' => sanitize_text_field((string) ($rule['title'] ?? '')),
                'category' => in_array(($rule['category'] ?? ''), array('general', 'content', 'seo'), true) ? (string) $rule['category'] : 'general',
                'instruction' => sanitize_textarea_field((string) ($rule['instruction'] ?? '')),
                'enabled' => (bool) ($rule['enabled'] ?? false),
                'operation' => $operation,
            );
        }
        return array(
            'schema_version' => absint($templeton['schema_version'] ?? 1),
            'version' => absint($templeton['version'] ?? 0),
            'published_at' => sanitize_text_field((string) ($templeton['published_at'] ?? '')),
            'enabled' => (bool) ($templeton['enabled'] ?? false),
            'applied_by' => sanitize_key((string) ($templeton['applied_by'] ?? 'hub')),
            'rules' => $rules,
        );
    }

    /** @return array{hub_url:string,site_id:string,site_secret:string,connected_at:int} */
    public static function settings(): array
    {
        $stored = get_option(self::OPTION, array());
        $stored = is_array($stored) ? $stored : array();
        $hub_url = (string) ($stored['hub_url'] ?? self::DEFAULT_URL);
        if (strtolower((string) parse_url($hub_url, PHP_URL_HOST)) === self::LEGACY_HOST) {
            $stored['hub_url'] = $hub_url = self::DEFAULT_URL;
            update_option(self::OPTION, $stored, false);
            delete_transient('tempel_hub_config');
        }
        return array(
            'hub_url' => esc_url_raw($hub_url),
            'site_id' => sanitize_text_field((string) ($stored['site_id'] ?? '')),
            'site_secret' => SecretStore::decrypt((string) ($stored['site_secret'] ?? '')),
            'connected_at' => absint($stored['connected_at'] ?? 0),
        );
    }

    public function pair(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je hebt geen toestemming om deze koppeling te wijzigen.', 'tempel-settings'));
        check_admin_referer('tempel_hub_pair');
        $hub_url = esc_url_raw(untrailingslashit((string) wp_unslash($_POST['hub_url'] ?? self::DEFAULT_URL)));
        $code = sanitize_text_field(wp_unslash($_POST['pairing_code'] ?? ''));
        $response = wp_safe_remote_post($hub_url . '/api/tempel/v1/pair', array(
            'timeout' => 30,
            'redirection' => 0,
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode(array(
                'pairing_code' => $code,
                'site_url' => home_url('/'),
                'plugin_version' => TEMPEL_SETTINGS_VERSION,
                'wordpress_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
            )),
        ));
        $redirect = admin_url('admin.php?page=tempel-ai-settings');
        if (is_wp_error($response)) {
            wp_safe_redirect(add_query_arg('tempel_hub_error', rawurlencode($response->get_error_message()), $redirect));
            exit;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_array($body) || empty($body['site_id']) || empty($body['site_secret'])) {
            $message = (string) ($body['error']['message'] ?? __('Koppelen met Tempel Hub is mislukt.', 'tempel-settings'));
            wp_safe_redirect(add_query_arg('tempel_hub_error', rawurlencode($message), $redirect));
            exit;
        }
        $this->store_connection($hub_url, $body);
        wp_safe_redirect(add_query_arg('tempel_hub_connected', '1', $redirect));
        exit;
    }

    public function disconnect(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je hebt geen toestemming om deze koppeling te wijzigen.', 'tempel-settings'));
        check_admin_referer('tempel_hub_disconnect');
        delete_option(self::OPTION);
        delete_transient('tempel_hub_config');
        wp_clear_scheduled_hook(self::STATUS_HOOK);
        do_action('tempel_hub_connection_changed');
        wp_safe_redirect(add_query_arg('tempel_hub_disconnected', '1', admin_url('admin.php?page=tempel-ai-settings')));
        exit;
    }

    public function refresh_config(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je hebt geen toestemming om de Hub-configuratie te vernieuwen.', 'tempel-settings'));
        check_admin_referer('tempel_hub_refresh_config');
        $status = self::fetch_config() !== null ? '1' : '0';
        wp_safe_redirect(add_query_arg('tempel_hub_refreshed', $status, admin_url('admin.php?page=tempel-ai-settings')));
        exit;
    }

    public function manual_status_sync(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Je hebt geen toestemming om de sitestatus te synchroniseren.', 'tempel-settings'));
        check_admin_referer('tempel_hub_sync_status');
        $result = $this->report_status();
        $status = is_wp_error($result) ? '0' : '1';
        if (is_wp_error($result)) {
            $data = $result->get_error_data();
            $retry_after = is_array($data) ? absint($data['retry_after'] ?? 0) : 0;
            $this->schedule_status($retry_after > 0 ? $retry_after : self::STATUS_RETRY_INTERVAL, true);
        } else {
            $this->schedule_status(self::STATUS_INTERVAL, true);
        }
        $args = array('tempel_hub_status_synced' => $status);
        if (is_wp_error($result)) $args['tempel_hub_status_message'] = $result->get_error_message();
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php?page=tempel-ai-settings')));
        exit;
    }

    public function schedule_status_reporting(): void
    {
        if (!self::is_connected()) return;
        $reported_version = (string) get_option(self::STATUS_VERSION_OPTION, '');
        $delay = hash_equals($reported_version, TEMPEL_SETTINGS_VERSION) ? self::STATUS_INTERVAL : 60;
        $this->schedule_status($delay);
    }

    public function sync_status(): void
    {
        $result = $this->report_status();
        if (!is_wp_error($result)) {
            $this->schedule_status(self::STATUS_INTERVAL, true);
            return;
        }
        $data = $result->get_error_data();
        $retry_after = is_array($data) ? absint($data['retry_after'] ?? 0) : 0;
        $this->schedule_status($retry_after > 0 ? $retry_after : self::STATUS_RETRY_INTERVAL, true);
    }

    /** @return true|WP_Error */
    public function report_status()
    {
        if (!self::is_connected()) return new WP_Error('tempel_hub_not_connected', __('Deze website is niet gekoppeld aan Tempel Hub.', 'tempel-settings'));
        $breeze = self::detect_breeze();
        if (is_wp_error($breeze)) return $breeze;
        $payload = array(
            'plugin_version' => substr((string) TEMPEL_SETTINGS_VERSION, 0, 32),
            'wordpress_version' => substr((string) get_bloginfo('version'), 0, 32),
            'php_version' => substr((string) PHP_VERSION, 0, 32),
            'plugins' => array($breeze),
        );
        $inventory_change = (string) get_option(self::INVENTORY_CHANGE_OPTION, '');
        $last_inventory = get_option(self::INVENTORY_REPORT_OPTION, array());
        if (($last_inventory['sent_at'] ?? 0) <= time() - DAY_IN_SECONDS
            || ($last_inventory['change'] ?? '') !== $inventory_change) {
            require_once __DIR__ . '/hub-software-inventory.php';
            $inventory = Hub_Software_Inventory::collect();
            if ($inventory !== null) {
                $payload['software_inventory'] = $inventory;
            }
        }

        $body = wp_json_encode($payload);
        if (!is_string($body)) return new WP_Error('tempel_hub_status_json', __('De sitestatus kon niet worden voorbereid.', 'tempel-settings'));
        $response = self::signed_request('POST', '/api/tempel/v1/status', $body, 20);
        if (is_wp_error($response)) {
            $this->store_status_result(false, $response->get_error_message());
            return $response;
        }
        $code = wp_remote_retrieve_response_code($response);
        $response_body = json_decode(wp_remote_retrieve_body($response), true);
        if ($code === 200 && is_array($response_body) && !empty($response_body['received'])) {
            update_option(self::STATUS_VERSION_OPTION, TEMPEL_SETTINGS_VERSION, false);
            if (isset($payload['software_inventory'])) {
                update_option(self::INVENTORY_REPORT_OPTION, array('sent_at' => time(), 'change' => $inventory_change), false);
            }
            $this->store_status_result(true, '');
            return true;
        }
        if ($code === 401) $message = __('De Hub-koppeling moet worden gecontroleerd.', 'tempel-settings');
        elseif ($code === 422) $message = __('De Hub heeft de sitestatus afgekeurd.', 'tempel-settings');
        elseif ($code === 409) $message = __('De statusmelding wordt met een nieuwe beveiligingscode opnieuw geprobeerd.', 'tempel-settings');
        elseif ($code === 429) $message = __('De Hub is tijdelijk druk; de statusmelding wordt later opnieuw geprobeerd.', 'tempel-settings');
        else $message = __('De sitestatus kon niet naar Tempel Hub worden verstuurd.', 'tempel-settings');
        $retry_after = $code === 429 ? $this->retry_after($response) : 0;
        $this->store_status_result(false, $message, $code);
        return new WP_Error('tempel_hub_status_http', $message, array('status' => $code, 'retry_after' => $retry_after));
    }

    /** @return array{slug:string,installed:bool,active:bool,version:?string}|WP_Error */
    public static function detect_breeze()
    {
        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) {
            $plugin_functions = ABSPATH . 'wp-admin/includes/plugin.php';
            if (!is_readable($plugin_functions)) return new WP_Error('tempel_hub_plugin_detection', __('Pluginstatus kon niet betrouwbaar worden gelezen.', 'tempel-settings'));
            require_once $plugin_functions;
        }
        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) return new WP_Error('tempel_hub_plugin_detection', __('Pluginstatus kon niet betrouwbaar worden gelezen.', 'tempel-settings'));
        try {
            $plugins = get_plugins();
        } catch (\Throwable $exception) {
            return new WP_Error('tempel_hub_plugin_detection', __('Pluginstatus kon niet betrouwbaar worden gelezen.', 'tempel-settings'));
        }
        if (!is_array($plugins)) return new WP_Error('tempel_hub_plugin_detection', __('Pluginstatus kon niet betrouwbaar worden gelezen.', 'tempel-settings'));
        foreach ($plugins as $plugin_file => $headers) {
            $directory = strtolower((string) dirname((string) $plugin_file));
            $basename = strtolower((string) basename((string) $plugin_file, '.php'));
            if ($directory !== 'breeze' && $basename !== 'breeze') continue;
            $version = sanitize_text_field((string) ($headers['Version'] ?? ''));
            return array('slug' => 'breeze', 'installed' => true, 'active' => is_plugin_active((string) $plugin_file), 'version' => $version !== '' ? substr($version, 0, 32) : null);
        }
        return array('slug' => 'breeze', 'installed' => false, 'active' => false, 'version' => null);
    }

    /** @param array<string, mixed> $hook_extra */
    public function software_upgraded($upgrader, array $hook_extra): void
    {
        if (in_array($hook_extra['type'] ?? '', array('plugin', 'theme', 'core'), true)) {
            $this->software_changed();
        }
    }

    public function software_deleted(string $id, bool $deleted): void
    {
        if ($deleted) {
            $this->software_changed();
        }
    }

    public function software_changed(): void
    {
        if (!self::is_connected()) return;
        update_option(self::INVENTORY_CHANGE_OPTION, wp_generate_uuid4(), false);
        $this->schedule_status(60, true);
    }

    private function schedule_status(int $delay, bool $replace = false): void
    {
        if (!self::is_connected()) return;
        $timestamp = time() + max(1, $delay);
        $scheduled = wp_next_scheduled(self::STATUS_HOOK);
        if ($scheduled && (!$replace || $scheduled <= $timestamp)) return;
        if ($scheduled) wp_unschedule_event($scheduled, self::STATUS_HOOK);
        wp_schedule_single_event($timestamp, self::STATUS_HOOK);
    }

    private function store_status_result(bool $success, string $message, int $http_code = 0): void
    {
        update_option(self::STATUS_OPTION, array('success' => $success, 'message' => sanitize_text_field($message), 'http_code' => absint($http_code), 'attempted_at' => time()), false);
    }

    private function retry_after($response): int
    {
        $header = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
        if ($header === '') return 0;
        if (ctype_digit($header)) return min(DAY_IN_SECONDS, max(60, (int) $header));
        $timestamp = strtotime($header);
        return $timestamp ? min(DAY_IN_SECONDS, max(60, $timestamp - time())) : 0;
    }

    /** @return array{success:bool,message:string,http_code:int,attempted_at:int} */
    public static function status_result(): array
    {
        $status = get_option(self::STATUS_OPTION, array());
        $status = is_array($status) ? $status : array();
        return array('success' => (bool) ($status['success'] ?? false), 'message' => sanitize_text_field((string) ($status['message'] ?? '')), 'http_code' => absint($status['http_code'] ?? 0), 'attempted_at' => absint($status['attempted_at'] ?? 0));
    }

    /** @param array<string, mixed> $request */
    public static function responses(array $request, string $operation, int $timeout = 60)
    {
        $path = '/api/tempel/v1/responses';
        $body = wp_json_encode(array('operation' => sanitize_key($operation), 'request' => $request));
        return self::signed_request('POST', $path, $body, $timeout);
    }

    public function register_challenge_route(): void
    {
        register_rest_route('tempel/v1', '/hub-challenge', array('methods' => 'GET', 'callback' => array($this, 'challenge'), 'permission_callback' => '__return_true'));
    }

    public function challenge(\WP_REST_Request $request)
    {
        $token = sanitize_text_field((string) $request->get_param('token'));
        $expected = (string) get_transient('tempel_hub_pairing_challenge');
        if ($expected === '' || !hash_equals($expected, $token)) return new WP_Error('tempel_hub_invalid_challenge', __('Ongeldige domeincontrole.', 'tempel-settings'), array('status' => 404));
        delete_transient('tempel_hub_pairing_challenge');
        $host = preg_replace('/^www\./', '', strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST))) ?? '';
        return rest_ensure_response(array('proof' => hash('sha256', $token . '|' . $host)));
    }

    public function schedule_auto_pair(): void
    {
        if (self::is_connected()) {
            return;
        }

        $paired_version = (string) get_option(self::AUTO_PAIR_VERSION_OPTION, '');
        if (!hash_equals($paired_version, TEMPEL_SETTINGS_VERSION)) {
            wp_clear_scheduled_hook(self::AUTO_PAIR_HOOK);
            delete_option(self::AUTO_PAIR_ATTEMPT_OPTION);
            update_option(self::AUTO_PAIR_VERSION_OPTION, TEMPEL_SETTINGS_VERSION, false);
        }

        if (wp_next_scheduled(self::AUTO_PAIR_HOOK)) {
            return;
        }

        $last_attempt = (int) get_option(self::AUTO_PAIR_ATTEMPT_OPTION, 0);
        if ($last_attempt > time() - self::AUTO_PAIR_RETRY_INTERVAL) {
            return;
        }

        wp_schedule_single_event(time(), self::AUTO_PAIR_HOOK);
    }

    public function auto_pair(): void
    {
        if (self::is_connected()) return;
        update_option(self::AUTO_PAIR_ATTEMPT_OPTION, time(), false);
        try {
            $challenge = bin2hex(random_bytes(32));
        } catch (\Throwable $exception) {
            return;
        }
        set_transient('tempel_hub_pairing_challenge', $challenge, 5 * MINUTE_IN_SECONDS);
        $hub_url = self::DEFAULT_URL;
        $response = wp_safe_remote_post($hub_url . '/api/tempel/v1/auto-pair', array(
            'timeout' => 30,
            'redirection' => 0,
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode(array('site_url' => home_url('/'), 'challenge' => $challenge, 'plugin_version' => TEMPEL_SETTINGS_VERSION, 'wordpress_version' => get_bloginfo('version'), 'php_version' => PHP_VERSION)),
        ));
        delete_transient('tempel_hub_pairing_challenge');
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return;
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body['site_id']) || empty($body['site_secret'])) return;
        $this->store_connection($hub_url, $body);
    }

    /** @param array<string, mixed> $body */
    private function store_connection(string $hub_url, array $body): void
    {
        update_option(self::OPTION, array('hub_url' => $hub_url, 'site_id' => sanitize_text_field((string) $body['site_id']), 'site_secret' => SecretStore::encrypt((string) $body['site_secret']), 'connected_at' => time(), 'config' => is_array($body['config'] ?? null) ? $body['config'] : array()), false);
        if (is_array($body['config'] ?? null)) set_transient('tempel_hub_config', $body['config'], 5 * MINUTE_IN_SECONDS);
        delete_option(self::INVENTORY_REPORT_OPTION);
        $this->schedule_status(1, true);
        do_action('tempel_hub_connection_changed');
    }

    private static function store_config(array $config): void
    {
        set_transient('tempel_hub_config', $config, 5 * MINUTE_IN_SECONDS);
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored)) $stored = array();
        $stored['config'] = $config;
        update_option(self::OPTION, $stored, false);
    }

    public static function backup_request(string $method, string $path, string $body = '')
    {
        if (!preg_match('~^/api/tempel/v1/backups(?:/[a-zA-Z0-9/-]+)?$~D', $path)) {
            return new WP_Error('tempel_hub_backup_path', 'Ongeldig back-uppad.');
        }
        return self::signed_request($method, $path, $body, 45);
    }

    private static function signed_request(string $method, string $path, string $body, int $timeout)
    {
        $settings = self::settings();
        if ($settings['site_id'] === '' || $settings['site_secret'] === '') return new WP_Error('tempel_hub_not_connected', __('Deze website is niet gekoppeld aan Tempel Hub.', 'tempel-settings'));
        $timestamp = (string) time();
        $nonce = wp_generate_password(32, false, false);
        $canonical = implode("\n", array($timestamp, $nonce, strtoupper($method), $path, hash('sha256', $body)));
        $signature = hash_hmac('sha256', $canonical, $settings['site_secret']);

        $args = array(
            'timeout' => $timeout,
            'redirection' => 0,
            'headers' => array(
                'Content-Type' => 'application/json',
                'X-Tempel-Site' => $settings['site_id'],
                'X-Tempel-Timestamp' => $timestamp,
                'X-Tempel-Nonce' => $nonce,
                'X-Tempel-Signature' => $signature,
            ),
            'body' => $body,
        );
        $url = untrailingslashit($settings['hub_url']) . $path;
        return $method === 'GET' ? wp_safe_remote_get($url, $args) : wp_safe_remote_post($url, $args);
    }
}
