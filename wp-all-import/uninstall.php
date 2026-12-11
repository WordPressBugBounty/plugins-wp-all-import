<?php

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// Remove disposable telemetry state while preserving other installed bundles.
require_once __DIR__ . '/vendor/autoload.php';
\Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry\Client::uninstall('wpai', __DIR__ . '/plugin.php');
