<?php

namespace Tempel;

add_action('admin_enqueue_scripts', static function ($hook_suffix) {
    if ($hook_suffix !== 'plugin-install.php' || ! current_user_can('upload_plugins')) {
        return;
    }

    $handle = 'tempel-plugin-upload-drop-zone';
    wp_enqueue_script($handle, TEMPEL_SETTINGS_ASSET_URL . 'js/plugin-upload-drop-zone.js', array('plugin-install'), TEMPEL_SETTINGS_VERSION, true);
    wp_enqueue_style($handle, TEMPEL_SETTINGS_ASSET_URL . 'css/plugin-upload-drop-zone.css', array(), TEMPEL_SETTINGS_VERSION);
    wp_localize_script($handle, 'tempelPluginUpload', array(
        'label' => __('Sleep hier een plugin-zipbestand', 'tempel-settings'),
        'invalid' => __('Kies één zipbestand.', 'tempel-settings'),
    ));
});
