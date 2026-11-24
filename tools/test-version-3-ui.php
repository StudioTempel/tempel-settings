<?php
// Standalone source-level regression checks for the 3.0 admin foundation.
if (PHP_SAPI !== 'cli') exit;

function check($condition, $label) {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS: {$label}\n";
}

$root = dirname(__DIR__);
$plugin = file_get_contents($root . '/tempel.php');
$admin = file_get_contents($root . '/src/admin.php');
$backup = file_get_contents($root . '/src/includes/settings/dropbox-backup.php');
$navigation = file_get_contents($root . '/src/views/partials/settings-navigation.php');
$components = file_get_contents($root . '/dist/css/admin-components.css');
$content_workflow = file_get_contents($root . '/src/views/partials/content-workflow.php');
$dashboard_audit = file_get_contents($root . '/src/includes/settings/dashboard-audit.php');
$site_audit = file_get_contents($root . '/src/includes/settings/site-audit.php');

check(strpos($plugin, "TEMPEL_SETTINGS_VERSION', '4.12.0") !== false, 'Plugin runtime version is 4.12.0');
check(file_exists($root . '/src/views/overview-settings.php'), 'Overview page exists');
check(substr_count($content_workflow, "'inventory'") > 0 && substr_count($content_workflow, "'dna'") > 0 && substr_count($content_workflow, "'optimization'") > 0, 'Content tools share one three-step workflow');
check(strpos($content_workflow, 'Content_Inventory::selected') !== false && strpos($content_workflow, 'AI_DNA::reviewed_key') !== false, 'Content workflow reports live source and DNA readiness');
check(strpos($components, '.tempel-content-workflow__step.is-current') !== false && strpos($components, '.tempel-content-next-step') !== false, 'Content workflow has consistent navigation and next-step styling');
check(strpos($dashboard_audit, 'missing_meta') !== false && strpos($dashboard_audit, 'dna_reviewed') !== false, 'Templeton dashboard combines content, SEO and DNA signals');
check(strpos($dashboard_audit, 'security_on') === false && strpos($dashboard_audit, 'backup_ok') === false && strpos($dashboard_audit, 'Status_Monitor') === false, 'Operational security and backup signals stay outside the content dashboard');
check(strpos($site_audit, 'MAX_POSTS = 100') !== false && strpos($site_audit, 'MAX_LINK_CHECKS = 15') !== false, 'Website scan has explicit workload limits');
check(strpos($site_audit, 'AI_Assistant') === false && strpos($site_audit, 'tokens_used') !== false, 'Website scan uses no AI tokens');
check(strpos($site_audit, 'scan_performance_and_security') !== false && strpos($site_audit, 'missing_alt_count') !== false, 'Website scan covers content, accessibility, speed and security');
check(strpos($site_audit, "'suggestion'") !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'Suggestie: ') !== false, 'Every website finding can include a concrete suggestion');
check(strpos($site_audit, 'RESULT_OPTION') !== false && strpos($site_audit, 'update_finding_state') !== false, 'Website findings persist as an actionable list');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), "latestPath") !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), "'resolved', 'ignored'") !== false, 'Latest website scan reloads with resolved and ignored actions');
check(strpos($dashboard_audit, 'OpenAI') === false && strpos($dashboard_audit, 'AI_Assistant') === false, 'Dashboard snapshot spends no AI tokens');
check(strpos($components, '.tempel-insight-layout') !== false && strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'Waar kun je nu verbeteren?') !== false, 'Dashboard presents a distinct prioritized cockpit');
check(strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'Veelgebruikte acties') === false, 'Overview omits the redundant quick actions card');
$widget_view = file_get_contents($root . '/src/views/widget-settings.php');
$settings_js = file_get_contents($root . '/dist/js/settings.js');
check(strpos($widget_view, 'tempel-widget-field--full') !== false, 'Conversion form selection uses a full-width field');
check(substr_count($widget_view, 'tempel-post-type-dependent') === 2, 'Post type detail fields share a conditional UI class');
check(strpos($settings_js, 'syncPostTypeConversionFields') !== false, 'Post type detail fields follow their toggle without a reload');
check(file_exists($root . '/dist/css/admin-tokens.css'), 'Design tokens exist');
check(strpos($components, '.tempel-ui-progress') !== false, 'Shared progress component exists');
check(strpos($settings_js, 'initLiveSettingsSave') !== false && strpos($settings_js, "endsWith('/options.php')") !== false, 'Settings forms use central live saving');
check(strpos($settings_js, "form.getAttribute('action')") !== false && strpos($settings_js, 'window.fetch(actionUrl') !== false, 'Live saving avoids WordPress form-action field clobbering');
check(strpos($settings_js, "'Opslaan…'") !== false && strpos($settings_js, "'Opgeslagen'") !== false && strpos($settings_js, "'Kon niet opslaan'") !== false, 'Live saving exposes clear status feedback');
check(strpos($settings_js, 'window.tempelShowSaveStatus') !== false && strpos($settings_js, 'MutationObserver') !== false, 'Every Tempel save can use the fixed bottom-right confirmation');
check(strpos($settings_js, "submitter.name === 'action'") !== false, 'Explicit action buttons are excluded from live saving');
check(strpos($components, '.tempel-autosave-form .settings__form__footer') !== false && strpos($components, '.tempel-autosave-form p.submit') !== false, 'Save controls are hidden only after live saving initializes');
check(strpos($settings_js, 'if (saving)') !== false && strpos($settings_js, 'pending || dirty') !== false, 'Rapid changes are serialized before live saving');
check(strpos($components, 'body.wp-admin.tempel-settings-admin') !== false, 'Every Tempel screen receives the central themed canvas');
check(strpos($components, 'margin-left: auto') !== false && strpos($components, '> .checkbox__switch') !== false, 'Settings toggles align at the right edge');
check(strpos($components, '.tempel-mail-editor-field .settings__field__inner') !== false, 'Mail WYSIWYG uses the full-width field layout');
check(strpos($components, '#tmpl_ai_settings .settings__label__wrap .label__desc') !== false, 'AI field labels and descriptions have a readable hierarchy');
check(strpos(file_get_contents($root . '/dist/css/admin-tokens.css'), 'body.tempel-theme-light') !== false, 'Light theme has central design tokens');
check(strpos($components, 'tempel-theme-light .tempel-backup-hero') !== false, 'Legacy backup surfaces follow the light theme');
check(strpos($components, 'tempel-theme-light .tempel-stager-card') !== false, 'Migration cards follow the light theme');
check(strpos($components, 'tempel-theme-light .tempel-status-card') !== false, 'Status cards follow the light theme');
check(strpos($admin, "'admin_light_theme'") !== false && strpos($plugin, 'apply_admin_light_theme_default') !== false, 'Light theme is configurable and enabled once by default');
check(strpos($components, 'background: #fff !important') !== false, 'Mail WYSIWYG keeps the familiar white document surface');
check(strpos($admin, "add_filter('admin_body_class', array(\$this, 'add_admin_body_class'))") !== false, 'Admin registers the future-proof Tempel screen body class');
check(strpos($admin, "str_starts_with(\$screen_id, 'admin_page_tempel-')") !== false && strpos($admin, 'self::$registered_pages[$page]') !== false, 'Hidden Tempel detail pages receive the shared styles');
check(strpos($admin, "remove_submenu_page('tempel-settings'") === false, 'Detail pages remain registered for direct access');
check(strpos($admin, 'tempel-settings-submenu-visibility') !== false, 'Duplicate detail links are hidden visually');
check(strpos($navigation, "__('Templeton'") !== false && strpos($navigation, "__('Instellingen'") !== false && strpos($navigation, "__('Gereedschap'") !== false, 'Navigation contains the three clear destinations');
check(strpos($navigation, "array('tempel-backup-settings', 'tempel-stager-settings', 'tempel-status-settings')") !== false, 'Status and log are grouped with tools');
check(substr_count($admin, "'edit_pages'") >= 4 && strpos($admin, 'option_page_capability_tempel_content_inventory') !== false, 'Editors can use only the complete Templeton workflow');
check(strpos($admin, "new General_Settings(") !== false && strpos($admin, "new Status_Settings(") !== false, 'Administrative settings and status remain separately registered');
check(strpos($navigation, "'tempel-info-settings'") === false, 'Info no longer appears as a separate navigation item');
check(strpos(file_get_contents($root . '/src/views/status-settings.php'), 'render_sections()') !== false, 'Status and log page contains the Info sections');
check(strpos($admin, 'tempel_dropbox_backup_status') !== false, 'Live backup status is localized for the admin');
check(strpos($backup, "wp_ajax_tempel_dropbox_backup_status") !== false, 'Live backup status endpoint is registered');
check(strpos($backup, 'SecretStore::encrypt') !== false, 'Dropbox credentials are encrypted at rest');
check(strpos($admin, "array('tmpl-settings-overrides')") !== false, 'Components load after legacy overrides');
