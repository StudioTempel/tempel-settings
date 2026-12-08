<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/abstract/page.php';
require_once TEMPEL_SETTINGS_DIR . 'src/views/partials/settings-navigation.php';

final class Overview_Settings extends Page
{
    public function render(): void
    {
        ?>
        <div class="tmpl_settings__wrap"><div class="tmpl_settings__page" id="tempel-overview-settings"><div class="tmpl_settings__inner">
            <?php settings_navigation(); ?>
            <main class="settings__body"><div class="body__inner tempel-ui-page">
                <div class="tempel-workspace"><div class="tempel-workspace__main">
                <header class="tempel-ui-page-header tempel-content-home__header"><div>
                    <span class="tempel-dna-engine"><?php echo esc_html('Tempel Studio Engine ' . Templeton_Guidelines::ENGINE_VERSION); ?></span>
                    <h1><?php echo esc_html($this->page_title); ?></h1>
                </div><div id="tempel-workspace-page-actions" class="tempel-workspace-page-actions"></div></header>
                <?php
                if ($this->menu_slug === 'tempel-new-content') {
                    if (AI_Assistant::can_use_studio_locally()) {
                        self::blog_generator();
                    } else {
                        echo '<p>' . esc_html__('Tempel Studio is niet beschikbaar voor dit account.', 'tempel-settings') . '</p>';
                    }
                } elseif ($this->menu_slug === 'tempel-trend-watcher') {
                    $this->trend_watcher();
                } else {
                    $this->site_scan();
                }
                ?>
                </div><?php $this->workspace_sidebar(); ?></div>
            </div></main>
        </div></div></div>
        <?php
    }

    private function workspace_sidebar(): void
    {
        $studio_enabled = AI_Assistant::can_use_studio_locally();
        $is_chat = $studio_enabled && $this->menu_slug === 'tempel-new-content';
        ?>
        <aside class="tempel-workspace-sidebar" data-user="<?php echo esc_attr((string) get_current_user_id()); ?>">
            <div class="tempel-workspace-sidebar__inner">
            <?php if ($studio_enabled) : ?>
            <?php $this->usage_meter(); ?>
            <div class="tempel-workspace-sidebar__tabs">
                <button type="button" data-workspace-tab="chats" aria-pressed="<?php echo $is_chat ? 'true' : 'false'; ?>"><?php esc_html_e('Chats', 'tempel-settings'); ?></button>
                <button type="button" data-workspace-tab="audit" aria-pressed="<?php echo $is_chat ? 'false' : 'true'; ?>"><?php esc_html_e('Optimalisaties', 'tempel-settings'); ?></button>
            </div>
            <div data-workspace-panel="chats"<?php if (!$is_chat) echo ' hidden'; ?>>
                <a class="tempel-workspace-sidebar__new" href="<?php echo esc_url(admin_url('admin.php?page=tempel-new-content')); ?>"><span aria-hidden="true">+</span><?php esc_html_e('Nieuwe chat', 'tempel-settings'); ?></a>
                <h2><?php esc_html_e('Recente gesprekken', 'tempel-settings'); ?></h2>
                <p class="tempel-workspace-sidebar__empty"><?php esc_html_e('Je gesprekken verschijnen hier.', 'tempel-settings'); ?></p>
                <ul id="tempel-recent-chats"></ul>
            </div>
            <?php endif; ?>
            <div data-workspace-panel="audit"<?php if ($is_chat) echo ' hidden'; ?>>
                <ul id="tempel-recent-findings"></ul>
                <a href="<?php echo esc_url(admin_url('admin.php?page=tempel-settings#tempel-site-audit')); ?>"><?php esc_html_e('Naar optimaliseren', 'tempel-settings'); ?></a>
            </div>
            </div>
        </aside>
        <?php
    }

    private function usage_meter(): void
    {
        $config = Hub_Client::config();
        $limit = max(0, (int) ($config['monthly_token_limit'] ?? 0));
        if ($limit === 0) {
            return;
        }
        $usage = get_option('tempel_ai_usage_' . wp_date('Ym'), array());
        $used = max(0, (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['output_tokens'] ?? 0));
        $percentage = (int) round(min(1, $used / $limit) * 100);
        $label = sprintf(__('%1$s / %2$s tokens', 'tempel-settings'), number_format_i18n($used), number_format_i18n($limit));
        ?>
        <div class="tempel-workspace-quota" role="meter" aria-label="<?php esc_attr_e('Maandelijks tokenverbruik van deze website', 'tempel-settings'); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr((string) $limit); ?>" aria-valuenow="<?php echo esc_attr((string) min($used, $limit)); ?>" aria-valuetext="<?php echo esc_attr($label); ?>">
            <span class="tempel-workspace-quota__fill" style="width: <?php echo esc_attr((string) $percentage); ?>%" aria-hidden="true"></span>
            <span class="tempel-workspace-quota__text" aria-hidden="true"><?php echo esc_html($label); ?></span>
        </div>
        <?php
    }

    private function trend_watcher(): void
    {
        $dna = AI_DNA::settings();
        $audience = trim((string) ($dna['dna_primary_customer'] ?? ''));
        $need = trim((string) ($dna['dna_customer_situation'] ?? ''));
        $recent = get_posts(array(
            'post_type' => get_post_types(array('public' => true), 'names'),
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => 30,
        ));
        $counts = array();
        if ($recent) {
            $terms = wp_get_object_terms($recent, 'post_tag', array('fields' => 'all_with_object_id'));
            foreach (is_wp_error($terms) ? array() : $terms as $term) {
                $counts[$term->name] = ($counts[$term->name] ?? 0) + 1;
            }
        }
        arsort($counts);
        $trends = array_filter(array_map('trim', explode(',', (string) ($dna[AI_DNA::TREND_TAGS] ?? ''))));
        $topics = array_slice(array_unique(array_merge($trends, array_keys($counts))), 0, 5);
        ?>
        <section class="tempel-ui-card">
            <h2><?php esc_html_e('Schrijfideeën uit recente website-inhoud', 'tempel-settings'); ?></h2>
            <p><?php esc_html_e('Schrijfideeën op basis van je DNA-trendtags, recente publicaties en klantbehoeften.', 'tempel-settings'); ?></p>
            <?php if ($audience !== '') : ?><p><?php echo esc_html($audience); ?></p><?php endif; ?>
            <?php if (!$topics && $need === '') : ?>
                <p><?php esc_html_e('Vul de klantbehoeften in bij DNA of voeg tags toe aan publicaties om ideeën te zien.', 'tempel-settings'); ?></p>
            <?php endif; ?>
            <ul>
                <?php foreach ($topics as $topic) :
                    $idea = sprintf(__('Welke vragen hebben klanten over %s?', 'tempel-settings'), $topic);
                    $this->trend_idea($idea);
                endforeach;
                if (!$topics && $need !== '') $this->trend_idea(__('Een praktische gids voor een veelvoorkomende klantvraag', 'tempel-settings'));
                ?>
            </ul>
        </section>
        <?php
    }

    private function trend_idea(string $idea): void
    {
        $url = add_query_arg(array('page' => 'tempel-new-content', 'topic' => $idea), admin_url('admin.php'));
        echo '<li><h3>' . esc_html($idea) . '</h3>';
        if (AI_Assistant::can_use_studio_locally()) {
            echo '<a class="button" href="' . esc_url($url) . '">' . esc_html__('Uitwerken in Canvas', 'tempel-settings') . '</a>';
        }
        echo '</li>';
    }

    public static function blog_generator(bool $overlay = false, bool $can_publish = true): void
    {
        $settings = $overlay ? get_option('tmpl_settings', array()) : array();
        $theme = ($settings['admin_light_theme'] ?? '') === 'on' ? ' tempel-theme-light' : '';
        $topic = $overlay ? '' : sanitize_text_field(wp_unslash($_GET['topic'] ?? ''));
        ?>
        <?php if ($overlay) : ?>
            <dialog id="tempel-post-generator" class="tempel-blog-dialog tempel-post-generator<?php echo esc_attr($theme); ?>" aria-labelledby="tempel-post-generator-title">
                <div class="tempel-blog-dialog__shell">
                    <header><h2 id="tempel-post-generator-title"><?php esc_html_e('Nieuwe content', 'tempel-settings'); ?></h2><button type="button" class="tempel-blog-dialog__close" data-tempel-close-generator aria-label="<?php esc_attr_e('Sluiten', 'tempel-settings'); ?>">×</button></header>
        <?php endif; ?>
        <section id="tempel-blog-form" class="tempel-blog-form tempel-chat">
                    <p class="tempel-chat__bubble" id="tempel-chat-type-question"><?php esc_html_e('Wat wil je maken?', 'tempel-settings'); ?></p>
                    <div id="tempel-chat-types" class="tempel-chat__types" role="group" aria-labelledby="tempel-chat-type-question"></div>
                    <input type="hidden" id="tempel-blog-target" value="" data-blog-label="<?php esc_attr_e('Blog', 'tempel-settings'); ?>">
                    <button type="button" class="tempel-chat__bubble tempel-chat__bubble--reply" id="tempel-chat-type-reply" hidden></button>
                    <div id="tempel-chat-description" hidden>
                        <label class="tempel-chat__bubble" for="tempel-blog-topic"><?php esc_html_e('Waar moet het over gaan?', 'tempel-settings'); ?></label>
                        <p id="tempel-chat-topic-reply" class="tempel-chat__bubble tempel-chat__bubble--reply" hidden></p>
                        <input type="hidden" id="tempel-blog-search-question">
                        <input type="hidden" id="tempel-blog-instruction">
                        <div id="tempel-chat-history" class="tempel-chat-history" role="log"></div>
                        <div id="tempel-blog-chat" hidden>
                            <p id="tempel-blog-questions" class="tempel-chat__bubble tempel-chat__bubble--enter" aria-live="polite"></p>
                        </div>
                        <div id="tempel-blog-progress" class="tempel-chat__bubble" role="status" hidden><span id="tempel-blog-phase"><?php esc_html_e('Voorbereiden…', 'tempel-settings'); ?></span></div>
                        <button type="button" class="tempel-chat__bubble tempel-chat__button" id="tempel-blog-open" hidden><?php esc_html_e('Open voorstel', 'tempel-settings'); ?> <span aria-hidden="true">↗</span></button>
                        <div class="tempel-chat__dock">
                            <div class="tempel-chat__composer">
                                <textarea id="tempel-blog-topic" rows="2" required placeholder="<?php esc_attr_e('Beschrijf de inhoud die je wilt maken…', 'tempel-settings'); ?>"><?php echo esc_textarea($topic); ?></textarea>
                                <textarea id="tempel-blog-reply" rows="2" maxlength="3000" aria-label="<?php esc_attr_e('Je antwoord', 'tempel-settings'); ?>" placeholder="<?php esc_attr_e('Schrijf je antwoord…', 'tempel-settings'); ?>" hidden></textarea>
                                <div id="tempel-chat-revision" class="tempel-chat__revision" hidden>
                                    <label class="screen-reader-text" for="tempel-chat-revision-text"><?php esc_html_e('Wat wil je aanpassen?', 'tempel-settings'); ?></label>
                                    <textarea id="tempel-chat-revision-text" rows="2" maxlength="3000" placeholder="<?php esc_attr_e('Wat wil je aanpassen?', 'tempel-settings'); ?>"></textarea>
                                </div>
                                <div class="tempel-chat__actions">
                                    <button type="button" class="tempel-chat__skip" id="tempel-chat-skip" hidden><?php esc_html_e('Overslaan', 'tempel-settings'); ?></button>
                                    <button type="button" class="tempel-chat__send" id="tempel-blog-generate"><?php esc_html_e('Verder', 'tempel-settings'); ?></button>
                                    <button type="button" class="tempel-chat__send" id="tempel-chat-revision-send" hidden><?php esc_html_e('Stuur wijziging', 'tempel-settings'); ?></button>
                                </div>
                            </div>
                            <p id="tempel-blog-message" class="tempel-ui-field__help" aria-live="polite"></p>
                        </div>
                    </div>
        </section>
        <?php if ($overlay) : ?>
                </div>
            </dialog>
        <?php endif; ?>
        <dialog id="tempel-blog-dialog" class="tempel-blog-dialog<?php echo esc_attr($theme); ?>">
            <form method="dialog" class="tempel-blog-dialog__shell">
                <header><h2><?php esc_html_e('Content Canvas', 'tempel-settings'); ?></h2><button type="submit" formnovalidate class="tempel-blog-dialog__close" aria-label="<?php esc_attr_e('Sluiten', 'tempel-settings'); ?>">×</button></header>
                <section id="tempel-blog-result" class="tempel-blog-result" hidden>
                    <div class="tempel-blog-result__meta">
                        <label for="tempel-blog-title"><?php esc_html_e('Titel', 'tempel-settings'); ?></label>
                        <input id="tempel-blog-title" type="text" required>
                        <p id="tempel-blog-excerpt" contenteditable="true"></p>
                    </div>
                    <div id="tempel-blog-featured"></div>
                    <div class="tempel-content-canvas__bar"><strong><?php esc_html_e('Opbouw', 'tempel-settings'); ?></strong><select id="tempel-canvas-add-layout" hidden></select><button type="button" class="button button-secondary" id="tempel-canvas-add" hidden><?php esc_html_e('Onderdeel toevoegen', 'tempel-settings'); ?></button></div>
                    <div id="tempel-blog-content" class="tempel-blog-result__content tempel-content-canvas"></div>
                    <dl class="tempel-blog-result__seo"><div><dt><?php esc_html_e('SEO-titel', 'tempel-settings'); ?></dt><dd id="tempel-blog-seo-title" contenteditable="true"></dd></div><div><dt><?php esc_html_e('Metabeschrijving', 'tempel-settings'); ?></dt><dd id="tempel-blog-meta-description" contenteditable="true"></dd></div></dl>
                    <div class="tempel-blog-result__actions"><button type="button" class="button button-secondary" id="tempel-blog-regenerate"><?php esc_html_e('Aanpassen', 'tempel-settings'); ?></button><button type="button" class="button button-secondary" id="tempel-blog-draft"><?php esc_html_e('Opslaan als concept', 'tempel-settings'); ?></button><button type="button" class="button button-primary" id="tempel-blog-publish"<?php if (!$can_publish || Hub_Client::requires_publication_review()) echo ' hidden'; ?>><?php esc_html_e('Publiceren', 'tempel-settings'); ?></button></div>
                    <p id="tempel-blog-save-message" class="tempel-ui-field__help" aria-live="polite"></p>
                </section>
            </form>
        </dialog>
        <?php
    }

    private function site_scan(): void
    {
        ?>
        <section class="tempel-site-audit" id="tempel-site-audit">
            <section class="tempel-ui-card tempel-site-audit-start" id="tempel-site-audit-intro">
                <div><h2><?php esc_html_e('Scan SEO en website-inhoud', 'tempel-settings'); ?></h2><p><?php esc_html_e('Controleert SEO, koppen en links. Tempel Studio beoordeelt daarnaast maximaal tien gepubliceerde onderdelen op zoekintentie, inhoud en aansluiting bij het bedrijfs-DNA.', 'tempel-settings'); ?></p></div>
                <button type="button" class="button button-primary" id="tempel-site-audit-start"><?php esc_html_e('Start SEO-scan', 'tempel-settings'); ?></button>
                <p id="tempel-site-audit-message" class="tempel-ui-field__help" aria-live="polite"></p>
                <div id="tempel-site-audit-progress" class="tempel-ui-progress" hidden><div class="tempel-ui-progress__header"><strong id="tempel-site-audit-phase"><?php esc_html_e('Scan voorbereiden', 'tempel-settings'); ?></strong><span id="tempel-site-audit-percent">5%</span></div><progress max="100" value="5"></progress></div>
            </section>
            <section id="tempel-site-audit-result" class="tempel-site-audit-result" hidden>
                <header><div class="tempel-site-audit-score"><strong id="tempel-site-audit-score">0</strong><span>/ 100</span></div><div><h2><?php esc_html_e('SEO- en inhoudsverbeteringen', 'tempel-settings'); ?></h2><p id="tempel-site-audit-summary"></p></div></header>
                <div id="tempel-site-audit-findings" class="tempel-site-audit-findings"></div>
                <p id="tempel-site-audit-console-note" class="tempel-ui-field__help"></p>
            </section>
        </section>
        <?php
    }

}
