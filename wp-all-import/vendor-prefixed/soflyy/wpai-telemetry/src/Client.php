<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Client
{
    const DEFAULT_ENDPOINT = 'https://update.wpallimport.com/telemetry/v1/events';

    const OPT_IN_OPTION = 'wpai_telemetry_opt_in';

    const STATE_OPTION = 'wpai_telemetry_state';

    const CRON_SCHEDULE = 'wpai_telemetry_5min';

    const BATCH_SIZE = 100;

    private static $instances = [];

    private static $consentChoices = [];

    private $enabled = [];

    private $disabledCleaned = [];

    private $config;

    private $queue;

    private $transport;

    private $backfills = [];

    public static function boot(array $config)
    {
        $product = isset($config['product']) ? (string) $config['product'] : '';
        if (!preg_match('/^[a-z0-9_]{2,40}$/', $product)) {
            throw new \InvalidArgumentException('wpai-telemetry: product must be a snake_case slug');
        }

        if (isset(self::$instances[$product])) {
            return self::$instances[$product];
        }

        if (isset($config['edition']) && !in_array($config['edition'], ['free', 'pro'], true)) {
            throw new \InvalidArgumentException('wpai-telemetry: edition must be free or pro');
        }

        $client = new self($config + [
            'edition' => 'pro',
            'plugin_version' => '',
            'license_key' => null,
            'plugin_file' => null,
            'version_options' => [],
        ]);
        $client->register();

        return self::$instances[$product] = $client;
    }

    public static function get($product)
    {
        return isset(self::$instances[$product]) ? self::$instances[$product] : null;
    }

    /** For tests. */
    public static function forget()
    {
        self::$instances = [];
        self::$consentChoices = [];
    }

    /** Called by the host plugin's guarded uninstall.php, without booting a client. */
    public static function uninstall($product, $pluginFile)
    {
        Uninstall::run($product, $pluginFile);
    }

    private function __construct(array $config)
    {
        $this->config = $config;
        $this->captureInitialVersion();
        $this->queue = new Queue($config['product']);
        $this->transport = new Transport();
    }

    public function product()
    {
        return $this->config['product'];
    }

    private function initialVersionOption()
    {
        return 'wpai_telemetry_initial_' . $this->product();
    }

    private function captureInitialVersion()
    {
        if (!$this->config['version_options'] || get_option($this->initialVersionOption(), null) !== null) {
            return;
        }
        $baseline = ['installed' => false, 'from_version' => 'unknown'];
        $missing = new \stdClass();
        foreach ($this->config['version_options'] as $option) {
            $previous = get_option($option, $missing);
            if ($previous !== $missing) {
                $baseline['installed'] = true;
                // Malformed native metadata must not become an event payload.
                if (is_string($previous) && preg_match('/^[0-9][a-zA-Z0-9.+_-]{0,79}$/D', $previous)) {
                    $baseline['from_version'] = $previous;
                }
                break;
            }
        }
        // Local version metadata only, captured before migrations even when
        // consent/licensing is deferred. No event or install identity is created.
        add_option($this->initialVersionOption(), $baseline, '', false);
    }

    public function edition()
    {
        return $this->config['edition'];
    }

    /** Request-cached consent for collection, including per-record observers. */
    public function isEnabled()
    {
        $blog = get_current_blog_id();
        $enabled = $this->isAllowed();
        $filtered = (bool) apply_filters('wpai_telemetry_enabled', $enabled, $this->product());
        $enabled = $enabled && $filtered;
        if (!empty($this->enabled[$blog]) && !$enabled) {
            $this->cleanDisabled();
        }
        if ($enabled) {
            $this->disabledCleaned[$blog] = false;
        }
        $this->enabled[$blog] = $enabled;

        return $enabled;
    }

    private function refreshEnabled()
    {
        // Resolve clones before reading a queued batch or writing a new event.
        if (get_option(Install::OPTION)) {
            Install::id();
        }
        self::consentChoices(true);

        return $this->isEnabled();
    }

    private function cleanDisabled()
    {
        $blog = get_current_blog_id();
        if (!empty($this->disabledCleaned[$blog])) {
            return;
        }
        $this->disabledCleaned[$blog] = true;
        $this->queue->clear();
        $this->unschedule();
        if (!empty($this->state()['opt_in_reported'])) {
            $this->saveState(['opt_in_reported' => false]);
        }
    }

    public function installId()
    {
        return Install::id();
    }

    public function track($event, array $properties = [], array $private = [], $timestamp = null, $uuidSeed = null)
    {
        if (!$this->isEnabled() || (Environment::isHostedDemo() && $event === 'telemetry_opted_in')) {
            return false;
        }

        $this->syncOptIn('shared');
        $event = $this->build($event, $properties, $private, $timestamp, $uuidSeed);
        if (!$this->enqueue($event)) {
            return false;
        }
        $this->ensureScheduled();

        return true;
    }

    public function flush($maxBatches = 5, $timeout = 5)
    {
        if (!$this->refreshEnabled()) {
            $this->cleanDisabled();
            return 0;
        }
        $this->syncOptIn('shared');
        $state = $this->state();
        if (!empty($state['retry_after']) && $state['retry_after'] > time()) {
            return 0;
        }

        $sent = 0;
        // A bounded number of batches per run, so a long queue can't hold a cron
        // request open; the rest goes in five minutes.
        for ($i = 0; $i < $maxBatches; $i++) {
            if (!$this->isEnabled()) {
                return $sent;
            }
            $batch = $this->queue->peek(self::BATCH_SIZE);
            if (!$batch) {
                break;
            }

            $result = $this->send(array_values($batch), true, $timeout);
            if ($result === Transport::RETRY) {
                $failures = isset($state['failures']) ? (int) $state['failures'] + 1 : 1;
                $this->saveState(['failures' => $failures, 'retry_after' => time() + min(3600, 60 * (2 ** min($failures, 6)))]);

                return $sent;
            }

            // Acknowledged, or refused for good (a 4xx other than 429): either way the
            // batch is done. Re-sending a refused batch would only be refused again.
            $this->queue->drop(array_keys($batch));
            if ($result === Transport::OK) {
                $sent += count($batch);
            }
        }

        $this->saveState(['failures' => 0, 'retry_after' => 0]);

        return $sent;
    }

    /** Install association only; link clicks never identify a browser. */
    public function linkArgs()
    {
        return $this->isEnabled() ? ['wpai_iid' => Install::id()] : [];
    }

    public function link($url, $location = '')
    {
        $args = $this->linkArgs();
        if (!$args) {
            return $url;
        }
        if ($location !== '') {
            $args['wpai_loc'] = $location;
        }

        return add_query_arg(array_map('rawurlencode', $args), $url);
    }

    public function backfillOnce($key, callable $producer)
    {
        if (!$this->isEnabled()) {
            return;
        }

        $this->syncOptIn('shared');
        $done = (array) get_option('wpai_telemetry_backfills', []);
        $id = $this->config['product'] . ':' . $key;
        if (!empty($done[$id])) {
            return;
        }

        $this->backfills[get_current_blog_id()][$key] = $producer;
        if (!wp_next_scheduled($this->hook('backfill'), [$key])) {
            wp_schedule_single_event(time() + 60, $this->hook('backfill'), [$key]);
        }
    }

    /** @internal cron callback */
    public function runBackfill($key)
    {
        $blog = get_current_blog_id();
        if (!$this->refreshEnabled()) {
            $this->cleanDisabled();
            return;
        }
        if (!isset($this->backfills[$blog][$key])) {
            return;
        }

        $sink = new Backfill($this, function (array $events) {
            return $this->send($events) !== Transport::RETRY;
        });
        $ok = call_user_func($this->backfills[$blog][$key], $sink);
        if ($ok !== false && $sink->finish() && $this->isEnabled()) {
            $done = (array) get_option('wpai_telemetry_backfills', []);
            $done[$this->config['product'] . ':' . $key] = gmdate('c');
            update_option('wpai_telemetry_backfills', $done, false);
            unset($this->backfills[$blog][$key]);
        }
    }

    /** @internal */
    public function build($event, array $properties, array $private, $timestamp = null, $uuidSeed = null)
    {
        $event = (string) $event;
        $installId = Install::id();

        return [
            'uuid' => $uuidSeed !== null ? Uuid::v5($installId . ':' . $uuidSeed) : Uuid::v4(),
            'event' => $event,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $timestamp !== null ? (int) $timestamp : time()),
            'properties' => array_merge(
                Environment::common(),
                Environment::tags(),
                [
                    'product' => $this->config['product'],
                    'edition' => $this->config['edition'],
                    'plugin_version' => (string) $this->config['plugin_version'],
                    'install_id' => $installId,
                ],
                $properties
            ),
            'private' => $private ?: new \stdClass(),
        ];
    }

    /** Off in every edition until someone answers yes; a hosted demo is always on. */
    public function isAllowed()
    {
        return Environment::isHostedDemo() || self::isOptedIn();
    }

    /** Whether anyone chose, in any WPAI/WPAE plugin. */
    public static function hasChoice()
    {
        return array_key_exists('_shared', self::consentChoices());
    }

    /** The host plugin checks its own admin screen and manage_options capability. */
    public function shouldShowNotice()
    {
        return !Environment::isHostedDemo() && !self::hasChoice();
    }

    /** True only for an explicit yes, made in any WPAI/WPAE plugin. */
    public static function isOptedIn()
    {
        return !empty(self::consentChoices()['_shared']['allowed']);
    }

    private static function consentChoices($refresh = false)
    {
        $blog = get_current_blog_id();
        if (!$refresh) {
            if (!isset(self::$consentChoices[$blog])) {
                self::$consentChoices[$blog] = (array) get_option(self::OPT_IN_OPTION, []);
            }

            return self::$consentChoices[$blog];
        }
        global $wpdb;

        // Bypass stale option caches only before persistence or delivery.
        $all = maybe_unserialize($wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::OPT_IN_OPTION
        )));
        self::$consentChoices[$blog] = is_array($all) ? $all : [];

        return self::$consentChoices[$blog];
    }

    private static function saveConsentChoices(array $all)
    {
        // update_option() also consults the cache when comparing the old value.
        wp_cache_delete(self::OPT_IN_OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        update_option(self::OPT_IN_OPTION, $all, false);
        self::$consentChoices[get_current_blog_id()] = $all;
    }

    public function setOptIn($allowed, $source)
    {
        if (Environment::isHostedDemo()) {
            return;
        }
        $was = $this->isAllowed();
        self::saveConsentChoices(['_shared' => ['allowed' => (bool) $allowed, 'at' => gmdate('c'), 'source' => $source]]);

        if (!$was && $allowed) {
            $this->saveState(['opt_in_reported' => false]);
            if ($this->isEnabled()) {
                $this->syncOptIn($source);
            }
        }
        if (!$allowed) {
            $this->cleanDisabled();
        }
    }

    /** Each product reports an explicit yes once, even with another bundle. */
    private function syncOptIn($source)
    {
        if (Environment::isHostedDemo()) {
            return;
        }
        // Regeneration resets once-only state and its callback may report yes.
        // Resolve it before reading or marking opt_in_reported.
        Install::id();
        if (!self::isOptedIn() || !empty($this->state()['opt_in_reported'])) {
            return;
        }
        // Mark before building: install-id regeneration may itself call track().
        $this->saveState(['opt_in_reported' => true]);
        if (!$this->enqueue($this->build('telemetry_opted_in', ['source' => $source], []))
            || (Environment::claimDailyReport() && !$this->enqueue($this->build('environment_reported', Environment::report(), [])))) {
            return;
        }
        $this->ensureScheduled();
    }

    private function enqueue(array $event)
    {
        // Building an event can invoke plugin callbacks. Recheck immediately
        // before each insert, including first-sync rows.
        if (!$this->refreshEnabled()) {
            return false;
        }
        $this->queue->push($event);

        return true;
    }

    private function guard(callable $callback)
    {
        return static function (...$args) use ($callback) {
            try {
                return $callback(...$args);
            } catch (\Throwable $e) {
                // Filters keep their input; action return values are ignored.
                return $args[0] ?? null;
            }
        };
    }

    private function register()
    {
        add_filter('cron_schedules', $this->guard([__CLASS__, 'cronSchedules']));
        add_action($this->hook('flush'), $this->guard([$this, 'flush']));
        add_action($this->hook('daily'), $this->guard([$this, 'daily']));
        add_action($this->hook('backfill'), $this->guard([$this, 'runBackfill']));

        add_action('wpai_telemetry_install_regenerated', $this->guard(function ($id, $previousId, $previousUrl) {
            $this->track('install_id_regenerated', ['previous_install_id' => $previousId], ['previous_url' => $previousUrl]);
        }), 10, 3);

        if (!empty($this->config['plugin_file'])) {
            register_activation_hook($this->config['plugin_file'], $this->guard([$this, 'activated']));
            register_deactivation_hook($this->config['plugin_file'], $this->guard([$this, 'deactivated']));
        }

        add_action('init', $this->guard([$this, 'onInit']), 20);
    }

    /** @internal */
    public function onInit()
    {
        if (get_option(Install::OPTION)) {
            Install::id();
        }
        if (!$this->isEnabled()) {
            return;
        }

        $this->syncOptIn('shared');
        // Reading the id here is what notices a clone: the first request on the copy
        // regenerates it and queues install_id_regenerated through the action above.
        Install::id();

        $state = $this->state();
        $version = (string) $this->config['plugin_version'];
        if (!empty($state['version']) && $state['version'] !== $version) {
            $this->track('plugin_updated', ['from_version' => $state['version'], 'to_version' => $version]);
        } elseif (empty($state['version'])) {
            $baseline = get_option($this->initialVersionOption(), []);
            if (!empty($baseline['installed'])) {
                $this->track('plugin_updated', [
                    'from_version' => $baseline['from_version'],
                    'to_version' => $version,
                    'first_telemetry_version' => true,
                ], [], null, 'first_telemetry_version:' . $baseline['from_version'] . ':' . $version);
            }
        }
        if (empty($state['version']) || $state['version'] !== $version) {
            $this->saveState(['version' => $version]);
        }

        $this->ensureScheduled();
    }

    /** @internal */
    public function activated()
    {
        $this->track('plugin_activated');
    }

    /** @internal */
    public function deactivated()
    {
        if ($this->isEnabled()) {
            // Best effort only: the admin request must not wait for ingest or
            // flush a backlog. Keep ordinary queued events for reactivation.
            $this->send([$this->build('plugin_deactivated', [], [])], false);
        }
        $this->unschedule();
    }

    /** @internal daily cron: the site's environment (once, whichever plugin runs first), then whatever the plugin adds (inventory) */
    public function daily()
    {
        if (!$this->refreshEnabled()) {
            $this->cleanDisabled();

            return;
        }

        if (Environment::claimDailyReport()) {
            $this->track('environment_reported', Environment::report());
        }
        do_action('wpai_telemetry_daily_' . $this->config['product'], $this);
    }

    public static function cronSchedules($schedules)
    {
        if (!isset($schedules[self::CRON_SCHEDULE])) {
            $schedules[self::CRON_SCHEDULE] = ['interval' => 300, 'display' => 'Every 5 minutes (WP All Import telemetry)'];
        }

        return $schedules;
    }

    private function ensureScheduled()
    {
        if (!wp_next_scheduled($this->hook('flush'))) {
            wp_schedule_event(time() + 60, self::CRON_SCHEDULE, $this->hook('flush'));
        }
        if (!wp_next_scheduled($this->hook('daily'))) {
            // The first daily report goes out with the first flush.
            wp_schedule_event(time() + 30, 'daily', $this->hook('daily'));
        }
    }

    private function unschedule()
    {
        foreach (['flush', 'daily', 'backfill'] as $job) {
            wp_unschedule_hook($this->hook($job));
        }
    }

    /** Cron hooks are separate from the public daily action to avoid recursion. */
    private function hook($name)
    {
        return 'wpai_telemetry_cron_' . $name . '_' . $this->config['product'];
    }

    private function send(array $events, $blocking = true, $timeout = 5)
    {
        // Consent can change while a producer or a previous batch is running.
        if (!$this->isEnabled()) {
            return Transport::RETRY;
        }
        $context = [
            'install_id' => Install::id(),
            'site_url' => Install::siteUrl(),
            'product' => $this->config['product'],
            'edition' => $this->config['edition'],
            'plugin_version' => (string) $this->config['plugin_version'],
        ];
        $key = $this->licenseKey();
        $auth = $this->edition() === 'pro' && $key !== ''
            ? ['X-WPAI-License' => $key, 'X-WPAI-Product' => $this->product()]
            : ['X-WPAI-Install' => Install::id()];
        $endpoint = self::endpoint();
        if (!$this->refreshEnabled()) {
            return Transport::RETRY;
        }

        return $this->transport->post($endpoint, $auth, $context, $events, $blocking, $timeout);
    }

    public static function endpoint()
    {
        $endpoint = defined('WPAI_TELEMETRY_ENDPOINT') && WPAI_TELEMETRY_ENDPOINT ? WPAI_TELEMETRY_ENDPOINT : self::DEFAULT_ENDPOINT;

        $filtered = (string) apply_filters('wpai_telemetry_endpoint', $endpoint);

        return self::secureEndpoint($filtered) ? $filtered : self::DEFAULT_ENDPOINT;
    }

    private static function secureEndpoint($url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme === 'https'
            || ($scheme === 'http' && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true));
    }

    private function licenseKey()
    {
        $source = $this->config['license_key'];
        $key = is_callable($source) ? call_user_func($source) : $source;

        return is_string($key) ? trim($key) : '';
    }

    private function state()
    {
        global $wpdb;
        $all = maybe_unserialize($wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE_OPTION
        )));

        return is_array($all) && isset($all[$this->config['product']]) ? (array) $all[$this->config['product']] : [];
    }

    private function saveState(array $changes)
    {
        global $wpdb;
        $all = maybe_unserialize($wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE_OPTION
        )));
        $all = is_array($all) ? $all : [];
        $current = isset($all[$this->config['product']]) ? (array) $all[$this->config['product']] : [];
        $all[$this->config['product']] = array_merge($current, $changes);
        wp_cache_delete(self::STATE_OPTION, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        update_option(self::STATE_OPTION, $all, false);
    }
}
