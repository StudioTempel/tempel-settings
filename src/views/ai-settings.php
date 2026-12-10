<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/abstract/page.php';
require_once TEMPEL_SETTINGS_DIR . 'src/views/partials/settings-navigation.php';

final class AI_Settings extends Page
{
    public function render(): void
    {
        $settings = get_option(AI_Assistant::SETTINGS_OPTION, array());
        $settings = is_array($settings) ? $settings : array();
        $hub = Hub_Client::settings();
        $hub_connected = Hub_Client::is_connected();
        $templeton = $hub_connected ? Hub_Client::templeton() : array();
        $hub_status = Hub_Client::status_result();
        $config = $hub_connected ? Hub_Client::config() : array();
        $breeze = Hub_Client::detect_breeze();
        $csp = Csp_Reporting::status();
        $settings += array('templeton_enabled' => '', 'acf_editor_enabled' => '');
        ?>
        <div class="tmpl_settings__wrap">
            <div class="tmpl_settings__page" id="tmpl_ai_settings">
                <div class="tmpl_settings__inner">
                    <?php settings_navigation(); ?>
                    <div class="settings__body">
                        <div class="body__inner tempel-ui-page">
                            <div class="tempel-ui-page-header">
                                <div>
                                    <h1><?php esc_html_e('Tempel Hub', 'tempel-settings'); ?></h1>
                                    <p><?php esc_html_e('Beheer de Hub-koppeling, Tempel Studio en de synchronisatie van deze website.', 'tempel-settings'); ?></p>
                                </div>
                            </div>

                            <?php if (!empty($_GET['tempel_hub_error'])) : ?><div class="tempel-ui-notice tempel-ui-notice--error"><strong><?php esc_html_e('Koppelen mislukt', 'tempel-settings'); ?></strong><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['tempel_hub_error']))); ?></p></div><?php endif; ?>
                            <?php if (isset($_GET['tempel_hub_refreshed'])) : ?><div class="tempel-ui-notice <?php echo $_GET['tempel_hub_refreshed'] === '1' ? 'tempel-ui-notice--success' : 'tempel-ui-notice--error'; ?>"><strong><?php echo $_GET['tempel_hub_refreshed'] === '1' ? esc_html__('Configuratie vernieuwd', 'tempel-settings') : esc_html__('Configuratie niet vernieuwd', 'tempel-settings'); ?></strong></div><?php endif; ?>
                            <?php if (isset($_GET['tempel_hub_status_synced'])) : ?><div class="tempel-ui-notice <?php echo $_GET['tempel_hub_status_synced'] === '1' ? 'tempel-ui-notice--success' : 'tempel-ui-notice--error'; ?>"><strong><?php echo $_GET['tempel_hub_status_synced'] === '1' ? esc_html__('Sitestatus gesynchroniseerd', 'tempel-settings') : esc_html__('Sitestatus niet gesynchroniseerd', 'tempel-settings'); ?></strong><?php if (!empty($_GET['tempel_hub_status_message'])) : ?><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['tempel_hub_status_message']))); ?></p><?php endif; ?></div><?php endif; ?>

                            <section class="tempel-ui-card">
                                <h2><?php esc_html_e('Verbinding', 'tempel-settings'); ?></h2>
                                <?php if ($hub_connected) : ?>
                                    <p><strong><?php esc_html_e('Centraal verbonden', 'tempel-settings'); ?></strong><br><?php esc_html_e('OpenAI-sleutels, Tempel Studio-regels en verbruikslimieten worden centraal beheerd. De API-sleutel staat niet op deze website.', 'tempel-settings'); ?></p>
                                    <?php if ($hub_status['attempted_at'] > 0) : ?><p class="tempel-ui-field__help"><?php echo esc_html(sprintf($hub_status['success'] ? __('Laatste statussynchronisatie: %s.', 'tempel-settings') : __('Laatste statussynchronisatie mislukt: %s.', 'tempel-settings'), wp_date('d-m-Y H:i', $hub_status['attempted_at']))); ?><?php if (!$hub_status['success'] && $hub_status['message'] !== '') : ?> <?php echo esc_html($hub_status['message']); ?><?php endif; ?></p><?php endif; ?>
                                    <div class="tempel-hub-actions"><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('tempel_hub_refresh_config'); ?><input type="hidden" name="action" value="tempel_hub_refresh_config"><button class="button button-primary" type="submit"><?php esc_html_e('Configuratie vernieuwen', 'tempel-settings'); ?></button></form><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('tempel_hub_sync_status'); ?><input type="hidden" name="action" value="tempel_hub_sync_status"><button class="button" type="submit"><?php esc_html_e('Status synchroniseren', 'tempel-settings'); ?></button></form><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('tempel_hub_disconnect'); ?><input type="hidden" name="action" value="tempel_hub_disconnect"><button class="button" type="submit"><?php esc_html_e('Tempel Hub ontkoppelen', 'tempel-settings'); ?></button></form></div>
                                <?php else : ?>
                                    <p><?php esc_html_e('Deze website probeert na de update automatisch te koppelen wanneer dit in StudioTempel Hub is toegestaan. Gebruik alleen bij een mislukte automatische controle eventueel een handmatige koppelcode.', 'tempel-settings'); ?></p>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('tempel_hub_pair'); ?><input type="hidden" name="action" value="tempel_hub_pair">
                                        <div class="settings__field"><div class="settings__field__inner"><div class="settings__label__wrap"><label for="tempel_hub_url"><?php esc_html_e('Hub-adres', 'tempel-settings'); ?></label></div><div class="settings__input__wrap"><input id="tempel_hub_url" name="hub_url" type="url" value="<?php echo esc_attr($hub['hub_url']); ?>" required></div></div></div>
                                        <div class="settings__field"><div class="settings__field__inner"><div class="settings__label__wrap"><label for="tempel_pairing_code"><?php esc_html_e('Koppelcode', 'tempel-settings'); ?></label></div><div class="settings__input__wrap"><input id="tempel_pairing_code" name="pairing_code" type="text" autocomplete="one-time-code" placeholder="ABCD-1234" required></div></div></div>
                                        <button class="button button-primary" type="submit"><?php esc_html_e('Verbinden met Tempel Hub', 'tempel-settings'); ?></button>
                                    </form>
                                <?php endif; ?>
                            </section>

                            <section class="tempel-ui-card">
                                <h2><?php esc_html_e('Versies', 'tempel-settings'); ?></h2>
                                <dl class="tempel-templeton-meta">
                                    <div><dt><?php esc_html_e('Tempel-plugin', 'tempel-settings'); ?></dt><dd><?php echo esc_html(TEMPEL_SETTINGS_VERSION); ?></dd></div>
                                    <div><dt>Breeze</dt><dd><?php
                                        if (is_wp_error($breeze)) {
                                            esc_html_e('Status onbekend', 'tempel-settings');
                                        } elseif (!$breeze['installed']) {
                                            esc_html_e('Niet geïnstalleerd', 'tempel-settings');
                                        } else {
                                            echo esc_html(sprintf($breeze['active'] ? __('%s · actief', 'tempel-settings') : __('%s · inactief', 'tempel-settings'), $breeze['version'] ?: '—'));
                                        }
                                    ?></dd></div>
                                </dl>
                            </section>

                            <?php $this->csp_panel($csp); ?>

                            <section class="tempel-ui-card">
                                <h2><?php esc_html_e('Dropbox-back-ups', 'tempel-settings'); ?></h2>
                                <p><?php esc_html_e('Beheer de Dropbox-koppeling, planning en bewaartermijn voor deze site.', 'tempel-settings'); ?></p>
                                <a class="button button-secondary" href="<?php echo esc_url(admin_url('admin.php?page=tempel-backup-settings')); ?>"><?php esc_html_e('Dropbox-back-ups beheren', 'tempel-settings'); ?></a>
                            </section>

                            <?php if ($hub_connected) : ?>
                                <section class="tempel-ui-card tempel-templeton-config">
                                    <div class="tempel-templeton-config__header"><div><span class="tempel-ui-eyebrow"><?php esc_html_e('Alleen-lezen', 'tempel-settings'); ?></span><h2><?php esc_html_e('Tempel Studio-regelbeheer', 'tempel-settings'); ?></h2><p><?php esc_html_e('Deze regels komen uit StudioTempel Hub en worden door de Hub server-side toegepast. De plugin voegt ze niet opnieuw aan opdrachten toe.', 'tempel-settings'); ?></p></div><?php if ($templeton !== array()) : ?><span class="tempel-templeton-status <?php echo !empty($templeton['enabled']) ? 'is-active' : ''; ?>"><?php echo !empty($templeton['enabled']) ? esc_html__('Actief', 'tempel-settings') : esc_html__('Uitgeschakeld', 'tempel-settings'); ?></span><?php endif; ?></div>
                                    <?php if ($templeton === array()) : ?>
                                        <div class="tempel-ui-notice"><strong><?php esc_html_e('Nog geen centrale regelconfiguratie ontvangen', 'tempel-settings'); ?></strong><p><?php esc_html_e('De bestaande AI-koppeling blijft gewoon werken. Vernieuw de configuratie zodra de Hub dit object voor deze website levert.', 'tempel-settings'); ?></p></div>
                                    <?php else : ?>
                                        <dl class="tempel-templeton-meta"><div><dt><?php esc_html_e('Versie', 'tempel-settings'); ?></dt><dd><?php echo esc_html((string) ($templeton['version'] ?: '—')); ?></dd></div><div><dt><?php esc_html_e('Gepubliceerd', 'tempel-settings'); ?></dt><dd><?php echo esc_html($templeton['published_at'] !== '' ? $templeton['published_at'] : '—'); ?></dd></div><div><dt><?php esc_html_e('Toegepast door', 'tempel-settings'); ?></dt><dd><?php echo esc_html($templeton['applied_by'] ?: 'hub'); ?></dd></div></dl>
                                        <div class="tempel-templeton-rules">
                                            <?php $visible_rules = array_values(array_filter($templeton['rules'], static fn(array $rule): bool => !empty($rule['enabled']))); ?>
                                            <?php if ($visible_rules === array()) : ?><p class="tempel-ui-field__help"><?php esc_html_e('Er zijn voor deze website geen actieve centrale regels.', 'tempel-settings'); ?></p><?php endif; ?>
                                            <?php foreach ($visible_rules as $rule) : ?><article class="tempel-templeton-rule"><div><span><?php echo esc_html(strtoupper($rule['category'])); ?></span><h3><?php echo esc_html($rule['title'] !== '' ? $rule['title'] : $rule['id']); ?></h3><p><?php echo esc_html($rule['instruction']); ?></p></div><code><?php echo esc_html($rule['operation']); ?></code></article><?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </section>
                            <?php endif; ?>

                            <form action="options.php" method="post">
                                <?php settings_fields('tempel_ai_settings'); ?>

                                <section class="tempel-ui-card">
                                    <h2>Tempel Studio</h2>
                                    <p><?php echo $hub_connected && !empty($config['enabled']) ? esc_html__('AI-toegang in StudioTempel Hub: aan', 'tempel-settings') : esc_html__('AI-toegang in StudioTempel Hub: uit of niet gekoppeld', 'tempel-settings'); ?></p>
                                    <?php if (!empty($config['model']) || !empty($config['monthly_token_limit'])) : ?>
                                        <dl class="tempel-templeton-meta">
                                            <?php if (!empty($config['model'])) : ?><div><dt><?php esc_html_e('Model', 'tempel-settings'); ?></dt><dd><?php echo esc_html((string) $config['model']); ?></dd></div><?php endif; ?>
                                            <?php if (!empty($config['monthly_token_limit'])) : ?><div><dt><?php esc_html_e('Tokens per maand', 'tempel-settings'); ?></dt><dd><?php echo esc_html(number_format_i18n((int) $config['monthly_token_limit'])); ?></dd></div><?php endif; ?>
                                        </dl>
                                    <?php endif; ?>
                                    <?php $this->toggle('templeton_enabled', __('Tempel Studio op deze site', 'tempel-settings'), __('Pauzeer de AI-functies lokaal. Inschakelen vereist ook AI-toegang in StudioTempel Hub.', 'tempel-settings'), $settings); ?>
                                    <?php $this->toggle('acf_editor_enabled', __('AI-knoppen bij ACF-velden', 'tempel-settings'), __('Toon schrijfhulp naast tekstvelden, ook in repeaters en Flexible Content.', 'tempel-settings'), $settings); ?>
                                    <p><a href="<?php echo esc_url(admin_url('admin.php?page=tempel-content-inventory')); ?>"><?php esc_html_e('Beheer welke velden Tempel Studio als bron gebruikt', 'tempel-settings'); ?></a></p>
                                    <p class="tempel-ui-field__help"><?php esc_html_e('Kies lokaal welke WordPress-rollen de centraal beheerde AI-functies mogen gebruiken.', 'tempel-settings'); ?></p>
                                    <?php $this->roles($settings); ?>
                                </section>

                                <div class="settings__form__footer"><div class="form__footer__inner">
                                    <?php submit_button(__('Instellingen opslaan', 'tempel-settings')); ?>
                                </div></div>
                            </form>
                        </div>
                    </div>
                    <div class="settings__footer"></div>
                </div>
            </div>
        </div>
        <?php
    }

    private function toggle(string $key, string $label, string $help, array $settings): void
    {
        ?>
        <div class="settings__field"><div class="settings__field__inner">
            <div class="settings__label__wrap"><label for="tempel_ai_<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?><span class="label__desc"><?php echo esc_html($help); ?></span></label></div>
            <div class="settings__input__wrap"><input type="hidden" name="<?php echo esc_attr(AI_Assistant::SETTINGS_OPTION); ?>[<?php echo esc_attr($key); ?>]" value=""><label class="checkbox__switch" for="tempel_ai_<?php echo esc_attr($key); ?>"><input type="checkbox" id="tempel_ai_<?php echo esc_attr($key); ?>" name="<?php echo esc_attr(AI_Assistant::SETTINGS_OPTION); ?>[<?php echo esc_attr($key); ?>]" value="on" <?php checked(($settings[$key] ?? '') === 'on'); ?>><span class="checkbox__switch__slider"></span></label></div>
        </div></div>
        <?php
    }

    private function csp_panel(array $status): void
    {
        $messages = array(
            'queued' => __('CSP-synchronisatie staat ingepland.', 'tempel-settings'),
            'pending' => __('Er wacht al een CSP-rapport op een nieuwe verzendpoging.', 'tempel-settings'),
            'empty' => __('Er zijn geen nieuwe meldingen om handmatig te synchroniseren.', 'tempel-settings'),
            'error' => __('CSP-synchronisatie kon niet worden ingepland.', 'tempel-settings'),
        );
        $result = sanitize_key(wp_unslash($_GET['tempel_csp_sync'] ?? ''));
        ?>
        <section class="tempel-ui-card">
            <h2><?php esc_html_e('CSP-synchronisatie', 'tempel-settings'); ?></h2>
            <?php if (isset($messages[$result])) : ?><p role="status"><?php echo esc_html($messages[$result]); ?></p><?php endif; ?>
            <?php if (!$status['available']) : ?>
                <p><?php esc_html_e('CSP-rapportage is nog niet beschikbaar via deze Hub-koppeling.', 'tempel-settings'); ?></p>
            <?php else : ?>
                <dl class="tempel-templeton-meta">
                    <div><dt><?php esc_html_e('Groepen in wachtrij', 'tempel-settings'); ?></dt><dd><?php echo esc_html(number_format_i18n($status['groups'])); ?></dd></div>
                    <div><dt><?php esc_html_e('Laatst ontvangen door de Hub', 'tempel-settings'); ?></dt><dd><?php echo esc_html($status['last_sent'] ? wp_date('d-m-Y H:i', $status['last_sent']) : __('Nog niet geregistreerd', 'tempel-settings')); ?></dd></div>
                    <div><dt><?php esc_html_e('Volgende geplande synchronisatie', 'tempel-settings'); ?></dt><dd><?php echo esc_html($status['next'] ? wp_date('d-m-Y H:i', $status['next']) : '—'); ?></dd></div>
                </dl>
                <?php if (!$status['success'] && $status['last_code'] !== null) : ?>
                    <p><?php echo esc_html($status['last_code'] ? sprintf(__('Laatste verzending mislukt (HTTP %d).', 'tempel-settings'), $status['last_code']) : __('Laatste verzending: geen antwoord van de Hub.', 'tempel-settings')); ?></p>
                <?php endif; ?>
                <?php if ($status['retry']) : ?><p><?php echo esc_html(sprintf(__('Volgende verzendpoging: %s.', 'tempel-settings'), wp_date('d-m-Y H:i', $status['retry']))); ?></p><?php endif; ?>
                <p><code><?php echo esc_html(rest_url('tempel/v1/csp-violations')); ?></code></p>
                <p class="tempel-ui-field__help"><?php esc_html_e('Rapporten komen van bezoekers. Detectie kan onvolledig zijn wanneer CSP de listener blokkeert en de hosting of CDN geen rapporten naar dit adres stuurt.', 'tempel-settings'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('tempel_csp_sync'); ?>
                    <input type="hidden" name="action" value="tempel_csp_sync">
                    <button class="button button-secondary" type="submit" <?php disabled((bool) $status['queued']); ?>><?php esc_html_e('CSP synchroniseren', 'tempel-settings'); ?></button>
                </form>
            <?php endif; ?>
        </section>
        <?php
    }

    private function roles(array $settings): void
    {
        $selected = AI_Assistant::allowed_roles($settings);
        ?>
        <div class="settings__field"><div class="settings__field__inner">
            <div class="settings__label__wrap"><span class="tempel-field-label"><?php esc_html_e('Toegestane rollen', 'tempel-settings'); ?></span><span class="label__desc"><?php esc_html_e('WordPress controleert daarnaast of de gebruiker dit type inhoud mag aanmaken of het bestaande bericht mag bewerken.', 'tempel-settings'); ?></span></div>
            <div class="settings__input__wrap tempel-ai-role-list">
                <?php foreach (wp_roles()->roles as $role => $details) : ?>
                    <label><input type="checkbox" name="<?php echo esc_attr(AI_Assistant::SETTINGS_OPTION); ?>[roles][]" value="<?php echo esc_attr($role); ?>" <?php checked(in_array($role, $selected, true)); ?>> <?php echo esc_html(translate_user_role($details['name'])); ?></label>
                <?php endforeach; ?>
            </div>
        </div></div>
        <?php
    }

}
