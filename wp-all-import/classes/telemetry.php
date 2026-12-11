<?php

use Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry\Client;
use Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry\ErrorInfo;
use Wpai\Telemetry\ErrorText;
use Wpai\Telemetry\Events;

class PMXI_Telemetry {

    const PRODUCT = 'wpai';
    const RUNS_OPTION = 'wpai_telemetry_runs_wpai';

    private static $instance;
    private $client;
    private $active_run;
    private $woo;

    public static function boot() {
        try {
            if (self::$instance || !class_exists(Client::class)) {
                return;
            }
            self::$instance = new self();
        } catch (\Throwable $e) {
        }
    }

    private function __construct() {
        $this->client = Client::boot(array(
            'product' => self::PRODUCT,
            'edition' => 'free',
            'plugin_version' => PMXI_VERSION,
            'version_options' => array('pmxi_is_migrated'),
            'plugin_file' => PMXI_Plugin::FILE,
        ));
        $this->hook('init', 'register_backfill', 30);
        $this->hook('wpai_telemetry_daily_wpai', 'inventory');
        $this->hook('pmxi_before_xml_import', 'watch');
        $this->hook('pmxi_after_xml_import', 'completed', 10, 2);
        $this->hook('pmxi_import_failed', 'failed', 10, 3);
        $this->hook('admin_notices', 'notice');
        $this->hook('admin_post_pmxi_telemetry', 'save_consent');
        $this->hook('admin_footer', 'links');
    }

    private function hook($hook, $method, $priority = 10, $args = 1) {
        add_action($hook, function () use ($method) {
            $this->attempt($method, func_get_args());
        }, $priority, $args);
    }

    private function attempt($method, $args = array()) {
        try {
            return call_user_func_array(array($this, $method), $args);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function created($record) {
        if (self::$instance) {
            self::$instance->attempt('track_created', array($record));
        }
    }

    public static function deleted($id) {
        if (self::$instance) {
            self::$instance->attempt('delete_run', array((int) $id));
        }
    }

    private function delete_run($id) {
        $runs = (array) get_option(self::RUNS_OPTION, array());
        unset($runs[$id]);
        if ($runs) {
            update_option(self::RUNS_OPTION, $runs, false);
        } else {
            delete_option(self::RUNS_OPTION);
        }
        $this->woo()->discard($id);
        if ($this->active_run === $id) {
            $this->active_run = null;
        }
    }

    public static function wizard_step_viewed($action, array $data = array(), $editing = false) {
        if (self::$instance) {
            self::$instance->attempt('track_wizard_step', array($action, $data, $editing));
        }
    }

    private function track_wizard_step($action, array $data, $editing) {
        \Wpai\Telemetry\Wizard::viewed($this->client, $action, $data, $editing);
    }

    public static function settings() {
        if (self::$instance && current_user_can('manage_options')) {
            require PMXI_Plugin::ROOT_DIR . '/views/admin/settings/telemetry.php';
        }
    }

    public static function watch_run($id) {
        if (self::$instance) {
            self::$instance->attempt('watch', array((int) $id));
        }
    }

    public static function failed_run($id, $error = 'The import could not finish.', $category = 'import_error') {
        if (self::$instance) {
            self::$instance->attempt('failed', array((int) $id, $error, $category));
        }
    }

    private function own_screen() {
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen selection; consent writes verify their own nonce.
        return strpos($page, 'pmxi-admin-') === 0;
    }

    private function save_consent() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to change usage tracking.', 'wp-all-import'), '', array('response' => 403));
        }
        check_admin_referer('pmxi-telemetry');
        $source = isset($_POST['source']) && $_POST['source'] === 'notice' ? 'notice' : 'settings';
        $allowed = isset($_POST['allowed']) && $_POST['allowed'] === '1';
        $this->client->setOptIn($allowed, $source);
        if (!$allowed) {
            delete_option(self::RUNS_OPTION);
        }
        wp_safe_redirect(wp_get_referer() ?: admin_url('admin.php?page=pmxi-admin-settings&tab=support'));
        exit;
    }

    private function notice() {
        if ($this->own_screen() && current_user_can('manage_options') && $this->client->shouldShowNotice()) {
            require PMXI_Plugin::ROOT_DIR . '/views/admin/telemetry-notice.php';
        }
    }

    private function links() {
        if (!$this->own_screen() || !$this->client->isEnabled()) {
            return;
        }
        $config = $this->client->linkArgs();
        $config['wpai_loc'] = 'wpai_admin';
        require PMXI_Plugin::ROOT_DIR . '/views/admin/telemetry-links.php';
    }

    private function trigger($record = null) {
        if (defined('WP_CLI') && WP_CLI) {
            return 'cli';
        }
        $action = isset($_GET['action']) && is_string($_GET['action']) ? sanitize_key(wp_unslash($_GET['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Classifies an existing run; never authorizes consent or starts a run.
        $cron = ($record && !empty($record->triggered)) || (function_exists('wp_doing_cron') && wp_doing_cron()) || in_array($action, array('processing', 'trigger'), true);
        if ($cron) {
            return $record && !empty($record->options['scheduling_enable']) ? 'scheduling' : 'cron';
        }
        return 'manual';
    }

    private function woo() {
        if (!$this->woo) {
            $this->woo = new \Wpai\Telemetry\WooCommerce($this->client);
        }
        return $this->woo;
    }

    private function watch($id) {
        if (!$id || !$this->client->isEnabled()) {
            return;
        }
        $record = $this->record($id);
        if ($record->isEmpty() || !empty($record->is_preview)) {
            return;
        }
        $runs = (array) get_option(self::RUNS_OPTION, array());
        $number = (int) $record->iteration + 1;
        $new_run = empty($runs[(int) $id]['started']) || !empty($runs[(int) $id]['ended']) || ($runs[(int) $id]['number'] ?? 0) !== $number;
        if ($new_run) {
            $runs[(int) $id] = array('started' => time(), 'trigger' => $this->trigger($record), 'number' => $number, 'ended' => false);
            update_option(self::RUNS_OPTION, $runs, false);
        }
        $this->woo()->watch($record, $number, $new_run);
        $this->active_run = (int) $id;
        static $registered = false;
        if (!$registered) {
            $registered = true;
            // Core's earlier fatal handler can terminate before our shutdown callback.
            add_filter('wp_php_error_message', function ($message, $error) {
                $this->attempt('fatal', array($error));
                return $message;
            }, 1, 2);
            register_shutdown_function(function () {
                $this->attempt('fatal', array(error_get_last()));
            });
        }
    }

    private function fatal($error) {
        if ($this->active_run && is_array($error) && isset($error['type'], $error['message'])
            && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) {
            $this->failed($this->active_run, new \ErrorException($error['message'], 0, $error['type'], $error['file'] ?? '', $error['line'] ?? 0), 'php_fatal');
        }
    }

    private function record($id) {
        $record = new PMXI_Import_Record();
        $record->getById((int) $id);
        return $record;
    }

    private function track_created($record) {
        if ($this->client->isEnabled()) {
            $via = !empty($record->parent_import_id) ? 'duplicate' : 'wizard';
            $this->client->track('import_created', Events::created($record->toArray(), $via), array(), null, 'pmxi_imports:' . $record->id);
        }
    }

    private function completed($id, $record) {
        $this->active_run = null;
        if (!empty($record->canceled) || !empty($record->failed) || !empty($record->is_preview)) {
            $this->woo()->discard($id);
            return;
        }
        if (!$this->client->isEnabled()) {
            $this->woo()->discard($id);
            return;
        }
        global $wpdb;
        $history = $wpdb->get_row($wpdb->prepare("SELECT id, date, time_run, type FROM {$wpdb->prefix}pmxi_history WHERE import_id = %d AND type IN ('manual', 'continue', 'processing', 'cli') ORDER BY id DESC LIMIT 1", $id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh run history from plugin-owned tables with prepared values; caching could miss completed runs.
        $runs = (array) get_option(self::RUNS_OPTION, array());
        $run = $runs[(int) $id] ?? array();
        if (!empty($run['ended']) && ($run['number'] ?? 0) === (int) $record->iteration) {
            return;
        }
        $props = Events::completed($record->toArray(), $run['trigger'] ?? $this->trigger($record), null, max(1, (int) $record->iteration), $this->addons());
        if ($history && is_numeric($history->time_run)) {
            $props['duration_s'] = max(0, (int) $history->time_run);
        } elseif (isset($run['started'])) {
            $props['duration_s'] = max(0, time() - $run['started']);
        }
        $props += $this->woo()->properties($record, max(1, (int) $record->iteration));
        $seed = $history ? $this->history_seed($history->id, (int) $record->iteration) : 'pmxi_run:' . $id . ':' . $record->iteration;
        $this->client->track('import_run_completed', $props, array(), $history ? strtotime($history->date . ' UTC') : null, $seed);
        $this->woo()->discard($id);
        $runs[(int) $id] = array('number' => (int) $record->iteration, 'ended' => true);
        update_option(self::RUNS_OPTION, $runs, false);
    }

    private function failed($id, $error = 'The import could not finish.', $category = 'import_error') {
        $this->active_run = null;
        $this->woo()->discard($id);
        if (!$this->client->isEnabled()) {
            return;
        }
        $record = $this->record($id);
        if ($record->isEmpty()) {
            return;
        }
        if (is_array($error)) {
            $error = implode(' ', array_filter($error, 'is_scalar'));
        }
        if ($error instanceof \Throwable && $category !== 'php_fatal') {
            $category = 'exception';
        }
        $failure = ErrorInfo::from($error, PMXI_Plugin::ROOT_DIR, $category);
        $failure['private']['error_raw'] = ErrorText::scrub($failure['private']['error_raw'], PMXI_Plugin::ROOT_DIR);
        if (!$error instanceof \Throwable) {
            $failure['properties']['error_observed_at'] = $failure['properties']['error_location'];
            unset($failure['properties']['error_location']);
        }
        $runs = (array) get_option(self::RUNS_OPTION, array());
        if (!empty($runs[(int) $id]['ended']) && ($runs[(int) $id]['number'] ?? 0) === (int) $record->iteration + 1) {
            return;
        }
        $props = Events::failed($record->toArray(), $runs[(int) $id]['trigger'] ?? $this->trigger($record));
        $this->client->track('import_run_failed', $props + $failure['properties'], $failure['private'], null, 'import_run:' . $id . ':' . ((int) $record->iteration + 1) . ':failed');
        $runs[(int) $id] = array('number' => (int) $record->iteration + 1, 'ended' => true);
        update_option(self::RUNS_OPTION, $runs, false);
    }

    private function addons() {
        $slugs = array();
        $active = (array) get_option('active_plugins', array());
        if (is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', array())));
        }
        foreach ($active as $plugin) {
            $slug = dirname($plugin);
            if (preg_match('/^(wpai-|wp-all-import-|woocommerce-xml-csv-)/', $slug)) {
                $slugs[] = sanitize_key($slug);
            }
        }
        return array_values(array_unique($slugs));
    }

    private function history_seed($id, $number) {
        // A continuation can reuse a history row for a later completed run.
        return 'pmxi_history:' . $id . ':completed:' . $number;
    }

    private function latest_completed_history($row) {
        if (!isset($row->latest_history_id, $row->iteration, $row->records_expected, $row->imported, $row->skipped)
            || (int) $row->id !== (int) $row->latest_history_id || (int) $row->iteration < 1
            || (int) $row->imported + (int) $row->skipped < (int) $row->records_expected) {
            return false;
        }
        foreach (array('processing', 'executing', 'triggered', 'canceled', 'failed') as $flag) {
            if (!isset($row->$flag) || (int) $row->$flag !== 0) {
                return false;
            }
        }
        return true;
    }

    private function completed_history($row, array $templates) {
        if (!in_array($row->type, array('manual', 'continue', 'processing', 'cli'), true)
            || !is_numeric($row->time_run) || (float) $row->time_run < 0) {
            return false;
        }
        if ($this->latest_completed_history($row)) {
            return true;
        }
        // Older manual summaries are indistinguishable from partial batches.
        // Cron's explicit final-summary prefix is written only at completion.
        $finished = array_filter($templates, function ($template) {
            return strpos($template, 'import finished & cron un-triggered<br>') === 0;
        }, ARRAY_FILTER_USE_KEY);
        return (bool) Events::historyCounters((string) $row->summary, $finished);
    }

    private function inventory() {
        if (!$this->client->isEnabled()) {
            return;
        }
        global $wpdb;
        $types = array();
        $feeds = array();
        $scheduled = 0;
        $cron = false;
        $automatic = false;
        // Join distinct trigger IDs once instead of querying history for every import.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current inventory from plugin-owned tables; cached counts would become stale after runs or edits.
        $imports = $wpdb->get_results("SELECT i.id, i.type, i.path, i.options, c.import_id AS cron_import_id
            FROM {$wpdb->prefix}pmxi_imports i
            LEFT JOIN (SELECT DISTINCT import_id FROM {$wpdb->prefix}pmxi_history WHERE type = 'trigger') c ON c.import_id = i.id");
        foreach ($imports as $row) {
            $options = maybe_unserialize($row->options);
            $source = Events::feedSource($row->type ?? '', $row->path ?? '', (array) $options);
            if ($source !== null) {
                $feeds[$source] = true;
            }
            $type = sanitize_key($options['custom_type'] ?? 'post');
            $types[$type] = ($types[$type] ?? 0) + 1;
            $auto = !empty($options['scheduling_enable']);
            $manual = !empty($row->cron_import_id);
            $scheduled += ($auto || $manual) ? 1 : 0;
            $automatic = $automatic || $auto;
            $cron = $cron || $manual;
        }
        $this->client->track('inventory_reported', array('distinct_feed_count' => count($feeds), 'import_count' => array_sum($types), 'imports_by_post_type' => (object) $types, 'scheduled_import_count' => $scheduled, 'scheduling_mode' => $automatic ? 'automatic' : ($cron ? 'cron' : 'none')));
    }

    private function templates() {
        $formats = array(
            '%d %s created %d updated %d skipped' => array('created', 'updated', 'skipped'),
            '%d %s created %d updated %d deleted %d skipped' => array('created', 'updated', 'deleted', 'skipped'),
            '%d %s created %d updated %d changed missing %d skipped' => array('created', 'updated', 'changed_missing', 'skipped'),
        );
        $translations = array(
            /* translators: 1: Created count, 2: Record type, 3: Updated count, 4: Skipped count. */
            '%d %s created %d updated %d skipped' => __('%d %s created %d updated %d skipped', 'wp-all-import'), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- Preserve the existing translated history templates verbatim for log parsing.
            /* translators: 1: Created count, 2: Record type, 3: Updated count, 4: Deleted count, 5: Skipped count. */
            '%d %s created %d updated %d deleted %d skipped' => __('%d %s created %d updated %d deleted %d skipped', 'wp-all-import'), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- Preserve the existing translated history templates verbatim for log parsing.
            /* translators: 1: Created count, 2: Record type, 3: Updated count, 4: Changed missing count, 5: Skipped count. */
            '%d %s created %d updated %d changed missing %d skipped' => __('%d %s created %d updated %d changed missing %d skipped', 'wp-all-import'), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- Preserve the existing translated history templates verbatim for log parsing.
        );
        foreach ($formats as $format => $fields) {
            $formats[$translations[$format]] = $fields;
            $formats['import finished & cron un-triggered<br>' . $format] = $fields;
        }
        return $formats;
    }

    private function register_backfill() {
        $this->client->backfillOnce('history_v1', function ($backfill) {
            global $wpdb;
            $after = 0;
            $templates = $this->templates();
            do {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read fresh run history from plugin-owned tables with prepared values; caching could miss completed runs.
                $rows = $wpdb->get_results($wpdb->prepare("SELECT h.id, h.import_id, h.date, h.time_run, h.type, h.summary,
                    i.type AS source_type, i.name, i.feed_type, i.options, i.path, i.xpath, i.iteration,
                    i.processing, i.executing, i.triggered, i.canceled, i.failed,
                    i.count AS records_expected, i.imported, i.skipped, latest.id AS latest_history_id
                    FROM {$wpdb->prefix}pmxi_history h
                    LEFT JOIN {$wpdb->prefix}pmxi_imports i ON h.import_id = i.id
                    LEFT JOIN (SELECT import_id, MAX(id) AS id FROM {$wpdb->prefix}pmxi_history
                        WHERE type IN ('manual', 'continue', 'processing', 'cli') GROUP BY import_id) latest
                        ON latest.import_id = h.import_id
                    WHERE h.id > %d AND h.time_run <> '' AND h.type IN ('manual', 'continue', 'processing', 'cli')
                    ORDER BY h.id ASC LIMIT 100", $after));
                foreach ($rows as $row) {
                    $after = (int) $row->id;
                    $timestamp = strtotime($row->date . ' UTC');
                    if (!$timestamp || $timestamp < 1 || !$this->completed_history($row, $templates)) {
                        continue;
                    }
                    $import = array('id' => $row->import_id, 'type' => $row->source_type, 'feed_type' => $row->feed_type, 'options' => maybe_unserialize($row->options));
                    foreach (array('name', 'path', 'xpath') as $field) {
                        if (isset($row->$field)) {
                            $import[$field] = $row->$field;
                        }
                    }
                    $import += Events::historyCounters((string) $row->summary, $templates);
                    if (isset($import['created'], $import['updated'], $import['skipped'])) {
                        $import['count'] = $import['created'] + $import['updated'] + $import['skipped'];
                    }
                    // Never substitute today's counters for an old run's missing counters.
                    $props = Events::completed($import, Events::trigger(false, false, $row->type), is_numeric($row->time_run) ? $row->time_run : null, null);
                    $number = $this->latest_completed_history($row) ? (int) $row->iteration : 'legacy';
                    if (!$backfill->add('import_run_completed', $props, $timestamp, $this->history_seed($row->id, $number))) {
                        return false;
                    }
                }
            } while (count($rows) === 100);
            return !$wpdb->last_error;
        });
    }
}
