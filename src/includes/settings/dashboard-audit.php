<?php

namespace Tempel;

/** Builds a lightweight, deterministic Templeton dashboard without spending AI tokens. */
final class Dashboard_Audit
{
    private const MAX_POSTS = 50;

    public static function snapshot(): array
    {
        $post_types = array_keys(array_filter(
            Content_Inventory::post_types(),
            static fn(array $item, string $key): bool => (int) $item['count'] > 0 && Content_Inventory::selected('post_types', $key),
            ARRAY_FILTER_USE_BOTH
        ));
        $post_types = $post_types ?: array('page');
        $ids = get_posts(array(
            'post_type' => $post_types,
            'post_status' => 'publish',
            'posts_per_page' => self::MAX_POSTS,
            'orderby' => 'modified',
            'order' => 'DESC',
            'fields' => 'ids',
            'no_found_rows' => true,
        ));

        $content_total = count($ids);
        $has_acf_sources = (bool) array_filter(
            Content_Inventory::acf_fields(),
            static fn(array $item, string $key): bool => !empty($item['supported']) && Content_Inventory::selected('acf_fields', $key),
            ARRAY_FILTER_USE_BOTH
        );
        $thin = 0;
        $without_links = 0;
        $stale = 0;
        $missing_meta = 0;
        $seo_fields = self::active_seo_fields();
        $stale_before = time() - YEAR_IN_SECONDS;

        foreach ($ids as $post_id) {
            $post = get_post((int) $post_id);
            if (!$post) continue;
            $plain = trim(wp_strip_all_tags(strip_shortcodes((string) $post->post_content)));
            if ($has_acf_sources) $plain .= ' ' . Content_Inventory::acf_text_for_post((int) $post_id);
            if (self::length($plain) < 180) $thin++;
            if (!$has_acf_sources && stripos((string) $post->post_content, '<a ') === false) $without_links++;
            if (get_post_modified_time('U', true, $post) < $stale_before) $stale++;
            if ($seo_fields && !self::has_meta_description((int) $post_id, $seo_fields)) $missing_meta++;
        }

        $dna = AI_DNA::settings();
        $dna_keys = array_keys(AI_DNA::fields());
        $dna_total = count($dna_keys);
        $dna_filled = count(array_filter($dna_keys, static fn(string $key): bool => trim((string) ($dna[$key] ?? '')) !== ''));
        $dna_reviewed = count(array_filter($dna_keys, static fn(string $key): bool => trim((string) ($dna[$key] ?? '')) !== '' && !empty($dna[AI_DNA::reviewed_key($key)])));

        $settings = get_option('tmpl_settings', array());
        $settings = is_array($settings) ? $settings : array();
        $security_on = ($settings['security_lock'] ?? '') === 'on';
        $backup = Dropbox_Backup::status();
        $backup_ok = ($backup['state'] ?? '') === 'success';
        $monitor = Status_Monitor::get_status();
        $performance_ok = ($monitor['status'] ?? '') === 'success';

        $scores = array(
            'content' => self::ratio_score($content_total, $thin + $without_links),
            'findability' => $seo_fields ? self::ratio_score($content_total, $missing_meta) : 0,
            'dna' => $dna_total > 0 ? (int) round((($dna_filled / $dna_total) * 70) + (($dna_reviewed / $dna_total) * 30)) : 0,
            'technology' => (int) (($security_on ? 40 : 0) + ($backup_ok ? 35 : 0) + ($performance_ok ? 25 : 0)),
        );

        $opportunities = array();
        if ($missing_meta > 0) $opportunities[] = self::opportunity('findability', 90, __('Ontbrekende metabeschrijvingen', 'tempel-settings'), sprintf(_n('%d recent gepubliceerd onderdeel mist een metabeschrijving.', '%d recent gepubliceerde onderdelen missen een metabeschrijving.', $missing_meta, 'tempel-settings'), $missing_meta), __('Content bekijken', 'tempel-settings'), admin_url('edit.php?post_status=publish'));
        if (!$seo_fields) $opportunities[] = self::opportunity('findability', 88, __('Geen SEO-bron actief', 'tempel-settings'), __('Templeton kan titels en metabeschrijvingen nog niet betrouwbaar inventariseren.', 'tempel-settings'), __('Bronnen beheren', 'tempel-settings'), admin_url('admin.php?page=tempel-content-inventory'));
        if ($dna_filled < $dna_total) $opportunities[] = self::opportunity('dna', 86, __('Bedrijfs-DNA is nog niet compleet', 'tempel-settings'), sprintf(__('%1$d van %2$d onderdelen zijn ingevuld.', 'tempel-settings'), $dna_filled, $dna_total), __('DNA aanvullen', 'tempel-settings'), admin_url('admin.php?page=tempel-dna-settings'));
        elseif ($dna_reviewed < $dna_total) $opportunities[] = self::opportunity('dna', 72, __('Controleer het gegenereerde DNA', 'tempel-settings'), sprintf(__('%1$d van %2$d antwoorden zijn door een mens gecontroleerd.', 'tempel-settings'), $dna_reviewed, $dna_total), __('DNA controleren', 'tempel-settings'), admin_url('admin.php?page=tempel-dna-settings'));
        if ($thin > 0) $opportunities[] = self::opportunity('content', 68, __('Dunne of lege inhoud', 'tempel-settings'), sprintf(_n('%d recent onderdeel bevat erg weinig gewone paginatekst.', '%d recente onderdelen bevatten erg weinig gewone paginatekst.', $thin, 'tempel-settings'), $thin), __('Pagina optimaliseren', 'tempel-settings'), admin_url('admin.php?page=tempel-optimization-settings'));
        if ($without_links > 0) $opportunities[] = self::opportunity('content', 60, __('Weinig zichtbare interne routes', 'tempel-settings'), sprintf(_n('%d recent onderdeel bevat geen gewone interne of externe tekstlink.', '%d recente onderdelen bevatten geen gewone interne of externe tekstlink.', $without_links, 'tempel-settings'), $without_links), __('Pagina optimaliseren', 'tempel-settings'), admin_url('admin.php?page=tempel-optimization-settings'));
        if ($stale > 0) $opportunities[] = self::opportunity('content', 55, __('Controleer oudere inhoud', 'tempel-settings'), sprintf(_n('%d onderdeel is langer dan een jaar niet bijgewerkt.', '%d onderdelen zijn langer dan een jaar niet bijgewerkt.', $stale, 'tempel-settings'), $stale), __('Content bekijken', 'tempel-settings'), admin_url('edit.php?post_status=publish'));
        if (!$security_on) $opportunities[] = self::opportunity('technology', 95, __('Beveiligingsblokkade staat uit', 'tempel-settings'), __('Plugininstallaties en nieuwe beheerders zijn momenteel niet door Tempel geblokkeerd.', 'tempel-settings'), __('Instellingen openen', 'tempel-settings'), current_user_can('manage_options') ? admin_url('admin.php?page=tempel-general-settings') : '');
        if (!$backup_ok) $opportunities[] = self::opportunity('technology', 92, __('Back-up verdient aandacht', 'tempel-settings'), (string) ($backup['message'] ?? __('Er is nog geen geslaagde externe back-up geregistreerd.', 'tempel-settings')), __('Back-ups bekijken', 'tempel-settings'), current_user_can('manage_options') ? admin_url('admin.php?page=tempel-backup-settings') : '');
        if (!$performance_ok) $opportunities[] = self::opportunity('technology', 65, __('Technische controle heeft aandacht nodig', 'tempel-settings'), (string) ($monitor['message'] ?? __('Voer een nieuwe websitecontrole uit.', 'tempel-settings')), __('Status bekijken', 'tempel-settings'), current_user_can('manage_options') ? admin_url('admin.php?page=tempel-status-settings') : '');

        usort($opportunities, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return array(
            'scores' => $scores,
            'score' => (int) round(array_sum($scores) / max(1, count($scores))),
            'opportunities' => array_slice($opportunities, 0, 8),
            'counts' => array('content' => $content_total, 'dna_filled' => $dna_filled, 'dna_total' => $dna_total, 'dna_reviewed' => $dna_reviewed),
            'limited' => $content_total === self::MAX_POSTS,
        );
    }

    private static function active_seo_fields(): array
    {
        $fields = array();
        foreach (Content_Inventory::seo_sources() as $key => $source) {
            if (!empty($source['detected']) && Content_Inventory::selected('seo', $key)) $fields = array_merge($fields, (array) $source['fields']);
        }
        return array_values(array_unique($fields));
    }

    private static function has_meta_description(int $post_id, array $fields): bool
    {
        foreach ($fields as $field) {
            if (str_contains((string) $field, 'desc') && trim((string) get_post_meta($post_id, (string) $field, true)) !== '') return true;
        }
        return false;
    }

    private static function ratio_score(int $total, int $issues): int
    {
        return $total > 0 ? max(0, (int) round((1 - min($issues, $total) / $total) * 100)) : 0;
    }

    private static function opportunity(string $area, int $priority, string $title, string $description, string $action, string $url): array
    {
        return compact('area', 'priority', 'title', 'description', 'action', 'url');
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }
}
