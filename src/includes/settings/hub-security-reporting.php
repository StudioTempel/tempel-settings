<?php

namespace Tempel;

final class Hub_Security_Reporting
{
    private const REPORT = 'tempel_hub_security_report';
    private const SCAN = 'tempel_hub_security_scan';
    private const PENDING = 'tempel_hub_security_pending';
    private const LOGIN_SINCE = 'tempel_hub_security_login_since';
    private const LOGIN_GAP = 'tempel_hub_security_login_gap';
    private const COOLDOWN = 'tempel_hub_security_cooldown';
    private const LOGIN = 'tempel_hub_security_logins';
    private const WINDOW = 900;
    private const MAX_SOURCES = 256;

    public function __construct()
    {
        add_action(self::REPORT, array($this, 'report'));
        add_action(self::SCAN, array($this, 'scan'));
        add_action('tempel_hub_connection_changed', array($this, 'reset'));
        if (!Hub_Client::is_connected()) return;

        if (!wp_next_scheduled(self::REPORT)) self::schedule(self::REPORT, random_int(15, 75));
        if (!Hub_Client::security_reporting_config()) return;

        foreach (array('user_register', 'profile_update', 'deleted_user', 'add_user_to_blog', 'remove_user_from_blog', 'grant_super_admin', 'revoke_super_admin') as $hook) {
            add_action($hook, array($this, 'account_changed'), 20, 0);
        }
        foreach (array('added_user_meta', 'updated_user_meta', 'deleted_user_meta') as $hook) {
            add_action($hook, array($this, 'user_meta_changed'), 20, 3);
        }
        add_action('updated_option', array($this, 'option_changed'), 20, 1);
        add_action('added_option', array($this, 'option_changed'), 20, 1);
        add_action('deleted_option', array($this, 'option_changed'), 20, 1);
        add_action('wp_login_failed', array($this, 'login_failed'), 20, 2);
        add_action('wp_login', array($this, 'login_succeeded'), 20, 2);
        add_action('_core_updated_successfully', array($this, 'core_updated'), 5, 0);
    }

    private static function schedule(string $hook, int $delay, bool $earlier = false): void
    {
        $time = time() + $delay;
        $next = wp_next_scheduled($hook);
        if ($next && (!$earlier || $next <= $time)) return;
        if ($next) wp_unschedule_event($next, $hook);
        wp_schedule_single_event($time, $hook);
    }

    public function reset(): void
    {
        wp_clear_scheduled_hook(self::REPORT);
        wp_clear_scheduled_hook(self::SCAN);
        delete_transient(self::PENDING);
        delete_transient(self::LOGIN);
        delete_transient(self::LOGIN_GAP);
        delete_transient(self::COOLDOWN);
        delete_option(self::LOGIN_SINCE);
        if (Hub_Client::is_connected()) self::schedule(self::REPORT, 20);
    }

    public function account_changed(): void
    {
        self::schedule(self::REPORT, 25, true);
    }

    public function user_meta_changed($meta, $user, string $key): void
    {
        global $wpdb;
        if ($key === $wpdb->get_blog_prefix() . 'capabilities') $this->account_changed();
    }

    public function option_changed(string $option): void
    {
        global $wpdb;
        if ($option === $wpdb->get_blog_prefix() . 'user_roles') $this->account_changed();
    }

    public function core_updated(): void
    {
        require_once __DIR__ . '/hub-security-file-scan.php';
        Hub_Security_File_Scan::invalidate();
        self::schedule(self::SCAN, 45, true);
    }

    public function scan(): void
    {
        if (!Hub_Client::is_connected() || !Hub_Client::security_reporting_config()) return;
        require_once __DIR__ . '/hub-security-file-scan.php';
        try {
            $more = self::locked('files', array(Hub_Security_File_Scan::class, 'step'));
        } catch (\Throwable $error) {
            self::schedule(self::SCAN, HOUR_IN_SECONDS);
            return;
        }
        if ($more !== false) self::schedule(self::SCAN, 20);
        else $this->account_changed();
    }

    public function report(): void
    {
        if (!Hub_Client::is_connected()) return;

        try {
            $delay = self::locked('report', array($this, 'send'));
        } catch (\Throwable $error) {
            $delay = 60;
        }
        self::schedule(self::REPORT, $delay ?? 60);
    }

    private function send(): int
    {
        $regular = random_int(865, 935);
        $capability = Hub_Client::security_reporting_config(true);
        if ($capability === null) return $regular;
        if ($capability === array()) {
            delete_option(self::LOGIN_SINCE);
            delete_transient(self::LOGIN);
            delete_transient(self::PENDING);
            return $regular;
        }
        if (!get_option(self::LOGIN_SINCE, 0)) add_option(self::LOGIN_SINCE, time(), '', false);
        $cooldown = (int) get_transient(self::COOLDOWN);
        if ($cooldown > time()) return $cooldown - time();

        require_once __DIR__ . '/hub-security-file-scan.php';
        if (Hub_Security_File_Scan::due()) self::schedule(self::SCAN, random_int(10, 40));

        $pending = get_transient(self::PENDING);
        $retrying = is_array($pending);
        $now = time();
        if (!is_array($pending) || ($pending['observed'] ?? 0) <= $now - 3600) {
            $body = wp_json_encode(array(
                'schema_version' => 1,
                'observed_at' => gmdate('c', $now),
                'administrators' => self::administrators(),
                'files' => Hub_Security_File_Scan::snapshot($now, (int) ($capability['max_file_findings'] ?? 200)),
                'protections' => self::protections(),
                'login' => self::login_snapshot($now),
                'web' => null,
            ));
            if (!is_string($body) || strlen($body) > min(262144, (int) ($capability['max_body_bytes'] ?? 262144))) return $regular;
            $pending = array('body' => $body, 'observed' => $now, 'attempts' => 0);
        }
        if (($pending['retry_at'] ?? 0) > $now) return $pending['retry_at'] - $now;

        $response = Hub_Client::send_security_report($pending['body']);
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        if (in_array($status, array(200, 202), true)) {
            $reply = json_decode(wp_remote_retrieve_body($response), true);
            if (($reply['received'] ?? null) !== ($status === 200)) $status = 0;
        }
        if ($status === 0 || $status === 409 || $status === 429 || $status >= 500) {
            if (++$pending['attempts'] <= 4) {
                $delay = 60 * (2 ** ($pending['attempts'] - 1)) + random_int(0, 20);
                if ($status === 429) {
                    $retry = trim((string) wp_remote_retrieve_header($response, 'retry-after'));
                    $seconds = ctype_digit($retry) ? (int) $retry : (int) strtotime($retry) - $now;
                    $delay = max($delay, min(3600, $seconds));
                }
                $pending['retry_at'] = $now + $delay;
                set_transient(self::PENDING, $pending, HOUR_IN_SECONDS);
                return $delay;
            }
        }
        delete_transient(self::PENDING);
        if (in_array($status, array(401, 422), true)) {
            set_transient(self::COOLDOWN, time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS);
            return HOUR_IN_SECONDS;
        }
        return $retrying && in_array($status, array(200, 202), true) ? 25 : $regular;
    }

    private static function can_administer(\WP_User $user): bool
    {
        if (is_multisite() && is_super_admin($user->ID)) return true;
        foreach (array('manage_options', 'manage_network', 'promote_users', 'install_plugins') as $capability) {
            if (user_can($user, $capability)) return true;
        }
        return false;
    }

    private static function administrators(): ?array
    {
        global $wpdb;
        $admins = array();

        try {
            for ($offset = 0; $offset < 20000; $offset += 200) {
                $users = get_users(array('number' => 200, 'offset' => $offset, 'orderby' => 'ID', 'order' => 'ASC'));
                if ($wpdb->last_error !== '') return null;
                foreach ($users as $user) {
                    if (self::can_administer($user)) $admins[$user->ID] = $user;
                }
                if (count($admins) > 1000) return null;
                if (count($users) < 200) break;
            }
            if ($offset >= 20000) return null;

            if (is_multisite()) {
                $super_admins = get_super_admins();
                if ($wpdb->last_error !== '') return null;
                foreach ($super_admins as $login) {
                    $user = get_user_by('login', $login);
                    if ($wpdb->last_error !== '') return null;
                    if ($user) $admins[$user->ID] = $user;
                }
            }

            if (count($admins) > 1000) return null;
            ksort($admins, SORT_NUMERIC);
            $result = array();
            foreach ($admins as $user) {
                $login = $user->user_login;
                // Some sites use an email address or an IP address as the login.
                if (trim($login) !== $login || $login === '' || strlen($login) > 100
                    || str_contains($login, '@') || filter_var($login, FILTER_VALIDATE_IP)) return null;
                $result[] = array('id' => (int) $user->ID, 'login' => $login);
            }
            return $result;
        } catch (\Throwable $error) {
            return null;
        }
    }

    private static function protections(): array
    {
        $automatic = null;
        $firewall = null;
        try {
            require_once ABSPATH . 'wp-admin/includes/admin.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            $updater = new \WP_Automatic_Updater();
            $version = get_bloginfo('version');
            if ($updater->is_disabled() || $updater->is_vcs_checkout(ABSPATH) || get_filesystem_method(array(), ABSPATH) !== 'direct') {
                $automatic = false;
            } elseif (preg_match('/^(\d+\.\d+)(?:\.(\d+))?$/D', $version, $parts)) {
                $candidate = $parts[1] . '.' . ((int) ($parts[2] ?? 0) + 1);
                $offer = (object) array('current' => $candidate, 'version' => $candidate, 'response' => 'autoupdate');
                $automatic = (bool) apply_filters('auto_update_core', \Core_Upgrader::should_update_to_version($candidate), $offer);
            }
        } catch (\Throwable $error) {
            $automatic = null;
        }
        try {
            if (defined('WFWAF_VERSION') && class_exists('wfWAF', false) && empty($GLOBALS['wf_waf_failure'])) {
                $waf = \wfWAF::getInstance();
                if ($waf && method_exists($waf, 'isDisabled') && method_exists($waf, 'isInLearningMode')) {
                    $firewall = !$waf->isDisabled() && !$waf->isInLearningMode();
                }
            }
        } catch (\Throwable $error) {
            $firewall = null;
        }

        return array('automatic_security_updates' => $automatic, 'firewall_active' => $firewall);
    }

    public function login_failed(string $login, \WP_Error $error): void
    {
        if (in_array($error->get_error_code(), array('incorrect_password', 'invalid_username', 'invalid_email'), true)) {
            $this->record_login(false);
        }
    }

    public function login_succeeded(string $login, \WP_User $user): void
    {
        if (self::can_administer($user)) $this->record_login(true);
    }

    private function record_login(bool $success): void
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP)) return;
        $source = hash_hmac('sha256', inet_pton($address), wp_salt('auth'));

        try {
            $alert = self::locked('login', function () use ($source, $success): bool {
                $now = time();
                $cutoff = $now - self::WINDOW;
                $state = (array) get_transient(self::LOGIN);
                $attempts = $state['attempts'] ?? array();
                foreach ($attempts as $key => $times) {
                    $times = array_values(array_filter($times, static fn ($time) => $time > $cutoff));
                    if ($times) $attempts[$key] = $times;
                    else unset($attempts[$key]);
                }
                $times = $attempts[$source] ?? array();
                $alert = $success && count($times) >= 20;
                $totals = array_filter($state['totals'] ?? array(), static fn ($second) => $second > $cutoff, ARRAY_FILTER_USE_KEY);
                if (!$success) {
                    $totals[$now] = ($totals[$now] ?? 0) + 1;
                    if (!$times && count($attempts) >= self::MAX_SOURCES) {
                        unset($attempts[array_key_first($attempts)]);
                        $state['incomplete_until'] = $now + self::WINDOW;
                    }
                    $attempts[$source] = array_slice(array_merge($times, array($now)), -20);
                }
                if ($alert) {
                    $state['alert'] = self::login_window($now, array_sum($totals), true);
                    unset($attempts[$source]);
                }
                $state['attempts'] = $attempts;
                $state['totals'] = $totals;
                set_transient(self::LOGIN, $state, self::WINDOW);
                return $alert;
            });
            if ($alert === null) set_transient(self::LOGIN_GAP, 1, self::WINDOW);
            if ($alert) $this->account_changed();
        } catch (\Throwable $error) {
            // Monitoring must never interrupt authentication.
        }
    }

    private static function login_snapshot(int $now): ?array
    {
        $state = (array) get_transient(self::LOGIN);
        $alert = $state['alert'] ?? null;
        if ($alert && strtotime($alert['window_ended_at']) > $now - self::WINDOW) return $alert;
        $since = (int) get_option(self::LOGIN_SINCE, 0);
        if (!$since || $since > $now - self::WINDOW || get_transient(self::LOGIN_GAP)
            || ($state['incomplete_until'] ?? 0) > $now) return null;
        $totals = array_filter($state['totals'] ?? array(), static fn ($second) => $second > $now - self::WINDOW, ARRAY_FILTER_USE_KEY);
        return self::login_window($now, array_sum($totals), false);
    }

    private static function login_window(int $end, int $failures, bool $alert): array
    {
        return array(
            'window_started_at' => gmdate('c', $end - self::WINDOW),
            'window_ended_at' => gmdate('c', $end),
            'failed_attempts' => min(10000000, $failures),
            'admin_success_after_failures' => $alert,
        );
    }

    private static function locked(string $scope, callable $work)
    {
        global $wpdb;
        $name = 'tempel_sec_' . md5(DB_NAME . '|' . $wpdb->options) . '_' . $scope;
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name)) !== 1) return null;
        try {
            return $work();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }
}
