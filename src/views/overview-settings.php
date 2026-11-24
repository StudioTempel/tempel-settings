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
                        <div><h2><?php esc_html_e('Basis op orde', 'tempel-settings'); ?></h2><p><?php esc_html_e('Een praktische momentopname van inhoud, vindbaarheid, DNA en techniek. Geen zoekmachinebelofte.', 'tempel-settings'); ?></p></div>
                    </article>
                    <div class="tempel-insight-pillars">
                        <?php $this->score_row(__('Inhoud', 'tempel-settings'), (int) $audit['scores']['content']); ?>
                        <?php $this->score_row(__('Vindbaarheid', 'tempel-settings'), (int) $audit['scores']['findability']); ?>
                        <?php $this->score_row(__('Bedrijfs-DNA', 'tempel-settings'), (int) $audit['scores']['dna']); ?>
                        <?php $this->score_row(__('Techniek & veiligheid', 'tempel-settings'), (int) $audit['scores']['technology']); ?>
                    </div>
                </section>

                <div class="tempel-insight-layout">
                    <section class="tempel-insight-actions">
                        <header><div><span class="tempel-content-home__number"><?php esc_html_e('Prioriteiten', 'tempel-settings'); ?></span><h2><?php esc_html_e('Waar kun je nu verbeteren?', 'tempel-settings'); ?></h2><p><?php esc_html_e('Templeton zet controleerbare signalen op volgorde. Jij bepaalt wat er verandert.', 'tempel-settings'); ?></p></div><span class="tempel-insight-count"><?php echo esc_html((string) count($audit['opportunities'])); ?></span></header>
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
                    </section>

                    <aside class="tempel-insight-context">
                        <section class="tempel-ui-card"><span class="tempel-content-home__number"><?php esc_html_e('Context', 'tempel-settings'); ?></span><h2><?php esc_html_e('Wat Templeton nu kent', 'tempel-settings'); ?></h2><dl><div><dt><?php esc_html_e('Content', 'tempel-settings'); ?></dt><dd><?php echo esc_html((string) $audit['counts']['content']); ?> <?php esc_html_e('recente onderdelen bekeken', 'tempel-settings'); ?></dd></div><div><dt><?php esc_html_e('DNA', 'tempel-settings'); ?></dt><dd><?php echo esc_html(sprintf(__('%1$d/%2$d ingevuld, %3$d gecontroleerd', 'tempel-settings'), $dna_filled, count($dna_fields), $dna_reviewed)); ?></dd></div><div><dt><?php esc_html_e('Velden', 'tempel-settings'); ?></dt><dd><?php echo esc_html(sprintf(__('%1$d ACF-velden en %2$d SEO-bronnen', 'tempel-settings'), count($selected_acf), count($selected_seo))); ?></dd></div></dl><?php if ($audit['limited']) : ?><p class="tempel-ui-field__help"><?php esc_html_e('De snelle momentopname gebruikt maximaal 100 recent gewijzigde onderdelen.', 'tempel-settings'); ?></p><?php endif; ?></section>
                        <a class="tempel-insight-primary-action" href="<?php echo esc_url(admin_url('admin.php?page=tempel-optimization-settings')); ?>"><span><strong><?php esc_html_e('Eén pagina grondig bekijken', 'tempel-settings'); ?></strong><small><?php esc_html_e('Maak een verbeterplan met inhoud, SEO-data en DNA.', 'tempel-settings'); ?></small></span><span aria-hidden="true">→</span></a>
                    </aside>
                </div>

                <header class="tempel-content-home__section-heading"><div><span class="tempel-content-home__number"><?php esc_html_e('Basis', 'tempel-settings'); ?></span><h2><?php esc_html_e('Templeton instellen en gebruiken', 'tempel-settings'); ?></h2></div></header>
                <section class="tempel-content-home" aria-label="<?php esc_attr_e('Templeton onderdelen', 'tempel-settings'); ?>">
                    <?php $this->tool_card('01', __('Contentinventaris', 'tempel-settings'), __('Bepaal welke openbare pagina’s, ACF-velden en SEO-data Templeton als betrouwbare context mag gebruiken.', 'tempel-settings'), sprintf(__('%1$d gepubliceerde onderdelen · %2$d ACF-velden · %3$d SEO-bronnen', 'tempel-settings'), $published_items, count($selected_acf), count($selected_seo)), __('Bronnen beheren', 'tempel-settings'), admin_url('admin.php?page=tempel-content-inventory')); ?>
                    <?php $this->tool_card('02', __('Bedrijfs-DNA', 'tempel-settings'), __('Leg doelgroep, positionering, onderscheid, toon en visuele richting vast voor iedere AI-opdracht.', 'tempel-settings'), sprintf(__('%1$d van %2$d ingevuld · %3$d door een mens gecontroleerd', 'tempel-settings'), $dna_filled, count($dna_fields), $dna_reviewed), __('DNA bekijken', 'tempel-settings'), admin_url('admin.php?page=tempel-dna-settings')); ?>
                    <?php $this->tool_card('03', __('Optimalisatie', 'tempel-settings'), __('Scan een bestaande pagina en ontvang een controleerbaar verbeterplan zonder de inhoud automatisch te overschrijven.', 'tempel-settings'), $dna_filled > 0 && ($published_items > 0 || $selected_acf) ? __('Klaar om pagina’s te analyseren', 'tempel-settings') : __('Stel eerst bronnen en DNA in', 'tempel-settings'), __('Pagina optimaliseren', 'tempel-settings'), admin_url('admin.php?page=tempel-optimization-settings')); ?>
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

    private function area_label(string $area): string
    {
        return array('content' => __('Inhoud', 'tempel-settings'), 'findability' => __('Vindbaarheid', 'tempel-settings'), 'dna' => __('Bedrijfs-DNA', 'tempel-settings'), 'technology' => __('Techniek & veiligheid', 'tempel-settings'))[$area] ?? __('Aandachtspunt', 'tempel-settings');
    }
}
