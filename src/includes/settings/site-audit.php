<?php

namespace Tempel;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/** Runs a bounded technical and editorial audit of published website content. */
final class Site_Audit
{
    private const START_ROUTE = '/site-audit/start';
    private const STATUS_ROUTE = '/site-audit/status/(?P<job_id>[a-f0-9]{32})';
    private const LATEST_ROUTE = '/site-audit/latest';
    private const FINDING_ROUTE = '/site-audit/finding';
    private const RESULT_OPTION = 'tempel_site_audit_last_result';
    private const ACTIVE_SCAN_OPTION = 'tempel_site_audit_active_scan';
    private const MAX_SAVED_STATES = 1000;
    private const STATE_OPTION = 'tempel_site_audit_finding_states';
    private const JOB_HOOK = 'tempel_process_site_audit';
    private const JOB_TTL = 6 * HOUR_IN_SECONDS;
    private const MAX_POSTS = 100;
    private const MAX_LINK_CHECKS = 15;
    private const MAX_CONTENT_REVIEWS = 10;

    public function __construct(private AI_Assistant $assistant)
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

    public function start()
    {
        global $wpdb;
        $job_id = md5(wp_generate_uuid4() . '|' . microtime(true));
        $lease = $job_id . ':' . (time() + 15 * MINUTE_IN_SECONDS);
        $job = array('id' => $job_id, 'user_id' => get_current_user_id(), 'status' => 'queued', 'phase' => __('SEO-scan voorbereiden', 'tempel-settings'), 'progress' => 5, 'started_at' => time());
        set_transient($this->key($job_id), $job, self::JOB_TTL);

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $claimed = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::ACTIVE_SCAN_OPTION,
                $lease
            ));
            if ($claimed === 1) {
                $scheduled = wp_schedule_single_event(time(), self::JOB_HOOK, array($job_id), true);
                if ($scheduled === true) {
                    if (function_exists('spawn_cron')) spawn_cron(time());
                    return new WP_REST_Response(array('job_id' => $job_id), 202);
                }
                $this->release_scan($lease);
                break;
            }

            $active = $this->active_scan();
            if ($active === '') continue;
            [$active_id, $expires] = array_pad(explode(':', $active), 2, 0);
            if ((int) $expires > time()) {
                delete_transient($this->key($job_id));
                return new WP_REST_Response(array('job_id' => $active_id), 202);
            }
            $this->release_scan($active);
        }

        delete_transient($this->key($job_id));
        return new WP_Error('tempel_site_audit_schedule', __('De scan kon niet worden ingepland. Probeer het opnieuw.', 'tempel-settings'), array('status' => 503));
    }

    private function active_scan(): string
    {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::ACTIVE_SCAN_OPTION
        ));
    }

    private function release_scan(string $lease): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->options, array('option_name' => self::ACTIVE_SCAN_OPTION, 'option_value' => $lease));
    }

    public function can_read(WP_REST_Request $request): bool
    {
        return current_user_can('edit_pages');
    }

    public function status(WP_REST_Request $request)
    {
        $job_id = sanitize_key((string) $request->get_param('job_id'));
        $job = get_transient($this->key($job_id));
        if (is_array($job) && ($job['status'] ?? '') === 'queued' && time() - (int) ($job['started_at'] ?? time()) >= 8 && empty($job['restart_requested_at'])) {
            $job['restart_requested_at'] = time();
            $job['phase'] = __('Achtergrondtaak opnieuw starten', 'tempel-settings');
            set_transient($this->key($job_id), $job, self::JOB_TTL);
            if (wp_next_scheduled(self::JOB_HOOK, array($job_id)) === false) wp_schedule_single_event(time(), self::JOB_HOOK, array($job_id));
            if (function_exists('spawn_cron')) spawn_cron(time());
        }
        if (is_array($job)) unset($job['user_id']);
        return is_array($job) ? new WP_REST_Response($job) : new WP_Error('tempel_site_audit_missing', __('Deze scan bestaat niet meer.', 'tempel-settings'), array('status' => 404));
    }

    public function latest(): WP_REST_Response
    {
        $stored = get_option(self::RESULT_OPTION, array());
        if (is_array($stored) && isset($stored['result']['findings']) && is_array($stored['result']['findings'])) {
            $stored['result']['findings'] = $this->hydrate_finding_states($stored['result']['findings'], false, (int) ($stored['finished_at'] ?? 0));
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

        $stored = get_option(self::RESULT_OPTION, array());
        $findings = (array) ($stored['result']['findings'] ?? array());
        $known = in_array($finding_id, array_column($findings, 'id'), true);
        if (!$known) {
            return new WP_Error('tempel_site_audit_finding_missing', __('Dit verbeterpunt staat niet meer in de laatste scan.', 'tempel-settings'), array('status' => 404));
        }

        $states = get_option(self::STATE_OPTION, array());
        if (!is_array($states)) $states = array();
        unset($states[$finding_id]);
        $states[$finding_id] = array('state' => $state, 'updated_at' => time(), 'user_id' => get_current_user_id());
        update_option(self::STATE_OPTION, array_slice($states, -self::MAX_SAVED_STATES, null, true), false);

        return new WP_REST_Response(array('finding_id' => $finding_id, 'state' => $state));
    }

    public function process(string $job_id): void
    {
        $job = get_transient($this->key($job_id));
        if (!is_array($job) || ($job['status'] ?? '') !== 'queued') return;
        global $wpdb;
        $lease = $this->active_scan();
        if (!preg_match('/^' . preg_quote($job_id, '/') . ':(\d+)$/', $lease, $match) || (int) $match[1] <= time()) return;
        $running = $lease . ':running';
        $claimed = $wpdb->update(
            $wpdb->options,
            array('option_value' => $running),
            array('option_name' => self::ACTIVE_SCAN_OPTION, 'option_value' => $lease)
        );
        if ($claimed !== 1) return;
        $this->update($job_id, array('status' => 'running', 'phase' => __('Pagina’s en websitevelden verzamelen', 'tempel-settings'), 'progress' => 15));

        $previous_user = get_current_user_id();
        wp_set_current_user((int) ($job['user_id'] ?? 0));
        try {
            if (!current_user_can('edit_pages')) throw new \RuntimeException(__('Je hebt geen toestemming om deze scan uit te voeren.', 'tempel-settings'));
            $result = $this->scan($job_id);
            $this->update($job_id, array('status' => 'complete', 'phase' => __('SEO-scan afgerond', 'tempel-settings'), 'progress' => 100, 'result' => $result, 'finished_at' => time()));
            update_option(self::RESULT_OPTION, array('finished_at' => time(), 'result' => $result), false);
        } catch (\Throwable $error) {
            $this->update($job_id, array('status' => 'failed', 'phase' => __('SEO-scan mislukt', 'tempel-settings'), 'progress' => 100, 'error' => $error->getMessage()));
        } finally {
            wp_set_current_user($previous_user);
            $this->release_scan($running);
        }
    }

    private function scan(string $job_id): array
    {
        $post_types = array_keys(array_filter(Content_Inventory::post_types(), static fn(array $item, string $key): bool => (int) $item['count'] > 0 && Content_Inventory::selected('post_types', $key), ARRAY_FILTER_USE_BOTH));
        $ids = get_posts(array('post_type' => $post_types ?: array('page'), 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => self::MAX_POSTS, 'orderby' => 'modified', 'order' => 'DESC', 'fields' => 'ids', 'no_found_rows' => true));
        $seo_fields = $this->seo_fields();
        $findings = array();
        $links = array();
        $titles = array();
        $samples = array();
        $content_samples = array();
        $counts = array('posts' => count($ids), 'thin' => 0, 'missing_meta' => 0, 'short_meta' => 0, 'long_meta' => 0, 'short_seo_title' => 0, 'long_seo_title' => 0, 'missing_alt' => 0, 'missing_h1' => 0, 'broken_links' => 0, 'php_errors' => 0, 'plugin_updates' => 0, 'heading_jumps' => 0, 'unnamed_links' => 0, 'unsubstantiated_results' => 0, 'vague_language' => 0);
        $cta_destinations = array();
        $repeated_terms = array('impact' => 0, 'verhaal' => 0, 'ambitie' => 0, 'plezier' => 0);

        foreach ($ids as $index => $post_id) {
            $post = get_post((int) $post_id);
            if (!$post) continue;
            $html = (string) $post->post_content;
            $plain = trim(wp_strip_all_tags(strip_shortcodes($html)) . ' ' . Content_Inventory::acf_text_for_post((int) $post_id));
            if ($plain !== '' && is_post_type_viewable($post->post_type)
                && current_user_can('edit_post', $post->ID)
                && count($content_samples[$post->post_type] ?? array()) < self::MAX_CONTENT_REVIEWS) {
                $content_samples[$post->post_type][] = array(
                    'id' => (int) $post->ID,
                    'type' => $post->post_type,
                    'title' => $post->post_title,
                    'text' => wp_html_excerpt($plain, 1600),
                );
            }
            if ($this->length($plain) < 180) {
                $counts['thin']++;
                $this->finding($findings, 'content', 'medium', __('Dunne inhoud gevonden', 'tempel-settings'), $post, __('Deze pagina bevat minder dan 180 tekens bruikbare tekst.', 'tempel-settings'), __('Controleer eerst of deze pagina een zelfstandige zoekvraag moet beantwoorden. Zo ja: voeg een direct antwoord, werkwijze, bewijs, voorwaarden en een logische vervolgstap toe.', 'tempel-settings'), 'indication', __('Pagina-inhoud en geselecteerde ACF-velden', 'tempel-settings'), 'solution');
            }
            if (!preg_match('/<h1\b/i', $html)) {
                $counts['missing_h1']++;
                $this->finding($findings, 'content', 'low', __('Hoofdkop controleren', 'tempel-settings'), $post, __('In de bewerkbare inhoud van deze pagina is geen H1 gevonden; het thema kan deze wel tonen.', 'tempel-settings'), __('Controleer eerst de voorkant. Ontbreekt de kop daar ook, gebruik dan één unieke H1 die de hoofdvraag van deze pagina duidelijk maakt.', 'tempel-settings'), 'indication', __('Pagina-inhoud; thema-uitvoer is niet vastgesteld', 'tempel-settings'), 'heading');
            }
            $seo_meta = $this->seo_meta((int) $post_id);
            if ($seo_fields && $seo_meta['description'] === '') {
                $counts['missing_meta']++;
                $this->finding($findings, 'seo', 'high', __('Metabeschrijving ontbreekt', 'tempel-settings'), $post, __('Voor dit onderdeel is geen metabeschrijving ingevuld.', 'tempel-settings'), __('Schrijf een unieke samenvatting van ongeveer 120–155 tekens: beantwoord de zoekvraag, benoem het concrete voordeel en sluit passend af.', 'tempel-settings'), 'confirmed', $seo_meta['source'], 'meta_description', '');
            }
            $seo_title = $seo_meta['title'] !== '' ? $seo_meta['title'] : (string) $post->post_title;
            $title_length = $this->length(wp_strip_all_tags($seo_title));
            if ($title_length > 0 && $title_length < 25) {
                $counts['short_seo_title']++;
                $this->finding($findings, 'seo', 'medium', __('SEO-titel is erg kort', 'tempel-settings'), $post, sprintf(__('De gevonden SEO-titel bevat %d tekens.', 'tempel-settings'), $title_length), __('Controleer of de titel de belangrijkste zoekvraag en het specifieke paginaonderwerp duidelijk maakt. Voeg alleen merk of regio toe wanneer dat bezoekers helpt.', 'tempel-settings'), 'indication', $seo_meta['title'] !== '' ? $seo_meta['source'] : __('WordPress-paginatitel', 'tempel-settings'), 'seo_title', $seo_title);
            }
            if ($title_length > 65) {
                $counts['long_seo_title']++;
                $this->finding($findings, 'seo', 'medium', __('SEO-titel is waarschijnlijk te lang', 'tempel-settings'), $post, sprintf(__('De gevonden SEO-titel bevat %d tekens.', 'tempel-settings'), $title_length), __('Zet het onderscheidende onderwerp vooraan en schrap herhaling. Controleer het uiteindelijke zoekresultaat, omdat Google op pixelbreedte en relevantie afkapt.', 'tempel-settings'), 'indication', $seo_meta['title'] !== '' ? $seo_meta['source'] : __('WordPress-paginatitel', 'tempel-settings'), 'seo_title', $seo_title);
            }
            $description_length = $this->length(wp_strip_all_tags($seo_meta['description']));
            if ($description_length > 0 && $description_length < 70) {
                $counts['short_meta']++;
                $this->finding($findings, 'seo', 'low', __('Metabeschrijving is erg kort', 'tempel-settings'), $post, sprintf(__('De metabeschrijving bevat %d tekens.', 'tempel-settings'), $description_length), __('Benut de ruimte om de zoekvraag direct te beantwoorden, een concreet onderscheid te noemen en een passende vervolgstap te geven. Schrijf voor de klik, niet voor een groen bolletje.', 'tempel-settings'), 'indication', $seo_meta['source'], 'meta_description', $seo_meta['description']);
            }
            if ($description_length > 160) {
                $counts['long_meta']++;
                $this->finding($findings, 'seo', 'low', __('Metabeschrijving is waarschijnlijk te lang', 'tempel-settings'), $post, sprintf(__('De metabeschrijving bevat %d tekens.', 'tempel-settings'), $description_length), __('Zet het belangrijkste antwoord en voordeel vooraan. Kort overbodige toelichting in; Google kan de uiteindelijke snippet alsnog herschrijven.', 'tempel-settings'), 'indication', $seo_meta['source'], 'meta_description', $seo_meta['description']);
            }
            $missing_alt = $this->missing_alt_count($html, (int) $post_id);
            if ($missing_alt > 0) {
                $counts['missing_alt'] += $missing_alt;
                $this->finding($findings, 'accessibility', 'medium', __('Altteksten controleren', 'tempel-settings'), $post, sprintf(_n('%d afbeelding mist een alttekst.', '%d afbeeldingen missen een alttekst.', $missing_alt, 'tempel-settings'), $missing_alt), __('Beschrijf kort wat functioneel op iedere afbeelding te zien is. Laat de alttekst leeg als een afbeelding uitsluitend decoratief is.', 'tempel-settings'), 'indication', __('Afbeeldingen in deze pagina', 'tempel-settings'));
            }
            $title_key = strtolower(trim(wp_strip_all_tags($seo_title)));
            if ($title_key !== '') $titles[$title_key][] = $post;
            $heading_jumps = $this->heading_jump_count($html);
            if ($heading_jumps > 0) {
                $counts['heading_jumps'] += $heading_jumps;
                $this->finding($findings, 'accessibility', 'medium', __('Kopstructuur verspringt', 'tempel-settings'), $post, sprintf(_n('%d kop springt meer dan één niveau vooruit.', '%d koppen springen meer dan één niveau vooruit.', $heading_jumps, 'tempel-settings'), $heading_jumps), __('Maak de inhoud hiërarchisch: één H1 voor het paginaonderwerp, daarna H2 voor hoofdonderdelen en H3 voor onderdelen daarbinnen.', 'tempel-settings'), 'confirmed', __('Bewerkbare pagina-inhoud', 'tempel-settings'));
            }
            $unnamed_links = $this->unnamed_link_count($html);
            if ($unnamed_links > 0) {
                $counts['unnamed_links'] += $unnamed_links;
                $this->finding($findings, 'accessibility', 'high', __('Links zonder duidelijke naam', 'tempel-settings'), $post, sprintf(_n('%d link bevat geen leesbare tekst of afbeeldingsbeschrijving.', '%d links bevatten geen leesbare tekst of afbeeldingsbeschrijving.', $unnamed_links, 'tempel-settings'), $unnamed_links), __('Geef iedere link een beschrijvende tekst of een toegankelijk label dat het doel duidelijk maakt.', 'tempel-settings'), 'confirmed', __('Bewerkbare pagina-inhoud', 'tempel-settings'));
            }
            if ($this->has_unsubstantiated_result_claim($plain)) {
                $counts['unsubstantiated_results']++;
                $this->finding($findings, 'content', 'high', __('Resultaatclaim verdient context', 'tempel-settings'), $post, __('Deze pagina noemt een percentage zonder herkenbare meetperiode of vergelijking.', 'tempel-settings'), __('Voeg uitgangssituatie, meetperiode en meetmethode toe. Gebruik alleen controleerbare resultaten en plaats er waar mogelijk bewijs of een klantquote bij.', 'tempel-settings'), 'indication', __('Tekst van deze pagina', 'tempel-settings'), 'solution');
            }
            foreach ($repeated_terms as $term => $unused) $repeated_terms[$term] += $this->word_count($plain, $term);
            foreach ($this->cta_links($html) as $label => $destinations) foreach ($destinations as $destination) $cta_destinations[$label][$destination] = true;
            preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\']/i', $html, $matches);
            foreach ((array) ($matches[1] ?? array()) as $url) {
                $check_url = $this->checkable_url($url);
                if ($check_url !== '') $links[$check_url] = $post;
            }
            if ($index % 10 === 0) $this->update($job_id, array('phase' => __('Inhoud, SEO en afbeeldingen controleren', 'tempel-settings'), 'progress' => min(58, 20 + (int) (($index / max(1, count($ids))) * 38))));
        }

        foreach ($cta_destinations as $label => $destinations) {
            if (count($destinations) < 2) continue;
            $findings[] = $this->site_finding('conversion', 'high', __('Dezelfde knoptekst leidt naar verschillende plekken', 'tempel-settings'), sprintf(__('“%1$s” verwijst naar %2$d verschillende bestemmingen.', 'tempel-settings'), $label, count($destinations)), __('Kies per terugkerende actie één vaste bestemming en gebruik een concrete primaire knoptekst, bijvoorbeeld “Plan een kennismaking”.', 'tempel-settings'), '', 'confirmed', __('Interne links in website-inhoud', 'tempel-settings'));
        }

        arsort($repeated_terms);
        $repeated = array_filter($repeated_terms, static fn(int $count): bool => $count >= 6);
        if ($repeated) {
            $counts['vague_language'] = array_sum($repeated);
            $summary = implode(', ', array_map(static fn(string $term, int $count): string => $term . ' (' . $count . '×)', array_keys($repeated), array_values($repeated)));
            $findings[] = $this->site_finding('content', 'medium', __('Veel abstracte merktaal', 'tempel-settings'), sprintf(__('Deze woorden komen vaak terug: %s.', 'tempel-settings'), $summary), __('Vervang een deel door concrete diensten, opleveringen, voorbeelden, voorwaarden en aantoonbare voordelen. Behoud woorden die bewust bij het merk horen.', 'tempel-settings'), '', 'indication', __('Geselecteerde website-inhoud', 'tempel-settings'));
        }

        $this->scan_positioning_and_conversion($findings, $ids);

        foreach ($titles as $title => $posts) {
            if (count($posts) < 2) continue;
            foreach ($posts as $post) {
                $this->finding($findings, 'seo', 'medium', __('SEO-titel wordt ook elders gebruikt', 'tempel-settings'), $post, sprintf(__('De titel “%1$s” wordt op %2$d gepubliceerde onderdelen gebruikt.', 'tempel-settings'), $title, count($posts)), __('Maak de titel van dit onderdeel specifiek voor het onderwerp, paginatype of de doelgroep zodat bezoekers en zoekmachines het verschil direct begrijpen.', 'tempel-settings'), 'confirmed', __('SEO-titels van gepubliceerde onderdelen', 'tempel-settings'), 'seo_title', $title);
            }
        }

        $this->update($job_id, array('phase' => __('Interne links en HTTP-status controleren', 'tempel-settings'), 'progress' => 65));
        foreach (array_slice($links, 0, self::MAX_LINK_CHECKS, true) as $url => $post) {
            $response = wp_safe_remote_head($url, array('timeout' => 3, 'redirection' => 3, 'user-agent' => 'Tempel Studio Site Audit/' . TEMPEL_SETTINGS_VERSION));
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

        $this->update($job_id, array('phase' => __('Inhoud redactioneel toetsen aan SEO en DNA', 'tempel-settings'), 'progress' => 92));
        $review = $this->review_content($content_samples, $findings);

        $weights = array('high' => 3, 'medium' => 2, 'low' => 1);
        $seo_areas = array('seo' => 5, 'links' => 4, 'content' => 3, 'accessibility' => 2, 'positioning' => 2, 'performance' => 2, 'technical' => 2, 'conversion' => 1, 'security' => 0);
        usort($findings, static function (array $a, array $b) use ($weights, $seo_areas): int {
            $priority = ($weights[$b['priority']] ?? 0) <=> ($weights[$a['priority']] ?? 0);
            return $priority !== 0 ? $priority : (($seo_areas[$b['area']] ?? 0) <=> ($seo_areas[$a['area']] ?? 0));
        });
        $findings = $this->hydrate_finding_states($findings, true);
        $posts_total = max(1, count($ids));
        $links_total = max(1, min(count($links), self::MAX_LINK_CHECKS));
        $site_penalty = min(25, array_sum(array_map(static fn(array $item): int => $weights[$item['priority']] ?? 1, $findings)));
        $penalty = (int) round(min(25, ($counts['missing_meta'] / $posts_total) * 25) + min(15, ($counts['thin'] / $posts_total) * 15) + min(15, ($counts['missing_alt'] / $posts_total) * 10) + min(10, ($counts['missing_h1'] / $posts_total) * 10) + min(15, ($counts['broken_links'] / $links_total) * 15) + $site_penalty);
        return array('score' => max(0, 100 - $penalty), 'counts' => $counts, 'findings' => array_slice($findings, 0, 200), 'scanned_posts' => count($ids), 'checked_links' => min(count($links), self::MAX_LINK_CHECKS), 'limited' => count($ids) === self::MAX_POSTS, 'tokens_used' => $review['tokens_used'], 'reviewed_posts' => $review['reviewed_posts'], 'content_review_message' => $review['message'], 'coverage' => array(__('Zoekresultaatteksten', 'tempel-settings'), __('Content en zoekintentie', 'tempel-settings'), __('Koppen en interne links', 'tempel-settings'), __('Indexeerbaarheid en technische SEO', 'tempel-settings')), 'console_note' => __('Niet gemeten: actuele zoekposities, vertoningen, doorklikratio, Core Web Vitals en organische conversies. Koppel hiervoor later Search Console en Analytics. Bevindingen over lengte en intentie blijven een deskundige aanwijzing, geen garantie op ranking.', 'tempel-settings'));
    }

    private function review_content(array $by_type, array &$findings): array
    {
        $result = array('tokens_used' => 0, 'reviewed_posts' => 0, 'message' => '');
        $samples = array();
        for ($index = 0; $index < self::MAX_CONTENT_REVIEWS; $index++) {
            foreach ($by_type as $items) {
                if (isset($items[$index])) $samples[$items[$index]['id']] = $items[$index];
                if (count($samples) === self::MAX_CONTENT_REVIEWS) break 2;
            }
        }
        if (!$samples) return $result;

        $review = $this->assistant->review_site_content(array_values($samples));
        if (is_wp_error($review)) {
            $result['message'] = __('Redactionele beoordeling overgeslagen', 'tempel-settings');
            return $result;
        }
        $result['tokens_used'] = $review['tokens_used'];
        if ($review['findings'] === null) {
            $result['message'] = __('Redactionele beoordeling gaf geen bruikbaar resultaat', 'tempel-settings');
            return $result;
        }
        $result['reviewed_posts'] = count($samples);
        $categories = array(
            'intent' => __('Zoekvraag duidelijker beantwoorden', 'tempel-settings'),
            'dna' => __('Inhoud beter laten aansluiten op het bedrijfs-DNA', 'tempel-settings'),
            'clarity' => __('Inhoud concreter maken', 'tempel-settings'),
            'evidence' => __('Uitspraken beter onderbouwen', 'tempel-settings'),
            'next_step' => __('Vervolgstap verduidelijken', 'tempel-settings'),
        );
        foreach (array_slice($review['findings'], 0, self::MAX_CONTENT_REVIEWS) as $item) {
            if (!is_array($item) || !is_numeric($item['id'] ?? null)) continue;
            $id = (int) $item['id'];
            $category = $item['category'] ?? '';
            if (!isset($samples[$id]) || !is_string($category) || !isset($categories[$category])) continue;

            $description = is_string($item['description'] ?? null) ? wp_html_excerpt(sanitize_text_field($item['description']), 360) : '';
            $suggestion = is_string($item['suggestion'] ?? null) ? wp_html_excerpt(sanitize_text_field($item['suggestion']), 480) : '';
            $post = get_post($id);
            if (!$post instanceof \WP_Post || $post->post_status !== 'publish' || $post->post_password !== '' || $description === '' || $suggestion === '') continue;

            $this->finding($findings, 'content', 'medium', $categories[$category], $post, $description, $suggestion, 'indication', __('Redactionele beoordeling', 'tempel-settings'), 'solution');
            unset($samples[$id]);
        }
        return $result;
    }

    private function finding(array &$findings, string $area, string $priority, string $title, \WP_Post $post, string $description, string $suggestion = '', string $certainty = 'confirmed', string $source = '', string $action = '', ?string $current_value = null): void
    {
        $type = get_post_type_object($post->post_type);
        $finding = array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'item' => $post->post_title ?: __('(Zonder titel)', 'tempel-settings'), 'item_type' => $type && isset($type->labels->singular_name) ? $type->labels->singular_name : $post->post_type, 'post_id' => (int) $post->ID, 'url' => get_edit_post_link($post->ID, 'raw') ?: '', 'certainty' => $certainty, 'source' => $source ?: __('Website-inhoud', 'tempel-settings'), 'action' => $action);
        if ($current_value !== null) $finding['current_value'] = sanitize_text_field($current_value);
        $findings[] = $finding;
    }

    private function aggregate_finding(array &$findings, string $area, string $priority, string $title, string $description, string $suggestion, ?\WP_Post $sample, string $certainty = 'confirmed', string $source = ''): void
    {
        $findings[] = array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'item' => __('Websitebreed', 'tempel-settings'), 'url' => $sample ? (get_edit_post_link($sample->ID, 'raw') ?: '') : '', 'certainty' => $certainty, 'source' => $source ?: __('Website-inhoud', 'tempel-settings'));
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

    private function seo_meta(int $post_id): array
    {
        $profiles = array(
            'yoast' => array('title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc'),
            'rank_math' => array('title' => 'rank_math_title', 'description' => 'rank_math_description'),
            'seopress' => array('title' => '_seopress_titles_title', 'description' => '_seopress_titles_desc'),
        );
        foreach (Content_Inventory::seo_sources() as $key => $source) {
            if (empty($source['detected']) || !Content_Inventory::selected('seo', $key) || !isset($profiles[$key])) continue;
            return array(
                'title' => trim((string) get_post_meta($post_id, $profiles[$key]['title'], true)),
                'description' => trim((string) get_post_meta($post_id, $profiles[$key]['description'], true)),
                'source' => sanitize_text_field((string) ($source['label'] ?? __('SEO-plugin', 'tempel-settings'))),
            );
        }
        return array('title' => '', 'description' => '', 'source' => __('SEO-plugin', 'tempel-settings'));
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

    private function heading_jump_count(string $html): int
    {
        preg_match_all('/<h([1-6])\b/i', $html, $matches);
        $levels = array_map('intval', (array) ($matches[1] ?? array()));
        $jumps = 0;
        for ($index = 1; $index < count($levels); $index++) if ($levels[$index] > $levels[$index - 1] + 1) $jumps++;
        return $jumps;
    }

    private function unnamed_link_count(string $html): int
    {
        preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER);
        $missing = 0;
        foreach ($matches as $match) {
            $attributes = (string) ($match[1] ?? '');
            $body = (string) ($match[2] ?? '');
            $labelled = preg_match('/\b(aria-label|title)\s*=\s*["\'][^"\']+["\']/i', $attributes);
            $image_alt = preg_match('/<img\b[^>]*\balt\s*=\s*["\'][^"\']+["\']/i', $body);
            if (trim(wp_strip_all_tags($body)) === '' && !$labelled && !$image_alt) $missing++;
        }
        return $missing;
    }

    private function has_unsubstantiated_result_claim(string $plain): bool
    {
        if (!preg_match('/\b\d{1,4}\s*%/u', $plain)) return false;
        return !preg_match('/\b(periode|maand|jaar|week|vergeleken|ten opzichte|nulmeting|uitgangssituatie|gemeten|meting|analytics)\b/iu', $plain);
    }

    private function word_count(string $plain, string $word): int
    {
        return preg_match_all('/\b' . preg_quote($word, '/') . '\w*\b/iu', $plain) ?: 0;
    }

    private function cta_links(string $html): array
    {
        preg_match_all('/<a\b[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $html, $matches, PREG_SET_ORDER);
        $result = array();
        foreach ($matches as $match) {
            $label = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) ($match[2] ?? ''))));
            if ($label === '' || $this->length($label) > 45 || !preg_match('/(contact|kennismak|afspraak|offerte|let.?s talk|start|aanvrag)/iu', $label)) continue;
            $destination = $this->checkable_url((string) ($match[1] ?? ''));
            if ($destination !== '') $result[$label][] = untrailingslashit($destination);
        }
        return $result;
    }

    private function scan_positioning_and_conversion(array &$findings, array $ids): void
    {
        $front_id = (int) get_option('page_on_front');
        $front = $front_id ? get_post($front_id) : null;
        if ($front instanceof \WP_Post) {
            $plain = trim(wp_strip_all_tags(strip_shortcodes((string) $front->post_content)) . ' ' . Content_Inventory::acf_text_for_post($front_id));
            $opening = $this->length($plain) > 600 ? substr($plain, 0, 600) : $plain;
            $has_offer = preg_match('/\b(we helpen|wij helpen|specialist|strategie|branding|design|website|ontwikkeling|development|content|campagne|dienst)\b/iu', $opening);
            $has_audience = preg_match('/\b(voor ondernemers|voor bedrijven|voor organisaties|mkb|zzp|teams|merken|doelgroep)\b/iu', $opening);
            if (!$has_offer || !$has_audience) $this->finding($findings, 'positioning', 'high', __('Opening maakt aanbod of doelgroep niet direct concreet', 'tempel-settings'), $front, __('In het eerste tekstdeel kon de scan niet duidelijk zowel het aanbod als de beoogde klant herkennen.', 'tempel-settings'), __('Zet direct onder de hoofdkop in één of twee zinnen wat jullie doen, voor wie en welk concreet voordeel dat oplevert. Voeg daarna één duidelijke primaire vervolgstap toe.', 'tempel-settings'), 'hypothesis', __('Homepage-inhoud en ACF-velden', 'tempel-settings'));
            if (!preg_match('/\b(contact|kennismak|afspraak|offerte|aanvrag|bel ons|mail ons)\b/iu', $opening)) $this->finding($findings, 'conversion', 'high', __('Geen duidelijke vervolgstap in de opening herkend', 'tempel-settings'), $front, __('In het eerste tekstdeel van de homepage is geen concrete contact- of kennismakingsactie gevonden.', 'tempel-settings'), __('Plaats onder de kernboodschap een zichtbare primaire knop met een specifieke actie, bijvoorbeeld “Plan een kennismaking”. Controleer dit apart op mobiel.', 'tempel-settings'), 'indication', __('Homepage-inhoud en ACF-velden', 'tempel-settings'));
        }

        foreach ($ids as $post_id) {
            $post = get_post((int) $post_id);
            if (!$post || !preg_match('/contact|kennismak|offerte/iu', (string) $post->post_title)) continue;
            $plain = trim(wp_strip_all_tags(strip_shortcodes((string) $post->post_content)) . ' ' . Content_Inventory::acf_text_for_post((int) $post_id));
            if (!preg_match('/\b(binnen|reactie|reageren|antwoord|werkdag|uur|dagen)\b/iu', $plain)) $this->finding($findings, 'conversion', 'medium', __('Contactpagina vertelt niet wat er na verzending gebeurt', 'tempel-settings'), $post, __('De scan herkent geen reactietermijn of uitleg van de vervolgstap.', 'tempel-settings'), __('Leg kort uit wie reageert, via welk kanaal en binnen welke haalbare termijn. Noem alleen een termijn die in de praktijk wordt waargemaakt.', 'tempel-settings'), 'indication', __('Contactpagina en ACF-velden', 'tempel-settings'));
            break;
        }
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
        $response = wp_safe_remote_get(home_url('/'), array('timeout' => 8, 'redirection' => 3, 'user-agent' => 'Tempel Studio Site Audit/' . TEMPEL_SETTINGS_VERSION));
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
        if (!function_exists('get_plugin_updates')) require_once ABSPATH . 'wp-admin/includes/update.php';
        $updates = function_exists('get_plugin_updates') ? get_plugin_updates() : array();
        $counts['plugin_updates'] = count($updates);
        if ($counts['plugin_updates'] > 0) $findings[] = $this->site_finding('security', 'medium', __('Pluginupdates beschikbaar', 'tempel-settings'), sprintf(_n('%d plugin heeft een update beschikbaar.', '%d plugins hebben een update beschikbaar.', $counts['plugin_updates'], 'tempel-settings'), $counts['plugin_updates']), __('Maak eerst een recente back-up, controleer compatibiliteit en werk daarna in kleine, testbare stappen bij.', 'tempel-settings'), current_user_can('update_plugins') ? admin_url('plugins.php?plugin_status=upgrade') : '');

    }

    private function site_finding(string $area, string $priority, string $title, string $description, string $suggestion, string $url = '', string $certainty = 'confirmed', string $source = ''): array
    {
        return array('area' => $area, 'priority' => $priority, 'title' => $title, 'description' => $description, 'suggestion' => $suggestion, 'url' => $url, 'item' => __('Websitebreed', 'tempel-settings'), 'certainty' => $certainty, 'source' => $source ?: __('WordPress en websiteconfiguratie', 'tempel-settings'));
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

    private function hydrate_finding_states(array $findings, bool $reopen_resolved, int $finished_at = 0): array
    {
        $states = get_option(self::STATE_OPTION, array());
        if (!is_array($states)) $states = array();
        foreach ($findings as &$finding) {
            $finding['id'] = $this->finding_id($finding);
            if (!empty($finding['post_id'])) {
                $post = get_post((int) $finding['post_id']);
                $finding['view_url'] = $post instanceof \WP_Post && $post->post_status === 'publish' && $post->post_password === '' ? (get_permalink($post) ?: '') : '';
            }
            $previous_state = (string) ($states[$finding['id']]['state'] ?? ($finding['state'] ?? 'open'));
            $outdated_resolution = $previous_state === 'resolved' && ($reopen_resolved || (int) ($states[$finding['id']]['updated_at'] ?? 0) < $finished_at);
            $finding['state'] = $outdated_resolution ? 'open' : $previous_state;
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
