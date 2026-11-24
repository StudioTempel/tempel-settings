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

    function hub_status_check($condition, string $label): void
    {
        if (!$condition) throw new RuntimeException($label);
        echo "PASS: {$label}\n";
    }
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
}
