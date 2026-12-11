<?php
// Minimal in-memory WordPress: enough of the options, hooks, cron and HTTP APIs for
// the package to run without a site.

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/diagnostics.php';
define('WP_PLUGIN_DIR', __DIR__ . '/.plugins');

final class WP
{
    public static $options = [];
    public static $siteUrl;
    public static $userScans = 0;
    public static $filters = [];
    public static $cron = [];
    public static $requests = [];
    public static $logs = [];
    public static $cachedOptions = [];
    public static $plugins = [];
    public static $transients = [];
    public static $sites = [];
    public static $blogStack = [];
    public static $blog = 1;
    /** @var callable|null returns ['code' => int] or WP_Error */
    public static $respond;

    public static function ack()
    {
        $request = end(self::$requests);
        return ['code' => 202, 'body' => json_encode([
            'accepted' => count($request['body']['events']), 'duplicates' => 0, 'rejected' => [],
        ])];
    }

    public static function reset()
    {
        self::$siteUrl = null;
        self::$userScans = 0;
        $_POST = [];
        self::$options = ['siteurl' => 'https://Example.com/'];
        self::$filters = [];
        self::$cron = [];
        self::$requests = [];
        self::$logs = [];
        self::$cachedOptions = [];
        self::$plugins = [];
        unset($_SERVER['SERVER_SOFTWARE']);
        self::$transients = [];
        self::$sites = [];
        self::$blogStack = [];
        self::$blog = 1;
        self::$respond = null;
    }
}

class WP_Error
{
}

class wpdb_stub
{
    public $options = 'wp_options';

    public function esc_like($text) { return addcslashes($text, '_%\\'); }

    public function prepare($sql, ...$args) {
        $i = 0;
        return preg_replace_callback('/%[sd]/', function ($match) use ($args, &$i) {
            $value = $args[$i++];
            return $match[0] === '%d' ? (string) (int) $value : "'" . (string) $value . "'";
        }, $sql);
    }

    public function get_var($sql)
    {
        if (preg_match("/WHERE option_name = '([^']+)'/", $sql, $m)) {
            return WP::$options[$m[1]] ?? null;
        }
        if (preg_match("/COUNT\\(\\*\\).*LIKE '(.*)%'/", $sql, $m)) {
            return count($this->matching($m[1]));
        }
        return WP::$options['siteurl'] ?? null;
    }

    public function get_results($sql)
    {
        preg_match("/LIKE '(.*)%'/", $sql, $m);
        $rows = $this->matching($m[1]);
        if (preg_match('/LIMIT (\\d+)/', $sql, $l)) {
            $rows = array_slice($rows, 0, (int) $l[1]);
        }
        return $rows;
    }

    private function matching($escaped)
    {
        $prefix = stripslashes($escaped);
        $rows = [];
        foreach (WP::$options as $name => $value) {
            if (strpos($name, $prefix) === 0) {
                $rows[] = (object) ['option_name' => $name, 'option_value' => $value];
            }
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new wpdb_stub();
$GLOBALS['wp_version'] = '6.8';

function get_option($name, $default = false) { return WP::$cachedOptions[$name] ?? (array_key_exists($name, WP::$options) ? WP::$options[$name] : $default); }
function wp_cache_delete($key, $group = '') { if ($group === 'options') { unset(WP::$cachedOptions[$key]); } return true; }
function plugin_basename($file) { return str_replace(WP_PLUGIN_DIR . '/', '', $file); }
function get_plugins() { return WP::$plugins; }
function wp_get_theme() { return null; }
function get_users($args) { WP::$userScans++; throw new RuntimeException('Uninstall must not scan users'); }
function delete_transient($key) { unset(WP::$transients[$key]); delete_option('_transient_' . $key); delete_option('_transient_timeout_' . $key); }
function is_multisite() { return !empty(WP::$sites); }
function get_current_blog_id() { return WP::$blog; }
function get_sites($args) { return array_keys(WP::$sites); }
function switch_to_blog($id) {
    WP::$blogStack[] = [WP::$blog, WP::$options, WP::$cron];
    WP::$blog = $id;
    WP::$options = WP::$sites[$id]['options'];
    WP::$cron = WP::$sites[$id]['cron'];
}
function restore_current_blog() {
    WP::$sites[WP::$blog] = ['options' => WP::$options, 'cron' => WP::$cron];
    [WP::$blog, WP::$options, WP::$cron] = array_pop(WP::$blogStack);
}
function add_option($name, $value = '', $deprecated = '', $autoload = null) { if (array_key_exists($name, WP::$options)) { return false; } WP::$options[$name] = $value; return true; }
function update_option($name, $value, $autoload = null) { WP::$options[$name] = $value; return true; }
function delete_option($name) { unset(WP::$options[$name]); return true; }
function get_site_option($name, $default = false) { return get_option($name, $default); }
function add_filter($hook, $cb, $priority = 10, $args = 1) { WP::$filters[$hook][] = [$cb, $args]; return true; }
function add_action($hook, $cb, $priority = 10, $args = 1) { return add_filter($hook, $cb, $priority, $args); }
function apply_filters($hook, $value, ...$args) { foreach (WP::$filters[$hook] ?? [] as [$cb, $n]) { $value = $cb(...array_slice(array_merge([$value], $args), 0, $n)); } return $value; }
function do_action($hook, ...$args) { foreach (WP::$filters[$hook] ?? [] as [$cb, $n]) { $cb(...array_slice($args, 0, $n)); } }
function register_activation_hook($file, $cb) { add_action('activate_' . plugin_basename($file), $cb); }
function register_deactivation_hook($file, $cb) { add_action('deactivate_' . plugin_basename($file), $cb); }
function wp_next_scheduled($hook, $args = []) { return WP::$cron[$hook] ?? false; }
function wp_schedule_event($ts, $rec, $hook, $args = []) { WP::$cron[$hook] = $ts; return true; }
function wp_schedule_single_event($ts, $hook, $args = []) { WP::$cron[$hook] = $ts; return true; }
function wp_unschedule_hook($hook) { unset(WP::$cron[$hook]); }
function wp_get_environment_type() { return 'production'; }
function maybe_unserialize($v) { return $v; }
function wp_json_encode($v) { return json_encode($v); }
function site_url() { return WP::$siteUrl ?? WP::$options['siteurl']; }
function is_wp_error($v) { return $v instanceof WP_Error; }
function add_query_arg($args, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($args); }
function wp_remote_post($url, $args) {
    WP::$requests[] = ['url' => $url, 'headers' => $args['headers'] ?? [], 'body' => is_array($args['body']) ? $args['body'] : json_decode($args['body'], true), 'args' => $args];
    return WP::$respond ? (WP::$respond)() : (is_array($args['body']) ? [] : WP::ack());
}
function wp_remote_retrieve_response_code($r) { return $r['code']; }

function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
