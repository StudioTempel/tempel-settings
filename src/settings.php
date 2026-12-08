<?php

namespace Tempel;

require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/branding.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/complianz-style-fix.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/notifications.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/disable-comments.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/disable-post.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/remove-dashboard-widgets.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/skip-bundled-themes.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/svg-support.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/gf-bag-address.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/gf-simple-antispam.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/performance.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/taxonomy-order.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/duplicate-content.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/user-switching.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/security-lock.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/sensitive-files.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/form-entry-retention.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/plugin-install-notifier.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/plugin-upload-drop-zone.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/email-login-verification.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/dropbox-backup.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/stager.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/php-security.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/content-inventory.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/dashboard-audit.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/site-audit.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/style-guide.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/templeton-guidelines.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/ai-dna.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/hub-client.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/hub-backup.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/hub-security-reporting.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/csp-reporting.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/ai-assistant.php';
require_once TEMPEL_SETTINGS_DIR . 'src/includes/settings/compact-publish-box.php';

require_once TEMPEL_SETTINGS_DIR . 'src/includes/helper-functions.php';

if(!class_exists('Settings')) {
    class Settings {
        public static function load_settings()
        {
            new Plugin_Install_Notifier();
            new Sensitive_Files();
            new Form_Entry_Retention();
            new Dropbox_Backup();
            new Stager();
            new PHP_Security();
            new Security_Lock_Auto_Reenable();
            new Hub_Client();
            new Hub_Backup();
            new Hub_Security_Reporting();
            new Csp_Reporting();
            $ai_assistant = new AI_Assistant();
            new Site_Audit($ai_assistant);
            new Style_Guide();

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'compact_publish_box'))) {
                new Compact_Publish_Box();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'gf_antispam_enabled'))) {
                new GF_Simple_Antispam();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'email_login_verification'))) {
                new Email_Login_Verification();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'security_lock'))) {
                new Security_Lock();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'enable_branding'))) {
                new Branding();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'complianz_close_button_fix'))) {
                new Complianz_Style_Fix();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'notifications_enabled'))) {
                new Notifications();
            }
            
            if(sanitize_checkbox_value(return_option('tmpl_settings', 'disable_comments'))) {
                new Disable_Comments();
            }
            
            if(sanitize_checkbox_value(return_option('tmpl_settings', 'disable_default_pt'))) {
                new Disable_Post();
            }
            
            if(sanitize_checkbox_value(return_option('tmpl_settings', 'hide_dashboard_widgets'))) {
                new Remove_Dashboard_Widgets();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'skip_bundled_themes'))) {
                new Skip_Bundled_Themes();
            }
            
            if(sanitize_checkbox_value(return_option('tmpl_settings', 'svg_support'))) {
                new SVG_Support();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'taxonomy_order'))) {
                new Taxonomy_Order();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'duplicate_content'))) {
                new Duplicate_Content();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'user_switching'))) {
                new User_Switching();
            }

            if(sanitize_checkbox_value(return_option('tmpl_settings', 'performance_enabled'))) {
                new Performance();
            }

            if (
                class_exists('GFForms') &&
                sanitize_checkbox_value(return_option('tmpl_settings', 'gf_bag_address_enabled'))
            ) {
                new GF_BAG_Address();
            }
        }
    }
}
