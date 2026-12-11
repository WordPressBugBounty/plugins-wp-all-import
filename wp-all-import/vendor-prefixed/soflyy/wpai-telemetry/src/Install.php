<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Install
{
    const OPTION = 'wpai_telemetry_install';

    // Shared across prefixed bundles, even when /try changes the install id first.
    const STATE_ID_OPTION = 'wpai_telemetry_install_state_id';

    private static $current = [];

    public static function id()
    {
        return self::load()['id'];
    }

    public static function siteUrl()
    {
        return self::normalizeUrl(site_url());
    }

    public static function normalizeUrl($url)
    {
        $url = strtolower(trim((string) $url));
        $url = preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $url);
        $url = preg_replace('#^www\.#', '', $url);
        $url = preg_replace('#[?\#].*$#', '', $url);

        return rtrim($url, '/');
    }

    public static function reset()
    {
        self::$current = [];
    }

    private static function load()
    {
        $blog = get_current_blog_id();
        if (isset(self::$current[$blog])) {
            return self::$current[$blog];
        }

        $url = self::siteUrl();
        $stored = get_option(self::OPTION);

        if (is_array($stored) && !empty($stored['id']) && preg_match('/^[a-f0-9]{32}$/', $stored['id'])) {
            if (!isset($stored['url']) || $stored['url'] === $url || $url === '') {
                self::$current[$blog] = $stored;
                self::adoptState($stored);

                return $stored;
            }

            $fresh = self::fresh($url, $stored['id']);
            self::$current[$blog] = $fresh;
            update_option(self::OPTION, $fresh, true);
            self::adoptState($fresh);
            do_action('wpai_telemetry_install_regenerated', $fresh['id'], $stored['id'], isset($stored['url']) ? $stored['url'] : '');

            return $fresh;
        }

        $fresh = self::fresh($url, null);
        // add_option, so two plugins booting in the same request can't each write a
        // different id: the second add fails and we read the first one back.
        if (!add_option(self::OPTION, $fresh, '', true)) {
            $again = get_option(self::OPTION);
            if (is_array($again) && !empty($again['id'])) {
                self::$current[$blog] = $again;
                self::adoptState($again);

                return $again;
            }
            update_option(self::OPTION, $fresh, true);
        }

        self::$current[$blog] = $fresh;
        self::adoptState($fresh);

        return $fresh;
    }

    /** Reset install-owned data before callbacks can enqueue or deliver new events. */
    private static function adoptState(array $install)
    {
        $owner = get_option(self::STATE_ID_OPTION);
        if ($owner === $install['id']) {
            return;
        }
        if ($owner || !empty($install['previous_id'])) {
            global $wpdb;
            // Query every product, including inactive plugins.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('wpai_telemetry_') . '%'
            ));
            Environment::isHostedDemo(); // Discard a marker inherited from another host.
            $tryIsCurrent = get_option('wpai_telemetry_try_install_id') === $install['id'];
            foreach ((array) $rows as $row) {
                $name = $row->option_name;
                if (strpos($name, 'wpai_telemetry_q_') === 0) {
                    $event = maybe_unserialize($row->option_value);
                    if (!is_array($event) || ($event['properties']['install_id'] ?? null) !== $install['id']) {
                        delete_option($name);
                    }
                } elseif ($name === Client::STATE_OPTION) {
                    // Version describes installed software, not per-install events.
                    $state = [];
                    foreach ((array) maybe_unserialize($row->option_value) as $product => $value) {
                        if (is_array($value) && isset($value['version'])) {
                            $state[$product] = ['version' => $value['version']];
                        }
                    }
                    wp_cache_delete($name, 'options');
                    update_option($name, $state, false);
                } elseif (strpos($name, 'wpai_telemetry_try_completed_') === 0) {
                    $marker = maybe_unserialize($row->option_value);
                    if (!is_array($marker) || ($marker['install_id'] ?? null) !== $install['id']) {
                        delete_option($name);
                    }
                } elseif (!$tryIsCurrent && strpos($name, 'wpai_telemetry_try_') === 0
                    && $name !== 'wpai_telemetry_try_template') {
                    // If /try already adopted this id, its visitor/flags belong
                    // to the new demo. Otherwise they still belong to the parent.
                    delete_option($name);
                }
            }
            // Keep opt_in (the owner's choice, especially a Pro no) and backfills
            // (the original owns that history).
        }
        update_option(self::STATE_ID_OPTION, $install['id'], false);
    }

    private static function fresh($url, $previousId)
    {
        return [
            'id' => bin2hex(random_bytes(16)),
            'url' => $url,
            'previous_id' => $previousId,
        ];
    }
}
