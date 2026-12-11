<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Environment
{
    /** Hosts that are never a customer's production site. */
    const STAGING_PATTERNS = [
        '/(^|\.)(localhost|local|test|invalid|example)$/',
        '/^(staging|stage|dev|develop|development|test|testing|qa|uat)[\.-]/',
        '/[\.-](staging|stage|dev|test)\./',
        '/\.(wpengine|wpenginepowered)\.com$/',
        '/\.(kinsta\.cloud|flywheelstaging\.com|pantheonsite\.io|cloudwaysapps\.com|instawp\.xyz|instawp\.co|import\.luxury|tastewp\.com|wpsandbox\.pro|lndo\.site|ddev\.site)$/',
        '/^\d{1,3}(\.\d{1,3}){3}(:\d+)?$/',
    ];

    /** Bind a /try template marker to this site's current host. */
    public static function markHostedDemo($template)
    {
        $host = self::host();
        if (is_string($template) && trim($template) !== '' && $host !== '') {
            update_option('wpai_telemetry_try_template', ['template' => trim($template), 'host' => $host], false);
        }
    }

    /** Public sandbox hostnames alone never grant consent. */
    public static function isHostedDemo()
    {
        $marker = get_option('wpai_telemetry_try_template');
        $marked = is_array($marker) && !empty($marker['template'])
            && is_string($marker['template']) && trim($marker['template']) !== ''
            && !empty($marker['host']) && $marker['host'] === self::host();
        if ($marker && !$marked) {
            delete_option('wpai_telemetry_try_template');
        }

        return $marked;
    }

    private static function host()
    {
        $host = parse_url('https://' . Install::siteUrl(), PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /** The website visitor who launched this /try demo, as its launcher recorded it for this host. */
    private static function demoVisitor()
    {
        $identity = get_option('wpai_try_identity');
        $visitor = is_array($identity) && isset($identity['host'], $identity['ph_visitor']) && $identity['host'] === self::host()
            ? $identity['ph_visitor'] : null;

        return is_string($visitor) && strlen($visitor) <= 100 ? $visitor : null;
    }

    /**
     * One environment report per site and day, whichever WPAI/WPAE plugin gets
     * there first: they would all describe the same site.
     */
    public static function claimDailyReport()
    {
        $claim = ['day' => gmdate('Y-m-d'), 'install_id' => Install::id()];
        if (get_option('wpai_telemetry_environment_day') === $claim) {
            return false;
        }
        update_option('wpai_telemetry_environment_day', $claim, false);

        return true;
    }

    public static function tags()
    {
        $type = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
        $normalized = Install::siteUrl();
        $slash = strpos($normalized, '/');
        $host = $slash === false ? $normalized : substr($normalized, 0, $slash);
        $path = $slash === false ? '' : substr($normalized, $slash);

        return [
            'is_test' => defined('WPAI_TELEMETRY_IS_TEST') && WPAI_TELEMETRY_IS_TEST,
            'is_demo' => self::isHostedDemo(),
            'is_staging' => in_array($type, ['staging', 'development', 'local'], true)
                || self::looksLikeStaging($host)
                || (bool) preg_match('#/(staging|stage|stg|dev|development|test|testing|qa|uat|preview)(-?[0-9]+)?(/|$)#', $path),
            'environment' => $type,
        ] + (self::isHostedDemo() && self::demoVisitor() !== null ? ['demo_visitor' => self::demoVisitor()] : []);
    }

    public static function common()
    {
        global $wp_version;

        return [
            'wp_version' => isset($wp_version) ? (string) $wp_version : null,
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
        ];
    }

    public static function report()
    {
        global $wpdb;

        $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
        $parent = $theme ? $theme->parent() : null;
        $active = (array) get_option('active_plugins', []);
        if (function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }

        $active = array_values(array_unique($active));
        if (!function_exists('get_plugins') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugins = function_exists('get_plugins') ? get_plugins() : [];
        $versions = [];
        foreach ($active as $basename) {
            $versions[$basename] = isset($plugins[$basename]['Version']) ? (string) $plugins[$basename]['Version'] : null;
        }

        return [
            'mysql_version' => isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'db_version') ? $wpdb->db_version() : null,
            'db_server_info' => isset($wpdb) && is_object($wpdb) && method_exists($wpdb, 'db_server_info') ? self::dbFlavour($wpdb->db_server_info()) : null,
            'is_multisite' => function_exists('is_multisite') && is_multisite(),
            'locale' => function_exists('get_locale') ? get_locale() : null,
            'theme' => $theme ? $theme->get_stylesheet() : null,
            'theme_version' => $theme ? $theme->get('Version') : null,
            'theme_parent' => $parent ? $theme->get_template() : null,
            'theme_parent_version' => $parent ? $parent->get('Version') : null,
            'active_plugin_count' => count($active),
            'active_plugins' => array_values(array_unique(array_map(function ($basename) {
                return dirname($basename) === '.' ? basename($basename, '.php') : dirname($basename);
            }, $active))),
            'active_plugin_versions' => $versions ?: new \stdClass(),
            'woocommerce_version' => defined('WC_VERSION') ? WC_VERSION : null,
            'memory_limit' => ini_get('memory_limit'),
            'wp_memory_limit' => defined('WP_MEMORY_LIMIT') ? WP_MEMORY_LIMIT : null,
            'max_execution_time' => (int) ini_get('max_execution_time'),
            'server_software' => isset($_SERVER['SERVER_SOFTWARE']) ? (string) $_SERVER['SERVER_SOFTWARE'] : null,
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'object_cache' => function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache(),
        ];
    }

    public static function looksLikeStaging($host)
    {
        foreach (self::STAGING_PATTERNS as $pattern) {
            if (preg_match($pattern, $host)) {
                return true;
            }
        }

        return false;
    }

    private static function dbFlavour($info)
    {
        return stripos((string) $info, 'mariadb') !== false ? 'mariadb' : 'mysql';
    }
}
