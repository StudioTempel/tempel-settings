<?php

namespace Tempel;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Runs a bounded, deterministic website audit without sending content to AI. */
final class Site_Audit
{
    private const START_ROUTE = '/site-audit/start';
    private const STATUS_ROUTE = '/site-audit/status/(?P<job_id>[a-f0-9]{32})';
    private const LATEST_ROUTE = '/site-audit/latest';
    private const FINDING_ROUTE = '/site-audit/finding';
    private const RESULT_OPTION = 'tempel_site_audit_last_result';
    private const STATE_OPTION = 'tempel_site_audit_finding_states';
    private const JOB_HOOK = 'tempel_process_site_audit';
    private const JOB_TTL = 6 * HOUR_IN_SECONDS;
    private const MAX_POSTS = 100;
    private const MAX_LINK_CHECKS = 15;

    public function __construct()
    {
        add_action('rest_api_init', array($this, 'register_routes'));
        add_action(self::JOB_HOOK, array($this, 'process'));
    }

    public function register_routes(): void
    {
        register_rest_route('tempel/v1', self::START_ROUTE, array(
            'methods' => 'POST',
            'callback' => array($this, 'start'),
            'permission_callback' => static fn(): bool => current_user_can('edit_pages'),
        ));
        register_rest_route('tempel/v1', self::STATUS_ROUTE, array(
            'methods' => 'GET',
            'callback' => array($this, 'status'),
            'permission_callback' => array($this, 'can_read'),
        ));
        register_rest_route('tempel/v1', self::LATEST_ROUTE, array(
            'methods' => 'GET',
            'callback' => array($this, 'latest'),
            'permission_callback' => static fn(): bool => current_user_can('edit_pages'),
        ));
        register_rest_route('tempel/v1', self::FINDING_ROUTE, array(
            'methods' => 'POST',
            'callback' => array($this, 'update_finding_state'),
            'permission_callback' => static fn(): bool => current_user_can('edit_pages'),
        ));
    }

    public function start(): WP_REST_Response
    {
        $job_id = md5(wp_generate_uuid4() . '|' . get_current_user_id() . '|' . microtime(true));
        $job = array('id' => $job_id, 'user_id' => get_current_user_id(), 'status' => 'queued', 'phase' => __('Scan voorbereiden', 'tempel-settings'), 'progress' => 5, 'started_at' => time());
        set_transient($this->key($job_id), $job, self::JOB_TTL);
        wp_schedule_single_event(time(), self::JOB_HOOK, array($job_id));
        return new WP_REST_Response(array('job_id' => $job_id), 202);
    }

    public function can_read(WP_REST_Request $request): bool
    {
        $job = get_transient($this->key(sanitize_key((string) $request->get_param('job_id'))));
        return is_array($job) && (int) ($job['user_id'] ?? 0) === get_current_user_id() && current_user_can('edit_pages');
    }

    public function status(WP_REST_Request $request)
    {
        $job = get_transient($this->key(sanitize_key((string) $request->get_param('job_id'))));
        return is_array($job) ? new WP_REST_Response($job) : new WP_Error('tempel_site_audit_missing', __('Deze scan bestaat niet meer.', 'tempel-settings'), array('status' => 404));
    }

    public function latest(): WP_REST_Response
    {
        $stored = get_option(self::RESULT_OPTION, array());
        if (is_array($stored) && isset($stored['result']['findings']) && is_array($stored['result']['findings'])) {
            $stored['result']['findings'] = $this->hydrate_finding_states($stored['result']['findings'], false);
            update_option(self::RESULT_OPTION, $stored, false);
        }
        return new WP_REST_Response(is_array($stored) ? $stored : array());
    }

    public function update_finding_state(WP_REST_Request $request)
    {
        $finding_id = sanitize_key((string) $request->get_param('finding_id'));
        $state = sanitize_key((string) $request->get_param('state'));
        if ($finding_id === '' || !in_array($state, array('open', 'resolved', 'ignored'), true)) {
            return new WP_Error('tempel_site_audit_state', __('Deze actiestatus is ongeldig.', 'tempel-settings'), array('status' => 400));
        }

        $states = get_option(self::STATE_OPTION, array());
        if (!is_array($states)) $states = array();
        $states[$finding_id] = array('state' => $state, 'updated_at' => time(), 'user_id' => get_current_user_id());
        update_option(self::STATE_OPTION, $states, false);

        $stored = get_option(self::RESULT_OPTION, array());
        if (is_array($stored) && isset($stored['result']['findings']) && is_array($stored['result']['findings'])) {
            foreach ($stored['result']['findings'] as &$finding) {
                if (($finding['id'] ?? '') === $finding_id) $finding['state'] = $state;
            }
            unset($finding);
            update_option(self::RESULT_OPTION, $stored, false);
        }

        return new WP_REST_Response(array('finding_id' => $finding_id, 'state' => $state));
    }

    public function process(string $job_id): void
    {
        $job = get_transient($this->key($job_id));
        if (!is_array($job)) return;
        $this->update($job_id, array('status' => 'running', 'phase' => __('Pagina’s en websitevelden verzamelen', 'tempel-settings'), 'progress' => 15));

        try {
            $result = $this->scan($job_id);
            $this->update($job_id, array('status' => 'complete', 'phase' => __('Sitescan afgerond', 'tempel-settings'), 'progress' => 100, 'result' => $result, 'finished_at' => time()));
            update_option(self::RESULT_OPTION, array('finished_at' => time(), 'result' => $result), false);
        } catch (\Throwable $error) {
            $this->update($job_id, array('status' => 'failed', 'phase' => __('Sitescan mislukt', 'tempel-settings'), 'progress' => 100, 'error' => $error->getMessage()));
        }
    }

    private function scan(string $job_id): array
    {
        $post_types = array_keys(array_filter(Content_Inventory::post_types(), static fn(array $item, string $key): bool => (int) $item['count'] > 0 && Content_Inventory::selected('post_types', $key), ARRAY_FILTER_USE_BOTH));
        $ids = get_posts(array('post_type' => $post_types ?: array('page'), 'post_status' => 'publish', 'posts_per_page' => self::MAX_POSTS, 'orderby' => 'modified', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => true));
        $seo_fields = $this->seo_fields();
        $findings = array();
        $links = array();
        $titles = array();
        $samples = array();
        $counts = array('posts' => count($ids), 'thin' => 0, 'missing_meta' => 0, 'missing_alt' => 0, 'missing_h1' => 0, 'broken_links' => 0, 'php_errors' => 0, 'plugin_updates' => 0);

        foreach ($ids as $index => $post_id) {
            $post = get_post((int) $post_id);
            if (!$post) continue;
            $html = (string) $post->post_content;
            $plain = trim(wp_strip_all_tags(strip_shortcodes($html)) . ' ' . Content_Inventory::acf_text_for_post((int) $post_id));
            if ($this->length($plain) < 180) { $counts['thin']++; $samples['thin'] ??= $post; }
            if (!preg_match('/<h1\b/i', $html)) { $counts['missing_h1']++; $samples['missing_h1'] ??= $post; }
            if ($seo_fields && !$this->has_meta((int) $post_id, $seo_fields)) { $counts['missing_meta']++; $samples['missing_meta'] ??= $post; }
            $missing_alt = $this->missing_alt_count($html, (int) $post_id);
            if ($missing_alt > 0) { $counts['missing_alt'] += $missing_alt; $samples['missing_alt'] ??= $post; }
            $title_key = strtolower(trim(wp_strip_all_tags((string) $post->post_title)));
            if ($title_key !== '') $titles[$title_key][] = $post;
            preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', $html, $matches);
            foreach ((array) ($matches[1] ?? array()) as $url) {
                $check_url = $this->checkable_url($url);
                if ($check_url !== '') $links[$check_url] = $post;
            }
            if ($index % 10 === 0) $this->update($job_id, array('phase' => __('Inhoud, SEO en afbeeldingen controleren', 'tempel-settings'), 'progress' => min(58, 20 + (int) (($index / max(1, count($ids))) * 38))));
        }

        if ($counts['missing_meta'] > 0) $this->aggregate_finding($findings, 'seo', 'high', __('Metabeschrijvingen ontbreken', 'tempel-settings'), sprintf(_n('%d recent onderdeel mist een metabeschrijving.', '%d recente onderdelen missen een metabeschrijving.', $counts['missing_meta'], 'tempel-settings'), $counts['missing_meta']), __('Schrijf per pagina een unieke samenvatting van ongeveer 120–155 tekens: beantwoord de zoekvraag, benoem het concrete voordeel en sluit passend af.', 'tempel-settings'), $samples['missing_meta'] ?? null);
        if ($counts['thin'] > 0) $this->aggregate_finding($findings, 'content', 'medium', __('Dunne inhoud gevonden', 'tempel-settings'), sprintf(_n('%d onderdeel bevat minder dan 180 tekens bruikbare tekst.', '%d onderdelen bevatten minder dan 180 tekens bruikbare tekst.', $counts['thin'], 'tempel-settings'), $counts['thin']), __('Voeg eerst een direct antwoord toe en onderbouw dit daarna met werkwijze, bewijs, voorwaarden en een logische vervolgstap.', 'tempel-settings'), $samples['thin'] ?? null);
        if ($counts['missing_alt'] > 0) $this->aggregate_finding($findings, 'accessibility', 'medium', __('Altteksten ontbreken', 'tempel-settings'), sprintf(_n('%d afbeelding mist een alttekst.', '%d afbeeldingen missen een alttekst.', $counts['missing_alt'], 'tempel-settings'), $counts['missing_alt']), __('Beschrijf kort wat functioneel op de afbeelding te zien is. Laat de alttekst leeg als de afbeelding uitsluitend decoratief is.', 'tempel-settings'), $samples['missing_alt'] ?? null);
        if ($counts['missing_h1'] > 0) $this->aggregate_finding($findings, 'content', 'low', __('Hoofdkoppen controleren', 'tempel-settings'), sprintf(_n('Bij %d onderdeel is geen H1 in de bewerkbare inhoud gevonden; het thema kan deze wel tonen.', 'Bij %d onderdelen is geen H1 in de bewerkbare inhoud gevonden; het thema kan deze wel tonen.', $counts['missing_h1'], 'tempel-settings'), $counts['missing_h1']), __('Controleer eerst de voorkant. Ontbreekt de kop daar ook, gebruik dan één unieke H1 die de hoofdvraag van de pagina duidelijk maakt.', 'tempel-settings'), $samples['missing_h1'] ?? null);

        foreach ($titles as $title => $posts) {
            if (count($posts) < 2) continue;
            $this->aggregate_finding($findings, 'seo', 'medium', __('Dubbele paginatitel', 'tempel-settings'), sprintf(__('De titel “%1$s” wordt op %2$d onderdelen gebruikt.', 'tempel-settings'), $title, count($posts)), __('Maak iedere titel specifiek voor het onderwerp, paginatype of de doelgroep zodat bezoekers en zoekmachines het verschil direct begrijpen.', 'tempel-settings'), $posts[0]);
        }

        $this->update($job_id, array('phase' => __('Interne links en HTTP-status controleren', 'tempel-settings'), 'progress' => 65));
        foreach (array_slice($links, 0, self::MAX_LINK_CHECKS, true) as $url => $post) {
            $response = wp_safe_remote_head($url, array('timeout' => 3, 'redirection' => 3, 'user-agent' => 'Templeton Site Audit/' . TEMPEL_SETTINGS_VERSION));
            $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            if ($code === 0 || $code >= 400) { $counts['broken_links']++; $this->finding($findings, 'links', 'high', __('Link geeft een fout', 'tempel-settings'), $post, sprintf(__('De link %1$s antwoordt met HTTP %2$s.', 'tempel-settings'), $url, $code ?: __('geen antwoord', 'tempel-settings')), __('Werk de link bij naar de actuele bestemming of verwijder hem als er geen relevant alternatief bestaat.', 'tempel-settings')); }
        }

        $this->update($job_id, array('phase' => __('Snelheid en beveiligingsbasis controleren', 'tempel-settings'), 'progress' => 80));
        $this->scan_performance_and_security($findings, $counts);

        $this->update($job_id, array('phase' => __('WordPress-status en foutenlog controleren', 'tempel-settings'), 'progress' => 90));
        $counts['php_errors'] = $this->recent_php_error_count();
        if ($counts['php_errors'] > 0) $findings[] = $this->site_finding('technical', 'high', __('Recente PHP-fouten gevonden', 'tempel-settings'), sprintf(_n('%d foutmelding staat in het recente deel van debug.log.', '%d foutmeldingen staan in het recente deel van debug.log.', $counts['php_errors'], 'tempel-settings'), $counts['php_errors']), __('Controleer de nieuwste regels in het logboek, los eerst fatale fouten op en wis het log pas nadat de oorzaak is verholpen.', 'tempel-settings'), current_user_can('manage_options') ? admin_url('admin.php?page=tempel-status-settings') : '');
        if ((string) get_option('blog_public', '1') !== '1') $findings[] = $this->site_finding('seo', 'high', __('Zoekmachines worden geblokkeerd', 'tempel-settings'), __('De WordPress-instelling voor zichtbaarheid staat op niet indexeren.', 'tempel-settings'), __('Zet indexering alleen aan wanneer dit de publieke productiesite is en er geen tijdelijke afscherming meer nodig is.', 'tempel-settings'), current_user_can('manage_options') ? admin_url('options-reading.php') : '');
        if (!(int) get_option('site_icon', 0)) $findings[] = $this->site_finding('content', 'low', __('Geen site-icoon ingesteld', 'tempel-settings'), __('Een herkenbaar favicon ontbreekt.', 'tempel-settings'), __('Gebruik een eenvoudig vierkant merkbeeld dat ook op klein formaat herkenbaar blijft.', 'tempel-settings'), current_user_can('manage_options') ? admin_url('options-general.php') : '');

        $weights = array('high' => 3, 'medium' => 2, 'low' => 1);
        usort($findings, static fn(array $a, array $b): int => ($weights[$b['priority']] ?? 0) <=> ($weights[$a['priority']] ?? 0));
        $findings = $this->hydrate_finding_states($findings, true);
        $posts_total = max(1, count($ids));
        $links_total = max(1, min(count($links), self::MAX_LINK_CHECKS));
        $site_penalty = min(25, array_sum(array_map(static fn(array $item): int => $weights[$item['priority']] ?? 1, $findings)));
        $penalty = (int) round(min(25, ($counts['missing_meta'] / $posts_total) * 25) + min(15, ($counts['thin'] / $posts_total) * 15) + min(15, ($counts['missing_alt'] / $posts_total) * 10) + min(10, ($counts['missing_h1'] / $posts_total) * 10) + min(15, ($counts['broken_links'] / $links_total) * 15) + $site_penalty);
        return array('score' => max(0, 100 - $penalty), 'counts' => $counts, 'findings' => array_slice($findings, 0, 20), 'scanned_posts' => count($ids), 'checked_links' => min(count($links), self::MAX_LINK_CHECKS), 'limited' => count($ids) === self::MAX_POSTS, 'tokens_used' => 0, 'console_note' => __('Consolefouten zijn niet opgenomen: daarvoor is een aparte browsercrawler nodig.', 'tempel-settings'));
    }

    private function finding(array &$findings, string $area, string $priority, string $title, \WP_Post $post, string $description, string $suggestion = ''): void
    {
        $findings[] = array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'item' => $post->post_title ?: __('(Zonder titel)', 'tempel-settings'), 'url' => get_edit_post_link($post->ID, 'raw') ?: '');
    }

    private function aggregate_finding(array &$findings, string $area, string $priority, string $title, string $description, string $suggestion, ?\WP_Post $sample): void
    {
        $findings[] = array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'item' => __('Websitebreed', 'tempel-settings'), 'url' => $sample ? (get_edit_post_link($sample->ID, 'raw') ?: '') : '');
    }

    private function seo_fields(): array
    {
        $fields = array();
        foreach (Content_Inventory::seo_sources() as $key => $source) if (!empty($source['detected']) && Content_Inventory::selected('seo', $key)) $fields = array_merge($fields, (array) ($source['fields'] ?? array()));
        return array_values(array_unique($fields));
    }

    private function has_meta(int $post_id, array $fields): bool
    {
        foreach ($fields as $field) if (trim(wp_strip_all_tags((string) get_post_meta($post_id, $field, true))) !== '') return true;
        return false;
    }

    private function missing_alt_count(string $html, int $post_id): int
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $images);
        $missing = 0;
        foreach ((array) ($images[0] ?? array()) as $image) if (!preg_match('/\balt\s*=\s*["\'][^"\']+["\']/i', $image)) $missing++;
        $thumbnail = get_post_thumbnail_id($post_id);
        if ($thumbnail && trim((string) get_post_meta($thumbnail, '_wp_attachment_image_alt', true)) === '') $missing++;
        return $missing;
    }

    private function checkable_url(string $url): string
    {
        if ($url === '' || str_starts_with($url, '#') || preg_match('#^(mailto:|tel:|javascript:)#i', $url)) return '';
        $absolute = wp_http_validate_url($url) ? $url : home_url('/' . ltrim($url, '/'));
        return wp_parse_url($absolute, PHP_URL_HOST) === wp_parse_url(home_url('/'), PHP_URL_HOST) ? esc_url_raw($absolute) : '';
    }

    private function recent_php_error_count(): int
    {
        $file = WP_CONTENT_DIR . '/debug.log';
        if (!is_readable($file) || filesize($file) <= 0) return 0;
        $size = min(262144, (int) filesize($file));
        $handle = fopen($file, 'rb');
        if (!$handle) return 0;
        fseek($handle, -$size, SEEK_END);
        $tail = (string) fread($handle, $size);
        fclose($handle);
        return preg_match_all('/PHP (Fatal error|Parse error|Warning|Deprecated):/i', $tail) ?: 0;
    }

    private function scan_performance_and_security(array &$findings, array &$counts): void
    {
        $started = microtime(true);
        $response = wp_safe_remote_get(home_url('/'), array('timeout' => 8, 'redirection' => 3, 'user-agent' => 'Templeton Site Audit/' . TEMPEL_SETTINGS_VERSION));
        $duration = microtime(true) - $started;
        if (is_wp_error($response)) {
            $findings[] = $this->site_finding('performance', 'high', __('Homepage kon niet worden gemeten', 'tempel-settings'), $response->get_error_message(), __('Controleer DNS, SSL en de serverlogs en voer de scan daarna opnieuw uit.', 'tempel-settings'));
        } else {
            $code = (int) wp_remote_retrieve_response_code($response);
            $size = strlen((string) wp_remote_retrieve_body($response));
            if ($code >= 400) $findings[] = $this->site_finding('performance', 'high', __('Homepage geeft een HTTP-fout', 'tempel-settings'), sprintf(__('De homepage antwoordt met HTTP %d.', 'tempel-settings'), $code), __('Controleer redirects, permalinkregels en serverlogs voordat je inhoud aanpast.', 'tempel-settings'));
            if ($duration > 1.5) $findings[] = $this->site_finding('performance', 'high', __('Trage serverrespons op homepage', 'tempel-settings'), sprintf(__('De servermeting duurde %.2f seconden. Dit is geen volledige Core Web Vitals-meting.', 'tempel-settings'), $duration), __('Controleer eerst paginacache, trage databasequeries en zware plugins; meet daarna opnieuw met een browsertool.', 'tempel-settings'));
            elseif ($duration > 0.8) $findings[] = $this->site_finding('performance', 'medium', __('Serverrespons kan sneller', 'tempel-settings'), sprintf(__('De servermeting duurde %.2f seconden.', 'tempel-settings'), $duration), __('Controleer of paginacache en objectcache actief zijn en vergelijk de respons na het legen en opwarmen van de cache.', 'tempel-settings'));
            if ($size > 1048576) $findings[] = $this->site_finding('performance', 'medium', __('Homepage-HTML is groot', 'tempel-settings'), sprintf(__('De ongecomprimeerde HTML is ongeveer %.1f MB.', 'tempel-settings'), $size / 1048576), __('Verminder verborgen blokken, grote inline-data en onnodig diepe pagebuilder-structuren.', 'tempel-settings'));
        }

        $autoload_size = strlen(serialize(wp_load_alloptions()));
        if ($autoload_size > 1048576) $findings[] = $this->site_finding('performance', 'medium', __('Veel automatisch geladen instellingen', 'tempel-settings'), sprintf(__('WordPress laadt ongeveer %.1f MB aan opties bij iedere aanvraag.', 'tempel-settings'), $autoload_size / 1048576), __('Zoek grote verweesde autoload-opties op en verwijder ze alleen nadat duidelijk is welke plugin ze heeft aangemaakt.', 'tempel-settings'));

        if (stripos(home_url('/'), 'https://') !== 0) $findings[] = $this->site_finding('security', 'high', __('Website gebruikt geen HTTPS', 'tempel-settings'), __('De ingestelde website-URL begint niet met https://.', 'tempel-settings'), __('Installeer een geldig SSL-certificaat, zet beide WordPress-URL’s op HTTPS en test redirects en mixed content.', 'tempel-settings'));
        if (!defined('DISALLOW_FILE_EDIT') || !DISALLOW_FILE_EDIT) $findings[] = $this->site_finding('security', 'medium', __('Bestandseditor is niet geblokkeerd', 'tempel-settings'), __('WordPress kan thema- en pluginbestanden vanuit wp-admin laten bewerken.', 'tempel-settings'), __('Definieer DISALLOW_FILE_EDIT als true in wp-config.php nadat je hebt bevestigd dat onderhoud via SFTP of deployment mogelijk blijft.', 'tempel-settings'));
        if (defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY) $findings[] = $this->site_finding('security', 'high', __('Foutmeldingen kunnen openbaar worden getoond', 'tempel-settings'), __('WP_DEBUG_DISPLAY staat aan.', 'tempel-settings'), __('Schakel publieke foutweergave uit en schrijf fouten alleen naar een niet-openbaar logbestand.', 'tempel-settings'));

        if (!function_exists('get_plugin_updates')) require_once ABSPATH . 'wp-admin/includes/update.php';
        $updates = function_exists('get_plugin_updates') ? get_plugin_updates() : array();
        $counts['plugin_updates'] = count($updates);
        if ($counts['plugin_updates'] > 0) $findings[] = $this->site_finding('security', 'medium', __('Pluginupdates beschikbaar', 'tempel-settings'), sprintf(_n('%d plugin heeft een update beschikbaar.', '%d plugins hebben een update beschikbaar.', $counts['plugin_updates'], 'tempel-settings'), $counts['plugin_updates']), __('Maak eerst een recente back-up, controleer compatibiliteit en werk daarna in kleine, testbare stappen bij.', 'tempel-settings'), current_user_can('update_plugins') ? admin_url('plugins.php?plugin_status=upgrade') : '');

    }

    private function site_finding(string $area, string $priority, string $title, string $description, string $suggestion, string $url = ''): array
    {
        return array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'url' => $url, 'item' => __('Websitebreed', 'tempel-settings'));
    }

    private function finding_id(array $finding): string
    {
        $identity = implode('|', array(
            (string) ($finding['area'] ?? ''),
            (string) ($finding['title'] ?? ''),
            (string) ($finding['item'] ?? ''),
            (string) wp_parse_url((string) ($finding['url'] ?? ''), PHP_URL_PATH),
        ));
        return md5($identity);
    }

    private function hydrate_finding_states(array $findings, bool $reopen_resolved): array
    {
        $states = get_option(self::STATE_OPTION, array());
        if (!is_array($states)) $states = array();
        foreach ($findings as &$finding) {
            $finding['id'] = $this->finding_id($finding);
            $previous_state = (string) ($states[$finding['id']]['state'] ?? ($finding['state'] ?? 'open'));
            $finding['state'] = $reopen_resolved && $previous_state === 'resolved' ? 'open' : $previous_state;
            if (!in_array($finding['state'], array('open', 'resolved', 'ignored'), true)) $finding['state'] = 'open';
        }
        unset($finding);
        return $findings;
    }

    private function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
    }

    private function update(string $job_id, array $changes): void
    {
        $job = get_transient($this->key($job_id));
        if (is_array($job)) set_transient($this->key($job_id), array_merge($job, $changes), self::JOB_TTL);
    }

    private function key(string $job_id): string
    {
        return 'tempel_site_audit_' . sanitize_key($job_id);
    }
}
