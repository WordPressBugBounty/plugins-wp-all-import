<?php

namespace Soflyy\WpaiTelemetry\Tests;

use PHPUnit\Framework\TestCase;
use Soflyy\WpaiTelemetry\Client;

final class UninstallTest extends TestCase
{
    private $files = [];

    protected function setUp(): void
    {
        \WP::reset();
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->files) as $file) {
            unlink($file);
            $directory = dirname($file);
            while ($directory !== dirname(WP_PLUGIN_DIR) && is_dir($directory)
                && count(scandir($directory)) === 2) {
                rmdir($directory);
                $directory = dirname($directory);
            }
        }
    }

    private function plugin($file, $bundled = true)
    {
        \WP::$plugins[$file] = ['Name' => 'Fixture'];
        $paths = [WP_PLUGIN_DIR . '/' . $file];
        if ($bundled) {
            $paths[] = WP_PLUGIN_DIR . '/' . dirname($file) . '/vendor-prefixed/soflyy/wpai-telemetry/src/Client.php';
        }
        foreach ($paths as $path) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, '<?php // Test fixture, never loaded.');
            $this->files[] = $path;
        }
        return WP_PLUGIN_DIR . '/' . $file;
    }

    private function seed()
    {
        \WP::$options += [
            'wpai_telemetry_install' => ['id' => 'keep-id'],
            Client::OPT_IN_OPTION => ['_shared' => ['allowed' => false]],
            Client::STATE_OPTION => ['wpai' => ['version' => '1'], 'wpae' => ['version' => '2']],
            'wpai_telemetry_backfills' => ['wpai:history_v1' => 'done', 'wpae:history_v1' => 'done'],
            'wpai_telemetry_q_wpai_a' => ['uuid' => 'a'],
            'wpai_telemetry_q_wpae_b' => ['uuid' => 'b'],
            '_transient_wpai_telemetry_wizard_7' => 'import',
            '_transient_timeout_wpai_telemetry_wizard_7' => 1,
            '_transient_wpai_telemetry_wizard_wpae_7' => 'export',
            'unrelated_option' => 'keep',
            'wpaiXtelemetry_q_wpai_lookalike' => 'keep',
        ];
        \WP::$transients = ['wpai_telemetry_wizard_7' => 'import', 'wpai_telemetry_wizard_wpae_7' => 'export'];
        foreach (['wpai', 'wpae'] as $product) {
            foreach (['flush', 'daily', 'backfill'] as $job) {
                \WP::$cron['wpai_telemetry_cron_' . $job . '_' . $product] = [1, 2];
            }
        }
    }

    public function test_an_inactive_renamed_bundle_preserves_all_shared_state()
    {
        $current = $this->plugin('being-removed/plugin.php');
        $this->plugin('renamed-pro/plugin.php');
        $this->seed();
        $before = \WP::$options;
        Client::uninstall('wpai', $current);
        $this->assertSame($before, \WP::$options);
        $this->assertSame(0, \WP::$userScans);
        $this->assertSame([], \WP::$requests);
    }

    public function test_last_bundle_removes_all_telemetry_data_and_cron_but_keeps_plugin_data()
    {
        $current = $this->plugin('last/wp-all-import-pro.php');
        $this->plugin('unrelated/plugin.php', false);
        \WP::$plugins['already-deleted/plugin.php'] = ['Name' => 'Stale plugin cache'];
        $this->seed();
        \WP::$options['wpai_telemetry_future_shared'] = 'also delete';
        Client::uninstall('wpai', $current);
        $this->assertSame(['siteurl' => 'https://Example.com/', 'unrelated_option' => 'keep', 'wpaiXtelemetry_q_wpai_lookalike' => 'keep'], \WP::$options);
        $this->assertSame([], \WP::$cron);
        $this->assertSame([], \WP::$transients);
        $this->assertSame([], \WP::$requests);
        $this->assertSame(0, \WP::$userScans);
    }

    public function test_final_uninstall_cleans_each_multisite_blog_and_restores_the_callers_blog()
    {
        $current = $this->plugin('last/plugin.php');
        $this->seed();
        \WP::$sites = [2 => ['options' => \WP::$options, 'cron' => \WP::$cron], 3 => ['options' => \WP::$options, 'cron' => \WP::$cron]];
        Client::uninstall('wpai', $current);
        foreach (\WP::$sites as $site) {
            $this->assertArrayNotHasKey(Client::OPT_IN_OPTION, $site['options']);
            $this->assertSame('keep', $site['options']['unrelated_option']);
            $this->assertSame([], $site['cron']);
        }
        $this->assertSame(1, \WP::$blog);
        $this->assertSame([], \WP::$blogStack);
    }
}
