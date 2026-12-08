<?php

namespace Tempel;

/**
 * Shared navigation and readiness summary for the Tempel Studio content workflow.
 */
function content_workflow(string $current): void
{
    $post_types = Content_Inventory::post_types();
    $acf_fields = Content_Inventory::acf_fields();
    $seo_sources = Content_Inventory::seo_sources();
    $dna_settings = AI_DNA::settings();
    $dna_fields = AI_DNA::fields();

    $selected_sources = count(array_filter(
        $post_types,
        static fn(array $item, string $key): bool => (int) $item['count'] > 0 && Content_Inventory::selected('post_types', $key),
        ARRAY_FILTER_USE_BOTH
    ));
    $selected_sources += count(array_filter(
        $acf_fields,
        static fn(array $item, string $key): bool => !empty($item['supported']) && Content_Inventory::selected('acf_fields', $key),
        ARRAY_FILTER_USE_BOTH
    ));
    $selected_sources += count(array_filter(
        $seo_sources,
        static fn(array $item, string $key): bool => !empty($item['detected']) && Content_Inventory::selected('seo', $key),
        ARRAY_FILTER_USE_BOTH
    ));

    $dna_keys = array_keys($dna_fields);
    $dna_filled = count(array_filter(
        $dna_keys,
        static fn(string $key): bool => trim((string) ($dna_settings[$key] ?? '')) !== ''
    ));
    $dna_reviewed = count(array_filter(
        $dna_keys,
        static fn(string $key): bool => trim((string) ($dna_settings[$key] ?? '')) !== '' && !empty($dna_settings[AI_DNA::reviewed_key($key)])
    ));

    $steps = array(
        'inventory' => array(
            'number' => 1,
            'label' => __('Bronnen', 'tempel-settings'),
            'description' => __('Kies welke website-inhoud als context dient.', 'tempel-settings'),
            'status' => $selected_sources > 0
                ? sprintf(_n('%d bron actief', '%d bronnen actief', $selected_sources, 'tempel-settings'), $selected_sources)
                : __('Nog instellen', 'tempel-settings'),
            'ready' => $selected_sources > 0,
            'url' => admin_url('admin.php?page=tempel-content-inventory'),
        ),
        'dna' => array(
            'number' => 2,
            'label' => __('Bedrijfs-DNA', 'tempel-settings'),
            'description' => __('Leg merk, doelgroep en schrijfstijl vast.', 'tempel-settings'),
            'status' => $dna_filled > 0
                ? sprintf(__('%1$d/%2$d ingevuld · %3$d gecontroleerd', 'tempel-settings'), $dna_filled, count($dna_fields), $dna_reviewed)
                : __('Nog geen DNA', 'tempel-settings'),
            'ready' => $dna_filled === count($dna_fields),
            'url' => admin_url('admin.php?page=tempel-dna-settings'),
        ),
        'optimization' => array(
            'number' => 3,
            'label' => __('Optimaliseren', 'tempel-settings'),
            'description' => __('Controleer en verbeter een bestaande pagina.', 'tempel-settings'),
            'status' => $selected_sources > 0 && $dna_filled > 0
                ? __('Klaar om te gebruiken', 'tempel-settings')
                : __('Bronnen en DNA nodig', 'tempel-settings'),
            'ready' => $selected_sources > 0 && $dna_filled > 0,
            'url' => admin_url('admin.php?page=tempel-optimization-settings'),
        ),
    );
    ?>
    <nav class="tempel-content-workflow" aria-label="<?php esc_attr_e('Contentworkflow', 'tempel-settings'); ?>">
        <?php foreach ($steps as $key => $step) : ?>
            <a class="tempel-content-workflow__step<?php echo $key === $current ? ' is-current' : ''; ?><?php echo $step['ready'] ? ' is-ready' : ''; ?>" href="<?php echo esc_url($step['url']); ?>"<?php echo $key === $current ? ' aria-current="step"' : ''; ?>>
                <span class="tempel-content-workflow__number"><?php echo esc_html((string) $step['number']); ?></span>
                <span class="tempel-content-workflow__copy"><strong><?php echo esc_html($step['label']); ?></strong><small><?php echo esc_html($step['description']); ?></small></span>
                <span class="tempel-content-workflow__status"><?php echo esc_html($step['status']); ?></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <?php
}
