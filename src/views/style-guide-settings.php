<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/abstract/page.php';
require_once TEMPEL_SETTINGS_DIR . 'src/views/partials/settings-navigation.php';

final class Style_Guide_Settings extends Page
{
    public function render(): void
    {
        $guide = Style_Guide::result();
        ?>
        <div class="tmpl_settings__wrap"><div class="tmpl_settings__page"><div class="tmpl_settings__inner">
            <?php settings_navigation(); ?>
            <main class="settings__body"><div class="body__inner tempel-ui-page tempel-style-guide">
                <header class="tempel-ui-page-header"><div><span class="tempel-dna-engine"><?php esc_html_e('Templeton', 'tempel-settings'); ?></span><h1><?php esc_html_e('Styleguide', 'tempel-settings'); ?></h1><p><?php esc_html_e('Een visuele inventarisatie van de stijlen die de website werkelijk gebruikt.', 'tempel-settings'); ?></p></div></header>
                <?php if (isset($_GET['scanned'])) : ?><div class="tempel-ui-notice tempel-ui-notice--success"><strong><?php esc_html_e('Styleguide vernieuwd', 'tempel-settings'); ?></strong></div><?php endif; ?>
                <section class="tempel-ui-card tempel-style-guide__scan"><div><h2><?php esc_html_e('Website scannen', 'tempel-settings'); ?></h2><p><?php esc_html_e('Leest begrensd de homepage en maximaal 12 stylesheets van het eigen domein. Er worden geen AI-tokens gebruikt en niets op de website gewijzigd.', 'tempel-settings'); ?></p></div><form action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="post"><input type="hidden" name="action" value="tempel_style_guide_scan"><?php wp_nonce_field('tempel_style_guide_scan'); ?><button type="submit" class="button button-primary"><?php echo esc_html($guide ? __('Opnieuw scannen', 'tempel-settings') : __('Styleguide maken', 'tempel-settings')); ?></button></form></section>
                <?php if (!$guide) : ?><div class="tempel-ui-notice"><strong><?php esc_html_e('Nog geen styleguide', 'tempel-settings'); ?></strong><p><?php esc_html_e('Start de scan om kleuren, typografie, componenten en ruimtes te inventariseren.', 'tempel-settings'); ?></p></div><?php else : ?>
                    <div class="tempel-style-guide__meta"><?php echo esc_html(sprintf(__('Laatst gescand op %1$s · %2$d stylesheets · %3$s CSS', 'tempel-settings'), (string) $guide['scanned_at'], count((array) $guide['stylesheets']), size_format((int) $guide['css_bytes']))); ?></div>
                    <section class="tempel-style-guide__showcase">
                        <?php $this->colors((array) $guide['colors']); ?>
                        <?php $this->typography((array) $guide['fonts'], (array) $guide['font_sizes']); ?>
                        <div class="tempel-style-guide__grid">
                            <?php $this->spacing((array) $guide['spacing']); ?>
                            <?php $this->radii((array) $guide['radii']); ?>
                        </div>
                        <?php $this->shadows((array) $guide['shadows']); ?>
                        <div class="tempel-style-guide__grid">
                            <?php $this->components(__('Knoppen en links', 'tempel-settings'), (array) $guide['buttons'], 'buttons'); ?>
                            <?php $this->components(__('Koppen', 'tempel-settings'), (array) $guide['headings'], 'headings'); ?>
                        </div>
                    </section>
                <?php endif; ?>
            </div></main>
        </div></div></div>
        <?php
    }

    private function colors(array $items): void
    {
        $items = array_slice($items, 0, 8);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Palet', 'tempel-settings'); ?></span><h2><?php esc_html_e('Kleuren', 'tempel-settings'); ?></h2><p><?php esc_html_e('De meest gebruikte kleuren uit de stylesheets.', 'tempel-settings'); ?></p></div><strong><?php echo esc_html((string) count($items)); ?></strong></div><div class="tempel-style-guide__swatches"><?php foreach ($items as $index => $item) : ?><div class="tempel-style-guide__swatch"><span style="--swatch:<?php echo esc_attr((string) $item['value']); ?>"><b><?php echo esc_html(sprintf('%02d', $index + 1)); ?></b></span><div><code><?php echo esc_html((string) $item['value']); ?></code><small><?php echo esc_html(sprintf(__('%d× gebruikt', 'tempel-settings'), (int) $item['count'])); ?></small></div></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function typography(array $fonts, array $sizes): void
    {
        $fonts = array_slice($fonts, 0, 3);
        $sizes = array_slice($sizes, 0, 6);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Typografie', 'tempel-settings'); ?></span><h2><?php esc_html_e('Lettertypes en schaal', 'tempel-settings'); ?></h2><p><?php esc_html_e('Een voorbeeld van het karakter en de verhoudingen van de tekst.', 'tempel-settings'); ?></p></div></div><div class="tempel-style-guide__font-specimens"><?php foreach ($fonts as $item) : $value = (string) $item['value']; ?><div style="<?php echo esc_attr($this->type_style($value)); ?>"><span>Aa</span><div><strong><?php esc_html_e('Een helder verhaal begint met goede typografie.', 'tempel-settings'); ?></strong><code><?php echo esc_html($value); ?></code></div></div><?php endforeach; ?></div><?php $this->empty_state($fonts); ?><div class="tempel-style-guide__size-ramp"><?php foreach ($sizes as $item) : $value = (string) $item['value']; ?><div><span style="font-size:<?php echo esc_attr($this->length_value($value)); ?>">Aa</span><code><?php echo esc_html($value); ?></code></div><?php endforeach; ?></div></article><?php
    }

    private function spacing(array $items): void
    {
        $items = array_slice($items, 0, 7);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Ritme', 'tempel-settings'); ?></span><h2><?php esc_html_e('Ruimtes', 'tempel-settings'); ?></h2></div></div><div class="tempel-style-guide__spacing-scale"><?php foreach ($items as $item) : $value = (string) $item['value']; ?><div><code><?php echo esc_html($value); ?></code><span style="width:<?php echo esc_attr($this->length_value($value)); ?>"></span></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function radii(array $items): void
    {
        $items = array_slice($items, 0, 5);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Vormtaal', 'tempel-settings'); ?></span><h2><?php esc_html_e('Afrondingen', 'tempel-settings'); ?></h2></div></div><div class="tempel-style-guide__radii"><?php foreach ($items as $item) : $value = (string) $item['value']; ?><div><span style="border-radius:<?php echo esc_attr($this->radius_value($value)); ?>"></span><code><?php echo esc_html($value); ?></code></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function shadows(array $items): void
    {
        $items = array_slice($items, 0, 4);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Diepte', 'tempel-settings'); ?></span><h2><?php esc_html_e('Schaduwen', 'tempel-settings'); ?></h2><p><?php esc_html_e('De lagen en dieptewerking die in de website voorkomen.', 'tempel-settings'); ?></p></div></div><div class="tempel-style-guide__shadows"><?php foreach ($items as $item) : $value = (string) $item['value']; ?><div><span style="box-shadow:<?php echo esc_attr($this->shadow_value($value)); ?>"></span><code><?php echo esc_html($value); ?></code></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function components(string $title, array $items, string $type): void
    {
        $items = array_slice($items, 0, 6);
        ?><article class="tempel-ui-card tempel-style-guide__section"><div class="tempel-style-guide__section-heading"><div><span><?php esc_html_e('Componenten', 'tempel-settings'); ?></span><h2><?php echo esc_html($title); ?></h2></div></div><div class="tempel-style-guide__components tempel-style-guide__components--<?php echo esc_attr($type); ?>"><?php foreach ($items as $index => $item) : $label = $item['label'] !== '' ? $item['label'] : strtoupper((string) $item['tag']); ?><div><?php if ($type === 'buttons') : ?><span class="tempel-style-guide__button-preview<?php echo $index % 2 ? ' is-outline' : ''; ?>"><?php echo esc_html($label); ?></span><?php else : ?><span class="tempel-style-guide__heading-preview" style="font-size:<?php echo esc_attr(max(1.15, 2.15 - ($index * .18)) . 'rem'); ?>"><?php echo esc_html($label); ?></span><?php endif; ?><code><?php echo esc_html((string) $item['tag'] . ($item['class'] !== '' ? '.' . str_replace(' ', '.', (string) $item['class']) : '')); ?></code></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function empty_state(array $items): void
    {
        if (!$items) echo '<p class="tempel-ui-field__help">' . esc_html__('Niet betrouwbaar gedetecteerd in de gescande bronnen.', 'tempel-settings') . '</p>';
    }

    private function type_style(string $value): string
    {
        if ($this->length_value($value) !== '') return 'font-size:' . $value;
        return preg_match('/^[\p{L}\p{N}\s,_"\'\-]+$/u', $value) ? 'font-family:' . $value : '';
    }

    private function length_value(string $value): string
    {
        return preg_match('/^(?:\d*\.)?\d+(?:px|rem|em)$/i', trim($value)) ? trim($value) : '';
    }

    private function radius_value(string $value): string
    {
        return preg_match('/^[\d.\s%a-z\/]+$/i', trim($value)) ? trim($value) : '';
    }

    private function shadow_value(string $value): string
    {
        return preg_match('/^[\d.\s,%#()a-z\-]+$/i', trim($value)) ? trim($value) : '';
    }
}
