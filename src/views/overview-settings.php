<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/abstract/page.php';
require_once TEMPEL_SETTINGS_DIR . 'src/views/partials/settings-navigation.php';

final class Overview_Settings extends Page
{
    public function render(): void
    {
        $post_types = Content_Inventory::post_types();
        $acf_fields = Content_Inventory::acf_fields();
        $seo_sources = Content_Inventory::seo_sources();
        $dna = AI_DNA::settings();
        $dna_fields = AI_DNA::fields();

        $selected_post_types = array_filter($post_types, static fn(array $item, string $key): bool => (int) $item['count'] > 0 && Content_Inventory::selected('post_types', $key), ARRAY_FILTER_USE_BOTH);
        $selected_acf = array_filter($acf_fields, static fn(array $item, string $key): bool => !empty($item['supported']) && Content_Inventory::selected('acf_fields', $key), ARRAY_FILTER_USE_BOTH);
        $selected_seo = array_filter($seo_sources, static fn(array $item, string $key): bool => !empty($item['detected']) && Content_Inventory::selected('seo', $key), ARRAY_FILTER_USE_BOTH);
        $published_items = array_sum(array_map(static fn(array $item): int => (int) $item['count'], $selected_post_types));
        $dna_keys = array_keys($dna_fields);
        $dna_filled = count(array_filter($dna_keys, static fn(string $key): bool => trim((string) ($dna[$key] ?? '')) !== ''));
        $dna_reviewed = count(array_filter($dna_keys, static fn(string $key): bool => trim((string) ($dna[$key] ?? '')) !== '' && !empty($dna[AI_DNA::reviewed_key($key)])));
        $audit = Dashboard_Audit::snapshot();
        ?>
        <div class="tmpl_settings__wrap"><div class="tmpl_settings__page" id="tempel-overview-settings"><div class="tmpl_settings__inner">
            <?php settings_navigation(); ?>
            <main class="settings__body"><div class="body__inner tempel-ui-page">
                <header class="tempel-ui-page-header tempel-content-home__header"><div>
                    <span class="tempel-dna-engine"><?php echo esc_html('Templeton Engine ' . Templeton_Guidelines::ENGINE_VERSION); ?></span>
                    <h1><?php esc_html_e('Templeton', 'tempel-settings'); ?></h1>
                    <p><?php esc_html_e('Zie wat sterk staat, waar iets ontbreekt en welke verbetering nu de meeste aandacht verdient.', 'tempel-settings'); ?></p>
                </div></header>

                <section class="tempel-insight-overview">
                    <article class="tempel-insight-score">
                        <div class="tempel-insight-score__value"><strong><?php echo esc_html((string) $audit['score']); ?></strong><span>/ 100</span></div>
                        <div><h2><?php esc_html_e('Basis op orde', 'tempel-settings'); ?></h2><p><?php esc_html_e('Een praktische momentopname van inhoud, vindbaarheid en bedrijfs-DNA. Geen zoekmachinebelofte.', 'tempel-settings'); ?></p></div>
                    </article>
                    <div class="tempel-insight-pillars">
                        <?php $this->score_row(__('Inhoud', 'tempel-settings'), (int) $audit['scores']['content']); ?>
                        <?php $this->score_row(__('Vindbaarheid', 'tempel-settings'), (int) $audit['scores']['findability']); ?>
                        <?php $this->score_row(__('Bedrijfs-DNA', 'tempel-settings'), (int) $audit['scores']['dna']); ?>
                    </div>
                </section>

                <div class="tempel-insight-layout">
                    <section class="tempel-insight-actions">
                        <header><div><span class="tempel-content-home__number"><?php esc_html_e('Prioriteiten', 'tempel-settings'); ?></span><h2><?php esc_html_e('Waar kun je nu verbeteren?', 'tempel-settings'); ?></h2><p><?php esc_html_e('Templeton combineert de vaste controles met de laatste websitescan. Jij bepaalt wat er verandert.', 'tempel-settings'); ?></p></div><span id="tempel-insight-count" class="tempel-insight-count" data-static-count="<?php echo esc_attr((string) count($audit['opportunities'])); ?>"><?php echo esc_html((string) count($audit['opportunities'])); ?></span></header>
                        <div class="tempel-insight-action-list">
                            <?php if (!$audit['opportunities']) : ?><div class="tempel-ui-notice tempel-ui-notice--success"><strong><?php esc_html_e('Geen directe aandachtspunten gevonden', 'tempel-settings'); ?></strong><p><?php esc_html_e('Gebruik Optimalisatie voor een inhoudelijke controle van een specifieke pagina.', 'tempel-settings'); ?></p></div><?php endif; ?>
                            <?php foreach ($audit['opportunities'] as $opportunity) : ?>
                                <article class="tempel-insight-action tempel-insight-action--<?php echo esc_attr($opportunity['area']); ?>">
                                    <span class="tempel-insight-action__marker" aria-hidden="true"></span>
                                    <div><span class="tempel-insight-action__area"><?php echo esc_html($this->area_label($opportunity['area'])); ?></span><h3><?php echo esc_html($opportunity['title']); ?></h3><p><?php echo esc_html($opportunity['description']); ?></p></div>
                                    <?php if ($opportunity['url'] !== '') : ?><a href="<?php echo esc_url($opportunity['url']); ?>"><?php echo esc_html($opportunity['action']); ?> <span aria-hidden="true">→</span></a><?php else : ?><span class="tempel-insight-action__admin"><?php esc_html_e('Beheerder nodig', 'tempel-settings'); ?></span><?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                        <section id="tempel-site-audit-result" class="tempel-site-audit-result tempel-insight-scan-results" hidden>
                            <header><div class="tempel-site-audit-score"><strong id="tempel-site-audit-score">0</strong><span>/ 100</span></div><div><h3><?php esc_html_e('Uit de laatste websitescan', 'tempel-settings'); ?></h3><p id="tempel-site-audit-summary"></p></div></header>
                            <div id="tempel-site-audit-findings" class="tempel-site-audit-findings"></div>
                            <p id="tempel-site-audit-console-note" class="tempel-ui-field__help"></p>
                        </section>
                    </section>

                    <aside class="tempel-insight-context">
                        <section class="tempel-ui-card"><span class="tempel-content-home__number"><?php esc_html_e('Context', 'tempel-settings'); ?></span><h2><?php esc_html_e('Wat Templeton nu kent', 'tempel-settings'); ?></h2><dl><div><dt><?php esc_html_e('Content', 'tempel-settings'); ?></dt><dd><?php echo esc_html((string) $audit['counts']['content']); ?> <?php esc_html_e('recente onderdelen bekeken', 'tempel-settings'); ?></dd></div><div><dt><?php esc_html_e('DNA', 'tempel-settings'); ?></dt><dd><?php echo esc_html(sprintf(__('%1$d/%2$d ingevuld, %3$d gecontroleerd', 'tempel-settings'), $dna_filled, count($dna_fields), $dna_reviewed)); ?></dd></div><div><dt><?php esc_html_e('Velden', 'tempel-settings'); ?></dt><dd><?php echo esc_html(sprintf(__('%1$d ACF-velden en %2$d SEO-bronnen', 'tempel-settings'), count($selected_acf), count($selected_seo))); ?></dd></div></dl><?php if ($audit['limited']) : ?><p class="tempel-ui-field__help"><?php esc_html_e('De snelle momentopname gebruikt maximaal 100 recent gewijzigde onderdelen.', 'tempel-settings'); ?></p><?php endif; ?></section>
                        <a class="tempel-insight-primary-action" href="#tempel-page-scan"><span><strong><?php esc_html_e('Eén pagina grondig bekijken', 'tempel-settings'); ?></strong><small><?php esc_html_e('Maak een verbeterplan met inhoud, SEO-data en DNA.', 'tempel-settings'); ?></small></span><span aria-hidden="true">→</span></a>
                    </aside>
                </div>

                <?php $this->site_scan(); ?>
                <?php $this->page_scan(); ?>

                <header class="tempel-content-home__section-heading"><div><span class="tempel-content-home__number"><?php esc_html_e('Basis', 'tempel-settings'); ?></span><h2><?php esc_html_e('Templeton instellen en gebruiken', 'tempel-settings'); ?></h2></div></header>
                <section class="tempel-content-home" aria-label="<?php esc_attr_e('Templeton onderdelen', 'tempel-settings'); ?>">
                    <?php $this->tool_card('01', __('Inhoud website', 'tempel-settings'), __('Bepaal welke openbare pagina’s, ACF-velden en SEO-data Templeton als betrouwbare context mag gebruiken.', 'tempel-settings'), sprintf(__('%1$d gepubliceerde onderdelen · %2$d ACF-velden · %3$d SEO-bronnen', 'tempel-settings'), $published_items, count($selected_acf), count($selected_seo)), __('Bronnen beheren', 'tempel-settings'), admin_url('admin.php?page=tempel-content-inventory')); ?>
                    <?php $this->tool_card('02', __('Bedrijfs-DNA', 'tempel-settings'), __('Leg doelgroep, positionering, onderscheid, toon en visuele richting vast voor iedere AI-opdracht.', 'tempel-settings'), sprintf(__('%1$d van %2$d ingevuld · %3$d door een mens gecontroleerd', 'tempel-settings'), $dna_filled, count($dna_fields), $dna_reviewed), __('DNA bekijken', 'tempel-settings'), admin_url('admin.php?page=tempel-dna-settings')); ?>
                </section>
            </div></main>
        </div></div></div>
        <?php
    }

    private function tool_card(string $number, string $title, string $description, string $status, string $action, string $url): void
    {
        ?>
        <article class="tempel-ui-card tempel-content-home__card">
            <span class="tempel-content-home__number"><?php echo esc_html($number); ?></span>
            <div><h2><?php echo esc_html($title); ?></h2><p><?php echo esc_html($description); ?></p></div>
            <div class="tempel-content-home__footer"><span><?php echo esc_html($status); ?></span><a class="button button-secondary" href="<?php echo esc_url($url); ?>"><?php echo esc_html($action); ?></a></div>
        </article>
        <?php
    }

    private function score_row(string $label, int $score): void
    {
        $tone = $score >= 75 ? 'good' : ($score >= 50 ? 'medium' : 'low');
        ?><div class="tempel-insight-pillar tempel-insight-pillar--<?php echo esc_attr($tone); ?>"><div><strong><?php echo esc_html($label); ?></strong><span><?php echo esc_html((string) $score); ?>/100</span></div><progress max="100" value="<?php echo esc_attr((string) $score); ?>"></progress></div><?php
    }

    private function page_scan(): void
    {
        $pages = get_posts(array('post_type' => 'page', 'post_status' => array('publish', 'draft', 'pending', 'private'), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC'));
        ?>
        <section class="tempel-overview-scan" id="tempel-page-scan">
            <header class="tempel-content-home__section-heading"><div><span class="tempel-content-home__number"><?php esc_html_e('Verdieping', 'tempel-settings'); ?></span><h2><?php esc_html_e('Bekijk één pagina grondig', 'tempel-settings'); ?></h2><p><?php esc_html_e('Ontvang een controleerbaar verbeterplan op basis van inhoud, SEO-data en bedrijfs-DNA.', 'tempel-settings'); ?></p></div></header>
            <section class="tempel-ui-card tempel-optimization-start">
                <div class="tempel-ui-field"><label for="tempel-optimization-page"><?php esc_html_e('Pagina', 'tempel-settings'); ?></label><select id="tempel-optimization-page"><option value=""><?php esc_html_e('Kies een pagina', 'tempel-settings'); ?></option><?php foreach ($pages as $page) : if (!current_user_can('edit_post', $page->ID)) continue; $status = get_post_status_object($page->post_status); ?><option value="<?php echo esc_attr((string) $page->ID); ?>"><?php echo esc_html($page->post_title !== '' ? $page->post_title : __('(Zonder titel)', 'tempel-settings')); ?><?php echo $page->post_status !== 'publish' && $status ? esc_html(' — ' . $status->label) : ''; ?></option><?php endforeach; ?></select></div>
                <div class="tempel-ui-field"><label for="tempel-optimization-focus"><?php esc_html_e('Extra aandachtspunt', 'tempel-settings'); ?></label><textarea id="tempel-optimization-focus" rows="2" placeholder="<?php esc_attr_e('Optioneel, bijvoorbeeld: richt de pagina sterker op zakelijke beslissers.', 'tempel-settings'); ?>"></textarea></div>
                <div><button type="button" class="button button-primary" id="tempel-optimization-start"><?php esc_html_e('Pagina scannen', 'tempel-settings'); ?></button></div><p id="tempel-optimization-message" class="tempel-ui-field__help" aria-live="polite"></p>
                <div id="tempel-optimization-progress" class="tempel-ui-progress" hidden><div class="tempel-ui-progress__header"><strong id="tempel-optimization-phase"><?php esc_html_e('Scan voorbereiden', 'tempel-settings'); ?></strong><span id="tempel-optimization-percent">5%</span></div><progress max="100" value="5"></progress><p><?php esc_html_e('De pagina, ACF-velden, SEO-data en het bedrijfs-DNA worden gecontroleerd.', 'tempel-settings'); ?></p></div>
            </section>
            <section id="tempel-optimization-result" class="tempel-optimization-result" hidden><header class="tempel-optimization-result__header"><div><h2 id="tempel-optimization-title"><?php esc_html_e('Verbeterplan', 'tempel-settings'); ?></h2><p id="tempel-optimization-verdict"></p></div><a id="tempel-optimization-edit" class="button button-secondary" href="#" hidden><?php esc_html_e('Pagina bewerken', 'tempel-settings'); ?></a></header><div class="tempel-optimization-grid"><article class="tempel-ui-card"><h3><?php esc_html_e('Sterke punten', 'tempel-settings'); ?></h3><ul id="tempel-optimization-strengths"></ul></article><article class="tempel-ui-card"><h3><?php esc_html_e('Belangrijkste knelpunten', 'tempel-settings'); ?></h3><div id="tempel-optimization-issues" class="tempel-optimization-list"></div></article></div><article class="tempel-ui-card"><h3><?php esc_html_e('Concrete verbeteringen', 'tempel-settings'); ?></h3><div id="tempel-optimization-recommendations" class="tempel-optimization-list"></div></article><article class="tempel-ui-card"><h3><?php esc_html_e('Voorstellen per onderdeel', 'tempel-settings'); ?></h3><div id="tempel-optimization-rewrites" class="tempel-optimization-list"></div></article><article class="tempel-ui-card tempel-optimization-seo"><h3><?php esc_html_e('SEO-voorstel', 'tempel-settings'); ?></h3><dl id="tempel-optimization-seo"></dl></article></section>
        </section>
        <?php
    }

    private function site_scan(): void
    {
        ?>
        <section class="tempel-site-audit" id="tempel-site-audit">
            <header class="tempel-content-home__section-heading"><div><span class="tempel-content-home__number"><?php esc_html_e('Websitebreed', 'tempel-settings'); ?></span><h2><?php esc_html_e('Scan de hele website', 'tempel-settings'); ?></h2><p><?php esc_html_e('Controleer begrensd inhoud, SEO, afbeeldingen, links, fouten, snelheid en veiligheid. De lokale scan gebruikt geen AI-tokens en wijzigt niets.', 'tempel-settings'); ?></p></div></header>
            <section class="tempel-ui-card tempel-site-audit-start">
                <div><strong><?php esc_html_e('Maximaal 100 recente onderdelen en 15 interne links', 'tempel-settings'); ?></strong><p><?php esc_html_e('Zo blijft de scan voorspelbaar en licht. Voor consolefouten en echte Core Web Vitals is later een browsercrawler via de Hub nodig.', 'tempel-settings'); ?></p></div>
                <button type="button" class="button button-primary" id="tempel-site-audit-start"><?php esc_html_e('Website scannen', 'tempel-settings'); ?></button>
                <p id="tempel-site-audit-message" class="tempel-ui-field__help" aria-live="polite"></p>
                <div id="tempel-site-audit-progress" class="tempel-ui-progress" hidden><div class="tempel-ui-progress__header"><strong id="tempel-site-audit-phase"><?php esc_html_e('Scan voorbereiden', 'tempel-settings'); ?></strong><span id="tempel-site-audit-percent">5%</span></div><progress max="100" value="5"></progress></div>
            </section>
        </section>
        <?php
    }

    private function area_label(string $area): string
    {
        return array('content' => __('Inhoud', 'tempel-settings'), 'findability' => __('Vindbaarheid', 'tempel-settings'), 'dna' => __('Bedrijfs-DNA', 'tempel-settings'))[$area] ?? __('Aandachtspunt', 'tempel-settings');
    }
}
