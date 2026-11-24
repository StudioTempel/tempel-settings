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
                    <section class="tempel-style-guide__grid">
                        <?php $this->colors((array) $guide['colors']); ?>
                        <?php $this->tokens(__('Lettertypes', 'tempel-settings'), (array) $guide['fonts'], 'Aa'); ?>
                        <?php $this->tokens(__('Tekstgroottes', 'tempel-settings'), (array) $guide['font_sizes'], 'Aa'); ?>
                        <?php $this->tokens(__('Ruimtes', 'tempel-settings'), (array) $guide['spacing'], 'space'); ?>
                        <?php $this->tokens(__('Afrondingen', 'tempel-settings'), (array) $guide['radii'], 'radius'); ?>
                        <?php $this->tokens(__('Schaduwen', 'tempel-settings'), (array) $guide['shadows'], 'shadow'); ?>
                        <?php $this->components(__('Knoppen', 'tempel-settings'), (array) $guide['buttons']); ?>
                        <?php $this->components(__('Koppen', 'tempel-settings'), (array) $guide['headings']); ?>
                    </section>
                <?php endif; ?>
            </div></main>
        </div></div></div>
        <?php
    }

    private function colors(array $items): void
    {
        ?><article class="tempel-ui-card tempel-style-guide__section tempel-style-guide__section--wide"><h2><?php esc_html_e('Kleuren', 'tempel-settings'); ?></h2><div class="tempel-style-guide__swatches"><?php foreach ($items as $item) : ?><div><span style="--swatch:<?php echo esc_attr((string) $item['value']); ?>"></span><code><?php echo esc_html((string) $item['value']); ?></code><small><?php echo esc_html(sprintf(__('%d× gebruikt', 'tempel-settings'), (int) $item['count'])); ?></small></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function tokens(string $title, array $items, string $preview): void
    {
        ?><article class="tempel-ui-card tempel-style-guide__section"><h2><?php echo esc_html($title); ?></h2><div class="tempel-style-guide__tokens"><?php foreach ($items as $item) : $value = (string) $item['value']; ?><div><?php if ($preview === 'Aa') : ?><span class="tempel-style-guide__type" style="<?php echo esc_attr($this->type_style($value)); ?>">Aa</span><?php elseif ($preview === 'space') : ?><span class="tempel-style-guide__space" style="width:<?php echo esc_attr($this->length_value($value)); ?>"></span><?php elseif ($preview === 'radius') : ?><span class="tempel-style-guide__shape" style="border-radius:<?php echo esc_attr($this->radius_value($value)); ?>"></span><?php else : ?><span class="tempel-style-guide__shadow"></span><?php endif; ?><code><?php echo esc_html($value); ?></code><small><?php echo esc_html(sprintf(__('%d×', 'tempel-settings'), (int) $item['count'])); ?></small></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
    }

    private function components(string $title, array $items): void
    {
        ?><article class="tempel-ui-card tempel-style-guide__section"><h2><?php echo esc_html($title); ?></h2><div class="tempel-style-guide__components"><?php foreach ($items as $item) : ?><div><strong><?php echo esc_html($item['label'] !== '' ? $item['label'] : strtoupper((string) $item['tag'])); ?></strong><code><?php echo esc_html((string) $item['tag'] . ($item['class'] !== '' ? '.' . str_replace(' ', '.', (string) $item['class']) : '')); ?></code></div><?php endforeach; ?></div><?php $this->empty_state($items); ?></article><?php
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
}
