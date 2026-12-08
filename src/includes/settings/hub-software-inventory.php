<?php

namespace Tempel;

final class Hub_Software_Inventory
{
    public static function collect(): ?array
    {
        try {
            $core_version = get_bloginfo('version');
            $plugins = get_plugins();
            $themes = wp_get_themes(array('errors' => null));
            if (!is_array($plugins) || !is_array($themes) || count($plugins) > 500 || count($themes) > 100) {
                return null;
            }

            $plugin_updates = get_site_transient('update_plugins');
            $theme_updates = get_site_transient('update_themes');
            $active_theme = get_stylesheet();
            $inventory = array(
                'core' => array('version' => self::version($core_version)) + self::core_update($core_version),
                'plugins' => array(),
                'themes' => array(),
            );

            foreach ($plugins as $id => $plugin) {
                $version = $plugin['Version'];
                $inventory['plugins'][] = self::item($id, $plugin['Name'], $version, is_plugin_active($id))
                    + self::item_update($plugin_updates, $id, $version);
            }

            foreach ($themes as $id => $theme) {
                $version = $theme->get('Version');
                $inventory['themes'][] = self::item($id, $theme->get('Name'), $version, (string) $id === $active_theme)
                    + self::item_update($theme_updates, $id, $version);
            }

            return $inventory;
        } catch (\Throwable $exception) {
            // Keep the previous complete inventory in the Hub.
            return null;
        }
    }

    private static function item(string $id, string $name, string $version, bool $active): array
    {
        if (!preg_match('~^[^/\\\\:\\x00-\\x1f][^\\\\:\\x00-\\x1f]*$~u', $id)
            || in_array('..', explode('/', $id), true) || self::limit($id, 255) !== $id || trim($id) !== $id) {
            throw new \UnexpectedValueException('Invalid software identifier');
        }

        $name = self::limit(strip_tags($name), 255);
        return array('id' => $id, 'name' => $name === '' ? $id : $name, 'version' => self::version($version), 'active' => $active);
    }

    private static function core_update(string $version): array
    {
        $updates = get_site_transient('update_core');
        $checked_at = self::checked_at($updates);
        if ($checked_at === null || ($updates->version_checked ?? null) !== $version) {
            return self::update(null);
        }

        $current = false;
        $latest = null;
        foreach ((array) ($updates->updates ?? array()) as $offer) {
            $offer = (array) $offer;
            $offered_version = $offer['version'] ?? $offer['current'] ?? null;
            if (($offer['response'] ?? '') === 'latest' && $offered_version === $version) {
                $current = true;
            }
            if (in_array($offer['response'] ?? '', array('upgrade', 'autoupdate'), true)
                && self::version($offered_version) === $offered_version && is_string($offered_version)
                && version_compare($offered_version, $latest ?? $version, '>')) {
                $latest = $offered_version;
            }
        }

        if ($latest !== null) return self::update(true, $latest, $checked_at);
        return $current ? self::update(false, null, $checked_at) : self::update(null);
    }

    private static function item_update($updates, string $id, string $version): array
    {
        $checked_at = self::checked_at($updates);
        if ($checked_at === null || ($updates->checked[$id] ?? null) !== $version) {
            return self::update(null);
        }

        $offer = (array) ($updates->response[$id] ?? array());
        if (isset($updates->response[$id])) {
            $latest = self::version($offer['new_version'] ?? null);
            return $latest !== null ? self::update(true, $latest, $checked_at) : self::update(null);
        }

        return isset($updates->no_update[$id]) ? self::update(false, null, $checked_at) : self::update(null);
    }

    private static function checked_at($updates): ?string
    {
        $timestamp = filter_var($updates->last_checked ?? null, FILTER_VALIDATE_INT);
        return $timestamp > 0 && $timestamp <= time() ? gmdate('c', $timestamp) : null;
    }

    private static function update(?bool $available, ?string $latest = null, ?string $checked_at = null): array
    {
        return array('update_available' => $available, 'latest_version' => $latest, 'update_checked_at' => $checked_at);
    }

    private static function version($value): ?string
    {
        return is_string($value) && preg_match('/^[0-9A-Za-z][0-9A-Za-z.+_ -]{0,31}$/D', $value) ? trim($value) : null;
    }

    private static function limit(string $value, int $length): string
    {
        $value = sanitize_text_field($value);
        return wp_html_excerpt($value, $length);
    }
}
