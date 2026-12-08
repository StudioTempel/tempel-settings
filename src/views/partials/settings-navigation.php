<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/admin.php';

function settings_navigation(): void
{
    $pages = get_admin_pages();
    $current = sanitize_key(wp_unslash($_GET['page'] ?? ''));
    $sections = array(
        __('Tempel Studio', 'tempel-settings') => array('tempel-settings', 'tempel-new-content', 'tempel-trend-watcher', 'tempel-dna-settings', 'tempel-content-inventory', 'tempel-style-guide'),
        __('Instellingen', 'tempel-settings') => array('tempel-general-settings', 'tempel-widget-settings', 'tempel-gform-address-settings', 'tempel-performance-settings', 'tempel-mail-settings', 'tempel-ai-settings', 'tempel-backup-settings'),
        __('Gereedschap', 'tempel-settings') => array('tempel-stager-settings', 'tempel-status-settings'),
    );
    foreach ($sections as $label => $slugs) {
        if (!in_array($current, $slugs, true)) continue;
        $tabs = array();
        foreach ($slugs as $slug) {
            if (isset($pages[$slug])) $tabs[$slug] = $pages[$slug]->page_title;
        }
        render_settings_tabs($label, $current, $tabs);
        return;
    }
}

function render_settings_tabs(string $label, string $active, array $tabs): void
{
    $pages = get_admin_pages();
    echo '<nav class="tempel-section-tabs" aria-label="' . esc_attr($label) . '">';
    foreach ($tabs as $slug => $title) {
        if (!isset($pages[$slug]) || !current_user_can($pages[$slug]->capability)) continue;
        echo '<a href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '"' . ($slug === $active ? ' aria-current="page"' : '') . '>' . esc_html($title) . '</a>';
    }
    echo '</nav>';
}

function get_admin_pages()
{
    return Admin::registered_pages();
}
