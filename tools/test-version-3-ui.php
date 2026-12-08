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

check(str_starts_with($plugin, "<?php\n\nnamespace Tempel;"), 'Plugin entrypoint starts with an unprefixed PHP tag and namespace');
check(preg_match('/^ \* Version:\s*([0-9.]+)/m', $plugin, $version) === 1
    && strpos($plugin, "TEMPEL_SETTINGS_VERSION', '" . $version[1] . "'") !== false, 'Plugin header and runtime versions match');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'tempel-site-audit-group') !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), "'post-' + String(item.post_id)") !== false, 'SEO findings are grouped per published item');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), "generate.textContent = 'Genereer oplossing'") !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'generateFindingProposal(article, generate, status)') !== false, 'Each finding has its own proposal button');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'generateGroupProposals') === false, 'Opening an item does not use AI automatically');
check(strpos($site_audit, 'WP_DEBUG_DISPLAY') === false, 'SEO scan omits the operational WP_DEBUG_DISPLAY warning');
check(file_exists($root . '/src/views/overview-settings.php'), 'Overview page exists');
check(substr_count($content_workflow, "'inventory'") > 0 && substr_count($content_workflow, "'dna'") > 0 && substr_count($content_workflow, "'optimization'") > 0, 'Content tools share one three-step workflow');
check(strpos($content_workflow, 'Content_Inventory::selected') !== false && strpos($content_workflow, 'AI_DNA::reviewed_key') !== false, 'Content workflow reports live source and DNA readiness');
check(strpos($components, '.tempel-content-workflow__step.is-current') !== false && strpos($components, '.tempel-content-next-step') !== false, 'Content workflow has consistent navigation and next-step styling');
check(strpos($dashboard_audit, 'missing_meta') !== false && strpos($dashboard_audit, 'dna_reviewed') !== false, 'Templeton dashboard combines content, SEO and DNA signals');
check(strpos($dashboard_audit, 'security_on') === false && strpos($dashboard_audit, 'backup_ok') === false && strpos($dashboard_audit, 'Status_Monitor') === false, 'Operational security and backup signals stay outside the content dashboard');
check(strpos($site_audit, 'MAX_POSTS = 100') !== false && strpos($site_audit, 'MAX_LINK_CHECKS = 15') !== false, 'Website scan has explicit workload limits');
check(strpos($site_audit, 'MAX_CONTENT_REVIEWS = 10') !== false && strpos($site_audit, 'review_site_content') !== false && strpos($site_audit, 'tokens_used') !== false, 'Editorial review is bounded and reports token usage');
check(strpos($site_audit, "spawn_cron(time())") !== false && strpos($site_audit, 'restart_requested_at') !== false, 'SEO scan starts cron immediately and retries a queued job once');
check(strpos($site_audit, 'scan_performance_and_security') !== false && strpos($site_audit, 'missing_alt_count') !== false, 'Website scan covers content, accessibility, speed and security');
check(strpos($site_audit, 'scan_positioning_and_conversion') !== false && strpos($site_audit, 'has_unsubstantiated_result_claim') !== false && strpos($site_audit, 'cta_links') !== false, 'Website scan covers positioning, conversion consistency and substantiated result claims');
check(strpos($site_audit, 'short_seo_title') !== false && strpos($site_audit, 'long_meta') !== false && strpos($site_audit, 'seo_meta') !== false, 'SEO scan evaluates search-result titles and descriptions');
check(strpos($site_audit, "array_slice(\$findings, 0, 200)") !== false && strpos($site_audit, "__('Metabeschrijving ontbreekt'") !== false, 'Page findings remain separate and are not collapsed into one website-wide task');
check(strpos($site_audit, "'certainty'") !== false && strpos($site_audit, "'source'") !== false, 'Website findings distinguish evidence, indications and hypotheses with a source');
check(strpos($site_audit, "'suggestion'") !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'tempel-site-audit-finding__info') !== false, 'Every website finding can include a compact explanatory suggestion');
check(strpos($site_audit, 'RESULT_OPTION') !== false && strpos($site_audit, 'update_finding_state') !== false, 'Website findings persist as an actionable list');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), "latestPath") !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), "article.dataset.generate") !== false, 'Latest website scan reloads with direct proposal actions');
check(strpos($site_audit, "'post_status' => 'publish'") !== false && strpos($site_audit, "'item_type'") !== false, 'SEO tasks use published content and expose its content type');
check(strpos($site_audit, "'meta_description'") !== false && strpos($site_audit, "'seo_title'") !== false, 'Concrete SEO tasks expose focused generation actions');
check(strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'Genereer oplossing') !== false && strpos(file_get_contents($root . '/dist/js/site-audit.js'), 'Opgelost') === false, 'Passive resolved action is replaced by explicit solution generation');
check(strpos($dashboard_audit, 'OpenAI') === false && strpos($dashboard_audit, 'AI_Assistant') === false, 'Dashboard snapshot spends no AI tokens');
check(strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'Start SEO-scan') !== false && strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'SEO- en inhoudsverbeteringen') !== false, 'Dashboard exposes one clear SEO scan action and one result area');
check(strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'tempel-page-scan') === false && strpos(file_get_contents($root . '/src/views/overview-settings.php'), 'tempel-optimization-start') === false, 'Dashboard omits the separate page optimization form');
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
check(strpos($navigation, "__('Tempel Studio'") !== false && strpos($navigation, "__('Instellingen'") !== false && strpos($navigation, "__('Gereedschap'") !== false, 'Navigation contains the three clear destinations');
check(strpos($navigation, "array('tempel-stager-settings', 'tempel-status-settings')") !== false, 'Status and log are grouped with tools');
check(preg_match("/new Content_Inventory_Settings\([\s\S]*?'manage_options'\s*\)/", $admin) === 1
    && preg_match("/new Style_Guide_Settings\([\s\S]*?'manage_options'\s*\)/", $admin) === 1
    && strpos($admin, 'option_page_capability_tempel_content_inventory') !== false, 'Fields and Style are restricted to administrators');
check(strpos($admin, "new General_Settings(") !== false && strpos($admin, "new Status_Settings(") !== false, 'Administrative settings and status remain separately registered');
check(strpos($navigation, "'tempel-info-settings'") === false, 'Info no longer appears as a separate navigation item');
check(strpos(file_get_contents($root . '/src/views/status-settings.php'), 'render_sections()') !== false, 'Status and log page contains the Info sections');
check(strpos($admin, 'tempel_dropbox_backup_status') !== false, 'Live backup status is localized for the admin');
check(strpos($backup, "wp_ajax_tempel_dropbox_backup_status") !== false, 'Live backup status endpoint is registered');
check(strpos($backup, 'SecretStore::encrypt') !== false, 'Dropbox credentials are encrypted at rest');
check(strpos($admin, "array('tmpl-settings-overrides')") !== false, 'Components load after legacy overrides');
