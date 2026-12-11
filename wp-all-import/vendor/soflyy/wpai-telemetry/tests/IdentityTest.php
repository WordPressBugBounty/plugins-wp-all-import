<?php

namespace Soflyy\WpaiTelemetry\Tests;

use PHPUnit\Framework\TestCase;
use Soflyy\WpaiTelemetry\Client;
use Soflyy\WpaiTelemetry\Environment;
use Soflyy\WpaiTelemetry\Install;
use Soflyy\WpaiTelemetry\Queue;

final class IdentityTest extends TestCase
{
    protected function setUp(): void
    {
        \WP::reset();
        Client::forget();
        Install::reset();
        \WP::$sites[2] = ['options' => ['siteurl' => 'https://example.com/subsite'], 'cron' => []];
    }

    public function test_move_drops_all_old_site_queues_keeps_consent_and_completed_history()

    {
        $allowed = true;
        $parent = Install::id();
        $choice = ['_shared' => ['allowed' => $allowed]];
        update_option(Client::OPT_IN_OPTION, $choice);
        update_option('wpai_telemetry_backfills', ['wpai:history_v1' => true]);
        update_option(Client::STATE_OPTION, ['wpai' => ['version' => '4.0', 'opt_in_reported' => true, 'retry_after' => time() + 3600]]);
        update_option('wpai_telemetry_initial_wpai', ['installed' => true, 'from_version' => '4.0']);
        Environment::markHostedDemo('import-demo');
        update_option('wpai_telemetry_try_visitor', 'parent-visitor');
        foreach (['wpai', 'wpae', 'inactive_addon'] as $product) {
            (new Queue($product))->push(['uuid' => 'parent-' . $product, 'properties' => ['install_id' => $parent]]);
        }
        // WordPress's effective URL, even when the database siteurl is unchanged.
        \WP::$siteUrl = 'https://customer.example.com/new-site/';
        Install::reset();
        $fresh = Install::id();
        $this->assertNotSame($parent, $fresh);
        $this->assertSame('customer.example.com/new-site', Install::siteUrl());
        $this->assertSame($choice, get_option(Client::OPT_IN_OPTION));
        $this->assertSame(['wpai:history_v1' => true], get_option('wpai_telemetry_backfills'));
        $this->assertSame(['wpai' => ['version' => '4.0']], get_option(Client::STATE_OPTION));
        $this->assertFalse(get_option('wpai_telemetry_try_template'));
        $this->assertFalse(get_option('wpai_telemetry_try_visitor'));
        $this->assertFalse(Environment::isHostedDemo());
        foreach (['wpai', 'wpae', 'inactive_addon'] as $product) {
            $this->assertSame(0, (new Queue($product))->count());
        }
        $client = Client::boot(['product' => 'wpai', 'edition' => 'free']);
        $this->assertSame($allowed, $client->isEnabled());
        $this->assertSame(['installed' => true, 'from_version' => '4.0'], get_option('wpai_telemetry_initial_wpai'));
        $this->assertSame([], \WP::$requests);
    }

    public function test_only_new_install_events_are_delivered_and_history_is_not_replayed()
    {
        ClientTest::optedIn();
        $client = Client::boot(['product' => 'wpai', 'edition' => 'pro']);
        $parent = $client->installId();
        $client->track('old_site_event');
        update_option('wpai_telemetry_backfills', ['wpai:history_v1' => true]);
        \WP::$siteUrl = 'https://staging.example.com';
        Install::reset();
        $client->onInit();
        $fresh = $client->installId();
        $this->assertNotSame($parent, $fresh);
        $client->backfillOnce('history_v1', function () { $this->fail('Completed history must not replay'); });
        $client->flush();
        $this->assertCount(1, \WP::$requests);
        $events = \WP::$requests[0]['body']['events'];
        // A clone keeps the yes and reports it once under its own install id.
        $this->assertSame(['telemetry_opted_in', 'environment_reported', 'install_id_regenerated'], array_column($events, 'event'));
        $this->assertSame($fresh, $events[2]['properties']['install_id']);
        $this->assertSame($parent, $events[2]['properties']['previous_install_id']);
        $this->assertArrayNotHasKey('wpai_telemetry_cron_backfill_wpai', \WP::$cron);
    }

    public function test_install_identity_follows_blog_switches_without_regenerating_either_site()
    {
        $main = Install::id();
        $subsite = str_repeat('a', 32);
        \WP::$sites[2]['options'][Install::OPTION] = ['id' => $subsite, 'url' => 'example.com/subsite'];
        $regenerated = [];
        add_action('wpai_telemetry_install_regenerated', function ($id) use (&$regenerated) { $regenerated[] = $id; });

        switch_to_blog(2);
        $this->assertSame($subsite, Install::id());
        $this->assertSame($subsite, get_option(Install::STATE_ID_OPTION));
        restore_current_blog();
        $this->assertSame($main, Install::id());
        $this->assertSame($main, get_option(Install::OPTION)['id']);
        switch_to_blog(2);
        $this->assertSame($subsite, Install::id());
        restore_current_blog();
        $this->assertSame([], $regenerated);
    }

    public function test_shared_choice_reads_and_writes_belong_to_the_current_blog()
    {
        $client = Client::boot(['product' => 'wpai', 'edition' => 'free']);
        $client->setOptIn(true, 'settings');
        $this->assertTrue(Client::isOptedIn());

        switch_to_blog(2);
        $this->assertFalse(Client::hasChoice());
        $this->assertFalse($client->isAllowed());
        $this->assertTrue($client->shouldShowNotice());
        $client->setOptIn(false, 'notice');
        $this->assertTrue(Client::hasChoice());
        $this->assertFalse(Client::isOptedIn());
        restore_current_blog();
        $this->assertTrue($client->isAllowed());
        $this->assertTrue(Client::isOptedIn());
        switch_to_blog(2);
        $this->assertFalse($client->isAllowed());
        $client->flush(); // Refresh the subsite's choice directly from storage.
        restore_current_blog();
        $this->assertTrue(Client::isOptedIn());
    }

    public function test_backfill_producers_and_completion_follow_the_blog_that_registered_them()
    {
        ClientTest::optedIn();
        $client = Client::boot(['product' => 'wpai', 'edition' => 'pro']);
        $main = Install::id();
        $client->backfillOnce('history', function ($sink) { $sink->add('main_history', [], 1700000000, 'main'); });
        switch_to_blog(2);
        ClientTest::optedIn();
        $subsite = Install::id();
        $client->backfillOnce('history', function ($sink) { $sink->add('subsite_history', [], 1700000000, 'subsite'); });
        restore_current_blog();

        $client->runBackfill('history');
        $this->assertSame('main_history', \WP::$requests[0]['body']['events'][0]['event']);
        $this->assertSame($main, \WP::$requests[0]['body']['context']['install_id']);
        switch_to_blog(2);
        $this->assertFalse(get_option('wpai_telemetry_backfills'));
        $client->runBackfill('history');
        $this->assertSame('subsite_history', \WP::$requests[1]['body']['events'][0]['event']);
        $this->assertSame($subsite, \WP::$requests[1]['body']['context']['install_id']);
        $this->assertArrayHasKey('wpai:history', get_option('wpai_telemetry_backfills'));
        restore_current_blog();
        $this->assertArrayHasKey('wpai:history', get_option('wpai_telemetry_backfills'));
    }
}
