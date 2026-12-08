<?php

namespace {
    if (PHP_SAPI !== 'cli') exit;

    define('ABSPATH', '/tmp/');
    define('HOUR_IN_SECONDS', 3600);
    define('MINUTE_IN_SECONDS', 60);
    define('DAY_IN_SECONDS', 86400);
    define('TEMPEL_SETTINGS_VERSION', '4.15.0');
    define('TEMPEL_SETTINGS_BASENAME', 'tempel-settings/tempel.php');

    class WP_Error
    {
        public function __construct(public string $code = '', public string $message = '', public $data = null) {}
    }

    function __($text, $domain = null) { return $text; }
    function sanitize_text_field($value) { return trim((string) $value); }
    function get_plugins()
    {
        if (($GLOBALS['hub_status_plugins'] ?? null) === 'error') throw new RuntimeException('Detection failed');
        return $GLOBALS['hub_status_plugins'] ?? array();
    }
    function is_plugin_active($plugin): bool
    {
        return in_array($plugin, $GLOBALS['hub_status_active'] ?? array(), true);
    }

    function get_option($key, $default = false) { return $GLOBALS['hub_options'][$key] ?? $default; }
    function update_option($key, $value, $autoload = false) { $GLOBALS['hub_options'][$key] = $value; }
    function get_transient($key) { return false; }
    function set_transient($key, $value, $expiration) {}
    function delete_transient($key) {}
    function esc_url_raw($url) { return $url; }
    function absint($value) { return abs((int) $value); }
    function wp_generate_password($length, $special, $extra) { return str_repeat('a', $length); }
    function untrailingslashit($url) { return rtrim($url, '/'); }
    function wp_safe_remote_get($url, $args) { return $GLOBALS['hub_response']; }
    function is_wp_error($value) { return $value instanceof WP_Error; }
    function wp_remote_retrieve_response_code($value) { return $value['code']; }
    function wp_remote_retrieve_body($value) { return $value['body']; }

    function wp_get_themes($args) { return $GLOBALS['hub_status_themes']; }
    function get_stylesheet() { return 'child'; }
    function get_bloginfo($key) { return '6.9.4'; }
    function wp_html_excerpt($text, $length) { return substr($text, 0, $length); }
    function get_site_transient($key) { return $GLOBALS['hub_updates'][$key] ?? false; }
    function wp_json_encode($payload) { return json_encode($payload); }
    function wp_safe_remote_post($url, $args)
    {
        $GLOBALS['hub_status_request'] = $args;
        return $GLOBALS['hub_response'];
    }

    function hub_status_check($condition, string $label): void
    {
        if (!$condition) throw new RuntimeException($label);
        echo "PASS: {$label}\n";
    }
}

namespace Tempel\Core {
    class SecretStore { public static function decrypt($value) { return $value; } }
}

namespace Tempel {
    require_once dirname(__DIR__) . '/src/includes/settings/hub-client.php';

    $client = new \ReflectionClass(Hub_Client::class);
    $instance = $client->newInstanceWithoutConstructor();
    $detect = $client->getMethod('detect_breeze');
    $detect->setAccessible(true);

    $GLOBALS['hub_status_plugins'] = array('breeze/breeze.php' => array('Version' => '2.2.0'));
    $GLOBALS['hub_status_active'] = array('breeze/breeze.php');
    $result = $detect->invoke($instance);
    \hub_status_check($result === array('slug' => 'breeze', 'installed' => true, 'active' => true, 'version' => '2.2.0'), 'Active Breeze is reported with its detected version');

    $GLOBALS['hub_status_active'] = array();
    $result = $detect->invoke($instance);
    \hub_status_check($result['installed'] === true && $result['active'] === false && $result['version'] === '2.2.0', 'Inactive Breeze remains a known installation');

    $GLOBALS['hub_status_plugins'] = array('other/plugin.php' => array('Version' => '1.0.0'));
    $result = $detect->invoke($instance);
    \hub_status_check($result === array('slug' => 'breeze', 'installed' => false, 'active' => false, 'version' => null), 'Missing Breeze is reported explicitly');

    $GLOBALS['hub_status_plugins'] = array('breeze/breeze.php' => array('Version' => '2.3.1'));
    $GLOBALS['hub_status_active'] = array('breeze/breeze.php');
    $result = $detect->invoke($instance);
    \hub_status_check($result['active'] === true && $result['version'] === '2.3.1', 'Network-active Breeze follows WordPress active-state detection');

    $GLOBALS['hub_status_plugins'] = 'error';
    $result = $detect->invoke($instance);
    \hub_status_check($result instanceof \WP_Error && $result->code === 'tempel_hub_plugin_detection', 'Detection failures skip the status snapshot');

    $legacy = ['hub_url' => 'https://crm.studiotempel.nl', 'site_id' => 'site', 'site_secret' => 'fixture', 'config' => ['enabled' => true]];
    $option = $client->getConstant('OPTION');
    $GLOBALS['hub_options'][$option] = $legacy;
    $fetch = $client->getMethod('fetch_config');
    $GLOBALS['hub_response'] = ['code' => 401, 'body' => '{}'];
    \hub_status_check($fetch->invoke(null) === null, 'Failed live refresh reports failure despite stored config');
    \hub_status_check(Hub_Client::config() === $legacy['config'], 'Normal reads retain the last valid configuration');
    $migrated = $GLOBALS['hub_options'][$option];
    \hub_status_check($migrated === ['hub_url' => 'https://hub.studiotempel.nl'] + $legacy, 'Migration preserves stored site identity and config');
    $GLOBALS['hub_response'] = ['code' => 200, 'body' => '{"enabled":false}'];
    \hub_status_check($fetch->invoke(null) === ['enabled' => false], 'Valid disabled config counts as a successful refresh');

    $GLOBALS['hub_status_plugins'] = [
        'breeze/breeze.php' => ['Name' => 'Breeze', 'Version' => '2.2.0'],
        'private/plugin.php' => ['Name' => 'Private plugin', 'Version' => '1.0'],
    ];
    $GLOBALS['hub_status_active'] = ['breeze/breeze.php'];
    $theme = new class {
        public function get($key) { return ['Name' => 'Theme', 'Version' => '1.0'][$key]; }
    };
    $GLOBALS['hub_status_themes'] = ['child' => $theme, 'parent' => $theme];
    $checked_at = time() - 180;
    $GLOBALS['hub_updates'] = [
        'update_core' => (object) [
            'last_checked' => $checked_at,
            'version_checked' => '6.9.4',
            'updates' => [(object) ['response' => 'upgrade', 'version' => '6.9.5']],
        ],
        'update_plugins' => (object) [
            'last_checked' => $checked_at,
            'checked' => ['breeze/breeze.php' => '2.2.0', 'private/plugin.php' => '1.0'],
            'response' => ['breeze/breeze.php' => (object) ['new_version' => '2.3.0', 'package' => 'secret-link']],
        ],
        'update_themes' => (object) [
            'last_checked' => $checked_at,
            'checked' => ['parent' => '1.0'],
            'no_update' => ['parent' => ['new_version' => '1.0']],
        ],
    ];
    $GLOBALS['hub_response'] = ['code' => 500, 'body' => '{}'];
    \hub_status_check($instance->report_status() instanceof \WP_Error, 'A failed status request leaves inventory pending');
    $GLOBALS['hub_response'] = ['code' => 200, 'body' => '{"received":true}'];
    \hub_status_check($instance->report_status() === true, 'Pending inventory is retried in the next status request');
    $request = $GLOBALS['hub_status_request'];
    $payload = json_decode($request['body'], true);
    $inventory = $payload['software_inventory'];
    $headers = $request['headers'];
    $canonical = implode("\n", [$headers['X-Tempel-Timestamp'], $headers['X-Tempel-Nonce'], 'POST', '/api/tempel/v1/status', hash('sha256', $request['body'])]);
    \hub_status_check($headers['X-Tempel-Signature'] === hash_hmac('sha256', $canonical, 'fixture'), 'The exact inventory payload is HMAC-signed');
    \hub_status_check(count($payload['plugins']) === 1 && $payload['plugins'][0]['slug'] === 'breeze', 'Legacy Breeze status is preserved');
    \hub_status_check($inventory['core']['latest_version'] === '6.9.5' && $inventory['core']['update_checked_at'] === gmdate('c', $checked_at), 'Core uses the real cached update result and check time');
    \hub_status_check($inventory['plugins'][0]['active'] && !$inventory['plugins'][1]['active'] && $inventory['plugins'][1]['update_available'] === null, 'Active and inactive plugins are included, with unknown update state');
    \hub_status_check($inventory['plugins'][0]['latest_version'] === '2.3.0' && !str_contains($request['body'], 'secret-link'), 'The plugin update version is included without the download link');
    \hub_status_check($inventory['themes'][0]['active'] && !$inventory['themes'][1]['active'] && $inventory['themes'][1]['update_available'] === false, 'Child and parent themes and confirmed no-update results are included');
    $instance->report_status();
    \hub_status_check(!isset(json_decode($GLOBALS['hub_status_request']['body'], true)['software_inventory']), 'Hourly status preserves the daily inventory cadence');
    $GLOBALS['hub_options']['tempel_hub_inventory_change'] = 'change-after-last-report';
    unset($GLOBALS['hub_status_plugins']['private/plugin.php']);
    $instance->report_status();
    \hub_status_check(count(json_decode($GLOBALS['hub_status_request']['body'], true)['software_inventory']['plugins']) === 1, 'A software change sends a fresh full snapshot without removed plugins');
    $GLOBALS['hub_options']['tempel_hub_inventory_change'] = 'change-with-read-error';
    $GLOBALS['hub_status_themes'] = false;
    $instance->report_status();
    \hub_status_check(!isset(json_decode($GLOBALS['hub_status_request']['body'], true)['software_inventory']), 'An incomplete inventory does not replace the previous snapshot');

    $capability = ['schema_version' => 1, 'path' => '/api/tempel/v1/security-reports'];
    $GLOBALS['hub_response'] = ['code' => 200, 'body' => json_encode(['enabled' => false, 'security_reporting' => $capability])];
    \hub_status_check(Hub_Client::security_reporting_config(true) === $capability, 'Security reporting follows the capability independently of AI access');
    $security_body = '{"schema_version":1,"web":null}';
    Hub_Client::send_security_report($security_body);
    $request = $GLOBALS['hub_status_request'];
    $headers = $request['headers'];
    $canonical = implode("\n", [$headers['X-Tempel-Timestamp'], $headers['X-Tempel-Nonce'], 'POST', '/api/tempel/v1/security-reports', hash('sha256', $security_body)]);
    \hub_status_check($request['body'] === $security_body && $headers['X-Tempel-Signature'] === hash_hmac('sha256', $canonical, 'fixture'), 'Security reports sign the fixed endpoint and exact JSON bytes');
}
