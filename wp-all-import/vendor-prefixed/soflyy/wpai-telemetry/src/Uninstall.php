<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

/** Remove shared telemetry data only after the final bundled plugin is removed. */
final class Uninstall
{
    public static function run($product, $pluginFile)
    {
        if (!preg_match('/^[a-z0-9_]{2,40}$/', (string) $product)) {
            throw new \InvalidArgumentException('wpai-telemetry: invalid product');
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $current = plugin_basename($pluginFile);
        foreach (array_keys(get_plugins()) as $file) {
            $directory = WP_PLUGIN_DIR . '/' . dirname($file);
            if ($file !== $current && is_file(WP_PLUGIN_DIR . '/' . $file)
                && is_file($directory . '/vendor-prefixed/soflyy/wpai-telemetry/src/Client.php')) {
                return;
            }
        }

        if (is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $site) {
                switch_to_blog($site);
                try {
                    self::cleanSite($product);
                } finally {
                    restore_current_blog();
                }
            }
        } else {
            self::cleanSite($product);
        }
    }

    private static function cleanSite($product)
    {
        global $wpdb;

        foreach (array_unique(['wpai', 'wpae', $product]) as $slug) {
            foreach (['flush', 'daily', 'backfill'] as $job) {
                wp_unschedule_hook('wpai_telemetry_cron_' . $job . '_' . $slug);
            }
        }
        foreach (['wpai_telemetry_', '_transient_wpai_telemetry_', '_transient_timeout_wpai_telemetry_'] as $prefix) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));
            foreach ((array) $rows as $row) {
                $name = preg_replace('/^_transient_(?:timeout_)?/', '', $row->option_name);
                if ($name !== $row->option_name) {
                    delete_transient($name);
                }
                delete_option($row->option_name);
            }
        }
    }
}
