<?php

$root = dirname(__DIR__);
$scanner = file_get_contents($root . '/src/includes/settings/style-guide.php');
$view = file_get_contents($root . '/src/views/style-guide-settings.php');
$admin = file_get_contents($root . '/src/admin.php');
$settings = file_get_contents($root . '/src/settings.php');
$navigation = file_get_contents($root . '/src/views/partials/settings-navigation.php');
$css = file_get_contents($root . '/dist/css/admin-components.css');

function check_styleguide(bool $condition, string $message): void
{
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
    echo "PASS: {$message}\n";
}

check_styleguide(strpos($scanner, "MAX_STYLESHEETS = 12") !== false && strpos($scanner, "MAX_CSS_BYTES = 750000") !== false, 'Styleguide scan is strictly bounded');
check_styleguide(strpos($scanner, '), 0, 3)') !== false && strpos($scanner, 'rank($values, 7)') !== false, 'Styleguide shows only dominant reusable patterns');
check_styleguide(strpos($scanner, 'monospace') !== false && strpos($scanner, 'rgba?') !== false, 'Styleguide filters technical font and transparent color noise');
check_styleguide(strpos($scanner, 'wp_safe_remote_get') !== false && strpos($scanner, 'is_local_url') !== false, 'Styleguide only fetches safe local website resources');
check_styleguide(strpos($scanner, "'colors'") !== false && strpos($scanner, "'fonts'") !== false && strpos($scanner, "'spacing'") !== false && strpos($scanner, "'buttons'") !== false, 'Styleguide inventories core visual tokens and components');
check_styleguide(strpos($scanner, "'images'") !== false && strpos($scanner, "'forms'") !== false && strpos($scanner, "'navigation'") !== false && strpos($scanner, "'cards'") !== false && strpos($scanner, "'layout'") !== false, 'Styleguide inventories imagery, forms, navigation, cards and layout');
check_styleguide(strpos($scanner, "current_user_can('manage_options')") !== false && strpos($scanner, "check_admin_referer('tempel_style_guide_scan')") !== false, 'Styleguide scan is restricted to administrators and nonce protected');
check_styleguide(strpos($view, "esc_html_e('Styleguide'") !== false && strpos($view, 'Er worden geen AI-tokens gebruikt') !== false, 'Styleguide has a clear editor-facing page');
check_styleguide(strpos($view, 'Logo en fotografie') !== false && strpos($view, 'Layout en responsive') !== false, 'Styleguide presents the additional patterns visually');
check_styleguide(strpos($admin, "'tempel-style-guide'") !== false && strpos($navigation, "'tempel-style-guide'") !== false, 'Styleguide is registered in Templeton navigation');
check_styleguide(strpos($settings, 'new Style_Guide()') !== false, 'Styleguide scanner is initialized');
check_styleguide(strpos($css, '.tempel-style-guide__swatches') !== false && strpos($css, '.tempel-style-guide__grid') !== false, 'Styleguide uses the shared responsive UI system');
check_styleguide(strpos($css, 'max-width: 1240px') !== false, 'Styleguide has a calm maximum reading width');
check_styleguide(strpos($css, '.tempel-style-guide__card-preview') !== false && strpos($css, '.tempel-style-guide__layout-preview') !== false, 'Styleguide has visual component and layout previews');
