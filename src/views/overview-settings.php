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
        ?>
        <div class="tmpl_settings__wrap"><div class="tmpl_settings__page" id="tempel-overview-settings"><div class="tmpl_settings__inner">
            <?php settings_navigation(); ?>
            <main class="settings__body"><div class="body__inner tempel-ui-page">
                <header class="tempel-ui-page-header tempel-content-home__header"><div>
                    <span class="tempel-dna-engine"><?php echo esc_html('Templeton Engine ' . Templeton_Guidelines::ENGINE_VERSION); ?></span>
                    <h1><?php esc_html_e('Templeton', 'tempel-settings'); ?></h1>
                    <p><?php esc_html_e('Breng website-inhoud, bedrijfs-DNA en gerichte optimalisatie samen in één redactionele werkwijze.', 'tempel-settings'); ?></p>
                </div></header>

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
}
