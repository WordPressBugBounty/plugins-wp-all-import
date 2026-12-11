<?php

namespace Soflyy\WpaiTelemetry\Tests;

use PHPUnit\Framework\TestCase;
use Soflyy\WpaiTelemetry\Client;
use Soflyy\WpaiTelemetry\Environment;
use Soflyy\WpaiTelemetry\ErrorInfo;
use Soflyy\WpaiTelemetry\Install;
use Soflyy\WpaiTelemetry\Queue;

final class ClientTest extends TestCase
{
    protected function setUp(): void
    {
        \WP::reset();
        Client::forget();
        Install::reset();
    }

    /** A yes given earlier, already reported, so tests see only their own events. */
    public static function optedIn()
    {
        update_option(Client::OPT_IN_OPTION, ['_shared' => ['allowed' => true, 'at' => gmdate('c'), 'source' => 'settings']]);
        update_option(Client::STATE_OPTION, ['wpai' => ['opt_in_reported' => true], 'wpae' => ['opt_in_reported' => true]]);
    }

    private function pro($key = 'ABCDEF0123456789')
    {
        self::optedIn();

        return Client::boot(['product' => 'wpai', 'edition' => 'pro', 'plugin_version' => '6.1.0', 'license_key' => function () use ($key) {
            return $key;
        }]);
    }

    public function test_deactivation_dispatches_only_its_event_without_waiting_for_a_response()
    {
        $client = Client::boot(['product' => 'wpai', 'edition' => 'free', 'license_key' => 'test-license']);
        $client->setOptIn(true, 'settings');
        for ($i = 0; $i < 200; $i++) {
            $client->track('import_run_completed');
        }
        $client->backfillOnce('history_v1', function () {});
        $queued = (new Queue('wpai'))->count();
        // WordPress returns no response code for a non-blocking dispatch.
        \WP::$respond = function () { return ['code' => 0]; };
        $client->deactivated();
        $this->assertCount(1, \WP::$requests);
        $request = \WP::$requests[0];
        $this->assertFalse($request['args']['blocking']);
        $this->assertLessThanOrEqual(0.01, $request['args']['timeout']);
        $this->assertSame(['plugin_deactivated'], array_column($request['body']['events'], 'event'));
        $this->assertSame($queued, (new Queue('wpai'))->count(), 'Admin deactivation must not flush a backlog');
        $this->assertSame([], \WP::$cron);
        $this->assertEmpty(get_option(Client::STATE_OPTION, [])['wpai']['retry_after'] ?? null);
    }

    public function test_pro_with_key_queues_and_sends_with_license_auth()
    {
        $client = $this->pro();
        $this->assertTrue($client->track('import_run_completed', ['records_created' => 3], ['error_raw' => 'x']));
        $this->assertSame(1, $client->flush());

        $request = \WP::$requests[0];
        $this->assertSame(['sent_at', 'context', 'events'], array_keys($request['body']));
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $request['body']['sent_at']);
        $this->assertSame([
            'install_id' => $client->installId(),
            'site_url' => 'example.com',
            'product' => 'wpai',
            'edition' => 'pro',
            'plugin_version' => '6.1.0',
        ], $request['body']['context']);
        $this->assertSame('ABCDEF0123456789', $request['headers']['X-WPAI-License']);
        $this->assertSame('wpai', $request['headers']['X-WPAI-Product']);
        $this->assertArrayNotHasKey('site_url', $request['body']['events'][0]['properties']);

        $event = $request['body']['events'][0];
        $this->assertSame('import_run_completed', $event['event']);
        $this->assertSame(3, $event['properties']['records_created']);
        $this->assertSame('wpai', $event['properties']['product']);
        $this->assertFalse($event['properties']['is_test']);
        $this->assertSame(['error_raw' => 'x'], $event['private']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $event['uuid']);
        $this->assertSame(0, (new Queue('wpai'))->count());
    }

    public function test_keyless_pro_uses_install_auth()
    {
        $client = $this->pro('');
        $this->assertTrue($client->track('import_run_completed'));
        $this->assertSame(1, $client->flush());
        $this->assertSame($client->installId(), \WP::$requests[0]['headers']['X-WPAI-Install']);
        $this->assertArrayNotHasKey('X-WPAI-License', \WP::$requests[0]['headers']);
    }

    /** @dataProvider ingestResponses */
    public function test_integer_accepted_in_a_json_object_releases_the_whole_batch($code, $body, $acknowledged)
    {
        $client = $this->pro();
        $client->track('a_happened');
        \WP::$respond = function () use ($code, $body) {
            return ['code' => $code, 'body' => $body];
        };
        $this->assertSame($acknowledged ? 1 : 0, $client->flush());
        $this->assertSame($acknowledged ? 0 : 1, (new Queue('wpai'))->count());
        $state = get_option(Client::STATE_OPTION)['wpai'];
        $this->assertSame($acknowledged ? 0 : 1, $state['failures']);
        if (!$acknowledged) {
            $this->assertGreaterThan(time(), $state['retry_after']);
            $uuid = \WP::$requests[0]['body']['events'][0]['uuid'];
            $client->flush();
            $this->assertCount(1, \WP::$requests, 'Must back off after an invalid 2xx');
            \WP::$options[Client::STATE_OPTION]['wpai']['retry_after'] = 0;
            \WP::$respond = null;
            $this->assertSame(1, $client->flush());
            $this->assertSame($uuid, \WP::$requests[1]['body']['events'][0]['uuid']);
            $this->assertSame(0, (new Queue('wpai'))->count());
        }
    }

    public static function ingestResponses()
    {
        return [
            [202, '{"accepted":0,"rejected":[{"index":0,"reason":"invalid_event"}]}', true],
            [200, '{"accepted":1}', true],
            [202, 'not-json', false],
            [200, '{"accepted":"1"}', false],
        ];
    }

    /** @dataProvider transientResponses */
    public function test_transient_response_keeps_events_and_backfills_pending($response)
    {
        $client = $this->pro();
        $client->track('a_happened');
        $client->backfillOnce('history_v1', function ($sink) {
            $sink->add('a_happened', [], 1700000000, 'row:1');
        });
        \WP::$respond = function () use ($response) { return $response; };
        $this->assertSame(0, $client->flush());
        $this->assertSame(1, (new Queue('wpai'))->count());
        $state = get_option(Client::STATE_OPTION)['wpai'];
        $this->assertSame(1, $state['failures']);
        $this->assertGreaterThan(time(), $state['retry_after']);
        $client->flush();
        $this->assertCount(1, \WP::$requests, '429 and other transient responses must back off');
        $client->runBackfill('history_v1');
        $this->assertArrayNotHasKey('wpai_telemetry_backfills', \WP::$options);
    }

    public static function transientResponses()
    {
        return [
            '429' => [['code' => 429]],
            '500' => [['code' => 500]],
            'network' => [new \WP_Error()],
        ];
    }

    public function test_refused_batch_is_dropped()
    {
        $client = $this->pro();
        $client->track('a_happened');
        \WP::$respond = function () {
            return ['code' => 403];
        };
        $client->flush();
        $this->assertSame(0, (new Queue('wpai'))->count());
        $this->assertSame(['wpai-telemetry: ingest refused a batch; discarding it'], \WP::$logs);
    }

    public function test_backfill_uses_stable_uuids_and_is_marked_done_only_when_delivered()
    {
        $client = $this->pro();
        $producer = function ($sink) {
            for ($i = 1; $i <= 150; $i++) {
                $sink->add('import_run_completed', ['run' => $i], 1700000000 + $i, 'pmxi_history:' . $i);
            }
        };

        \WP::$respond = function () {
            static $n = 0;

            return ++$n === 2 ? ['code' => 500] : \WP::ack();
        };
        $client->backfillOnce('history_v1', $producer);
        $client->runBackfill('history_v1');
        $this->assertArrayNotHasKey('wpai_telemetry_backfills', \WP::$options);
        $first = \WP::$requests[0]['body']['events'][0];

        \WP::$respond = null;
        \WP::$requests = [];
        $client->runBackfill('history_v1');
        $this->assertArrayHasKey('wpai:history_v1', \WP::$options['wpai_telemetry_backfills']);
        $this->assertSame($first['uuid'], \WP::$requests[0]['body']['events'][0]['uuid']);
        $this->assertSame('2023-11-14T22:13:21Z', $first['timestamp']);
        $this->assertTrue($first['properties']['is_backfill']);
        $this->assertSame(150, array_sum(array_map(function ($r) {
            return count($r['body']['events']);
        }, \WP::$requests)));
    }

    public function test_links_preserve_existing_arguments_and_add_only_install_and_location()
    {
        $client = $this->pro('abcdef0123456789');
        $url = $client->link('https://www.wpallimport.com/portal/?utm_source=plugin', 'licenses');
        $this->assertStringContainsString('wpai_iid=' . $client->installId(), $url);
        $this->assertStringContainsString('wpai_loc=licenses', $url);
        $this->assertStringContainsString('utm_source=plugin', $url);
        $this->assertStringNotContainsString('wpai_lfp', $url);
        $this->assertStringNotContainsString('abcdef0123456789&', $url);
    }

    public function test_daily_reports_environment_and_runs_plugin_listeners_once()
    {
        $client = $this->pro();
        $calls = 0;
        add_action('wpai_telemetry_daily_wpai', function ($t) use (&$calls) {
            $calls++;
            $t->track('inventory_reported', ['import_count' => 2]);
        });

        do_action('wpai_telemetry_cron_daily_wpai');
        $client->flush();

        $this->assertSame(1, $calls);
        $this->assertSame(['environment_reported', 'inventory_reported'], array_column(\WP::$requests[0]['body']['events'], 'event'));

        // WP All Export on the same site reports its own inventory, not the same environment again.
        $export = Client::boot(['product' => 'wpae', 'edition' => 'pro', 'plugin_version' => '1.0.0', 'license_key' => 'k']);
        add_action('wpai_telemetry_daily_wpae', function ($t) {
            $t->track('inventory_reported', ['export_count' => 1]);
        });
        do_action('wpai_telemetry_cron_daily_wpae');
        $export->flush();
        $this->assertSame(['inventory_reported'], array_column(end(\WP::$requests)['body']['events'], 'event'));
    }

    private function free($product = 'wpai')
    {
        return Client::boot(['product' => $product, 'edition' => 'free']);
    }

    /** @dataProvider editions */
    public function test_every_edition_is_off_until_a_shared_yes($edition, $installed)
    {
        update_option('wpai_telemetry_initial_wpai', ['installed' => $installed]);
        $client = Client::boot(['product' => 'wpai', 'edition' => $edition]);
        $this->assertFalse($client->isAllowed());
        $this->assertFalse($client->isEnabled());
        $this->assertTrue($client->shouldShowNotice());
        $this->assertFalse($client->track('before_choice'));
        $this->assertFalse(Client::hasChoice());
        $client->setOptIn(true, 'notice');
        $this->assertTrue($client->isAllowed());
        $this->assertFalse($client->shouldShowNotice());
        $client->setOptIn(false, 'settings');
        $this->assertFalse($client->isAllowed());
        $this->assertTrue(Client::hasChoice());
    }

    public static function editions()
    {
        return [['free', false], ['free', true], ['pro', false], ['pro', true]];
    }

    public function test_notice_repeats_from_first_visit_until_an_answer_in_either_plugin()
    {
        $import = $this->free();
        $export = $this->free('wpae');
        $this->assertTrue($import->shouldShowNotice());
        $this->assertTrue($import->shouldShowNotice());
        $this->assertTrue($export->shouldShowNotice());
        $this->assertArrayNotHasKey(Install::OPTION, \WP::$options);
        $export->setOptIn(false, 'notice');
        $this->assertFalse($import->shouldShowNotice());
        $this->assertFalse($export->shouldShowNotice());
        $this->assertSame(['_shared'], array_keys(get_option(Client::OPT_IN_OPTION)));
        $this->assertSame([], \WP::$requests);
    }

    public function test_filters_only_disable_including_on_demos()
    {
        add_filter('wpai_telemetry_enabled', function () { return true; });
        $client = $this->free();
        $this->assertFalse($client->track('before_choice'));
        $client->setOptIn(false, 'settings');
        $this->assertFalse($client->isEnabled());
        Environment::markHostedDemo('import-demo');
        $this->assertTrue($client->isEnabled());
        add_filter('wpai_telemetry_enabled', function () { return false; });
        $this->assertFalse($client->isEnabled());
    }

    public function test_host_bound_demo_ignores_choices_and_sends_no_consent_events()
    {
        \WP::$options['siteurl'] = 'https://demo-123.instawp.xyz';
        Environment::markHostedDemo('import-demo');
        update_option(Client::OPT_IN_OPTION, ['_shared' => ['allowed' => false]]);
        $client = $this->free();
        $before = get_option(Client::OPT_IN_OPTION);
        $client->setOptIn(false, 'settings');
        $this->assertSame($before, get_option(Client::OPT_IN_OPTION));
        $this->assertTrue($client->track('import_run_completed'));
        $this->assertFalse($client->track('telemetry_opted_in'));
        $this->assertFalse($client->shouldShowNotice());
        $client->flush();
        $request = \WP::$requests[0];
        $this->assertSame($client->installId(), $request['headers']['X-WPAI-Install']);
        $this->assertSame(['import_run_completed'], array_column($request['body']['events'], 'event'));
        $this->assertTrue($request['body']['events'][0]['properties']['is_demo']);
        $this->assertArrayNotHasKey('demo_visitor', $request['body']['events'][0]['properties']);

        // The launcher recorded which website visitor started this demo, for this host only.
        $visitor = '0194f1c2-7a4e-7c11-9f00-aaaaaaaaaaaa';
        update_option('wpai_try_identity', ['host' => 'other.instawp.xyz', 'ph_visitor' => $visitor]);
        $this->assertArrayNotHasKey('demo_visitor', Environment::tags());
        update_option('wpai_try_identity', ['host' => 'demo-123.instawp.xyz', 'ph_visitor' => $visitor]);
        $this->assertSame($visitor, Environment::tags()['demo_visitor']);
    }

    public function test_unbound_and_malformed_demo_markers_never_grant_consent()
    {
        $client = $this->free();
        foreach (['import-demo', ['template' => 'import-demo'], ['template' => '', 'host' => 'example.com']] as $marker) {
            update_option('wpai_telemetry_try_template', $marker);
            $this->assertFalse(Environment::isHostedDemo());
            $this->assertFalse($client->isEnabled());
            $this->assertTrue($client->shouldShowNotice());
        }
    }

    public function test_stale_requests_observe_shared_withdrawal_before_tracking_sending_or_backfilling()
    {
        $client = $this->free();
        $client->setOptIn(true, 'settings');
        $client->track('import_run_completed');
        $client->backfillOnce('history_v1', function ($sink) { $sink->add('old_run', [], 1700000000, 'old'); });
        \WP::$cachedOptions[Client::OPT_IN_OPTION] = get_option(Client::OPT_IN_OPTION);
        \WP::$options[Client::OPT_IN_OPTION] = ['_shared' => ['allowed' => false]];
        $this->assertFalse($client->track('late_run'));
        $this->assertSame(0, $client->flush());
        $client->daily();
        $client->runBackfill('history_v1');
        $this->assertSame([], \WP::$requests);
        $this->assertSame([], \WP::$cron);
        $this->assertSame(0, (new Queue('wpai'))->count());
        $this->assertFalse(get_option('wpai_telemetry_backfills'));
    }

    public function test_withdrawal_between_flush_batches_stops_delivery_and_clears_remaining_events()
    {
        $import = $this->free();
        $export = $this->free('wpae');
        $import->setOptIn(true, 'settings');
        for ($i = 0; $i < 200; $i++) {
            $export->track('export_run_completed');
        }
        \WP::$respond = function () use ($import) {
            $import->setOptIn(false, 'settings');
            return \WP::ack();
        };
        $this->assertSame(100, $export->flush());
        $this->assertCount(1, \WP::$requests);
        $this->assertSame(0, (new Queue('wpae'))->count());
        $this->assertSame([], \WP::$cron);
    }

    public function test_send_rechecks_withdrawal_after_building_context_and_endpoint()
    {
        $client = $this->free();
        $client->setOptIn(true, 'settings');
        add_filter('wpai_telemetry_endpoint', function ($endpoint) {
            \WP::$cachedOptions[Client::OPT_IN_OPTION] = get_option(Client::OPT_IN_OPTION);
            \WP::$options[Client::OPT_IN_OPTION] = ['_shared' => ['allowed' => false]];
            return $endpoint;
        });
        $this->assertSame(0, $client->flush());
        $this->assertSame([], \WP::$requests);
        $this->assertSame(0, (new Queue('wpai'))->count());
    }

    private function guardedClient()
    {
        self::optedIn();

        return Client::boot(['product' => 'wpai', 'edition' => 'pro',
            'plugin_file' => WP_PLUGIN_DIR . '/telemetry/plugin.php']);
    }

    /** @dataProvider hookFailures */
    public function test_hook_failures_do_not_escape_or_stop_later_native_callbacks($hook, array $args)
    {
        $this->guardedClient();
        add_filter('wpai_telemetry_enabled', function () { throw new \Error('Broken telemetry filter'); });
        $continued = false;
        add_action($hook, function () use (&$continued) { $continued = true; }, 100);
        do_action($hook, ...$args);
        $this->assertTrue($continued);
        $this->assertSame(0, (new Queue('wpai'))->count());
        $this->assertSame([], \WP::$requests);
        $this->assertSame([], \WP::$logs);
    }

    public static function hookFailures()
    {
        $cases = [];
        foreach ([
            'init' => [],
            'wpai_telemetry_cron_flush_wpai' => [],
            'wpai_telemetry_cron_daily_wpai' => [],
            'wpai_telemetry_cron_backfill_wpai' => ['history'],
            'activate_telemetry/plugin.php' => [false],
            'deactivate_telemetry/plugin.php' => [false],
            'wpai_telemetry_install_regenerated' => ['new-install', 'old-install', 'old.example'],
        ] as $hook => $args) {
            $cases[$hook] = [$hook, $args];
        }
        return $cases;
    }

    public function test_cron_schedule_failure_preserves_filter_input_and_later_filters()
    {
        $this->guardedClient();
        $schedules = new class extends \ArrayObject {
            public function offsetExists($key): bool { throw new \Error('Schedule access failed'); }
        };
        $continued = false;
        add_filter('cron_schedules', function ($value) use (&$continued) { $continued = true; return $value; }, 100);
        $this->assertSame($schedules, apply_filters('cron_schedules', $schedules));
        $this->assertTrue($continued);
        $this->assertSame([], \WP::$logs);
    }
    public function test_disabled_first_load_keeps_baseline_until_opt_in()
    {
        update_option('wp_all_import_db_version', '6.0.4');
        Client::boot(['product' => 'wpai', 'edition' => 'free', 'plugin_version' => '6.1.0', 'version_options' => ['wp_all_import_db_version']])->onInit();
        $this->assertSame(0, (new Queue('wpai'))->count());
        $this->assertSame([], \WP::$requests);
        $this->assertArrayNotHasKey('wpai_telemetry_install', \WP::$options);
        update_option('wp_all_import_db_version', '6.1.0');
        Client::forget();
        $client = Client::boot(['product' => 'wpai', 'edition' => 'free', 'plugin_version' => '6.1.0', 'version_options' => ['wp_all_import_db_version']]);
        $client->setOptIn(true, 'settings');
        $client->onInit();
        $events = array_values(array_filter((new Queue('wpai'))->peek(100), function ($event) { return $event['event'] === 'plugin_updated'; }));
        $this->assertCount(1, $events);
        $this->assertSame('6.0.4', $events[0]['properties']['from_version']);
    }
    public function test_throw_site_and_short_exception_class_are_public_and_raw_message_is_private()
    {
        $line = __LINE__ + 2;
        try {
            throw new FailureForTest('Invalid customer Alice Smith; formula system($_GET[x])');
        } catch (\Throwable $error) {
            $info = ErrorInfo::from($error, dirname(__DIR__), 'import_error', 'invalid_mapping');
        }
        $this->assertSame([
            'error_category' => 'import_error', 'error_class' => 'FailureForTest',
            'error_location' => 'tests/ClientTest.php:' . $line, 'error_code' => 'invalid_mapping',
        ], $info['properties']);
        $this->assertSame($error->getMessage(), $info['private']['error_raw']);
        $client = Client::boot(['product' => 'wpai', 'edition' => 'free']);
        $client->setOptIn(true, 'settings');
        $client->track('import_run_failed', $info['properties'], $info['private']);
        $client->flush();
        $events = \WP::$requests[0]['body']['events'];
        $failure = end($events);
        $this->assertSame($info['private'], $failure['private']);
        $this->assertArrayNotHasKey('error_template', $failure['properties']);
        $this->assertStringNotContainsString('Alice', json_encode($failure['properties']));
    }

    public function test_external_paths_and_invalid_public_fields_are_not_exposed()
    {
        $error = new \RuntimeException('Raw details');
        $info = ErrorInfo::from($error, __DIR__ . '/different-plugin', 'Raw user text', 'not a fixed code');
        $this->assertSame('exception', $info['properties']['error_category']);
        $this->assertSame('RuntimeException', $info['properties']['error_class']);
        $this->assertSame('', $info['properties']['error_location']);
        $this->assertArrayNotHasKey('error_code', $info['properties']);
    }

    public function test_anonymous_exception_class_does_not_expose_its_absolute_filename()
    {
        $error = new class('Raw message') extends \RuntimeException {};
        $info = ErrorInfo::from($error, dirname(__DIR__));
        $this->assertSame('anonymous', $info['properties']['error_class']);
        $this->assertStringNotContainsString(__DIR__, json_encode($info['properties']));
    }
}

final class FailureForTest extends \RuntimeException {}
