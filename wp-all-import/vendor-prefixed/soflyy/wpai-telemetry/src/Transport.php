<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Transport
{
    const OK = 'ok';
    const RETRY = 'retry';
    const REFUSED = 'refused';

    public function post($endpoint, array $auth, array $context, array $events, $blocking = true, $timeout = 5)
    {
        if (!function_exists('wp_remote_post') || $endpoint === '') {
            return self::RETRY;
        }
        $body = wp_json_encode([
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'context' => $context,
            'events' => array_values($events),
        ]);
        if ($body === false) {
            return self::REFUSED;
        }
        $response = wp_remote_post($endpoint, [
            'timeout' => $blocking ? $timeout : 0.01,
            'redirection' => 0,
            'blocking' => (bool) $blocking,
            'headers' => array_merge(['Content-Type' => 'application/json', 'Accept' => 'application/json'], $auth),
            'body' => $body,
            'user-agent' => 'wpai-telemetry/1',
        ]);
        if (is_wp_error($response)) {
            return self::RETRY;
        }
        if (!$blocking) {
            return self::OK;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            $ack = json_decode(wp_remote_retrieve_body($response));
            return is_object($ack) && isset($ack->accepted) && is_int($ack->accepted) ? self::OK : self::RETRY;
        }
        if ($code >= 400 && $code < 500 && $code !== 429) {
            error_log('wpai-telemetry: ingest refused a batch; discarding it');
            return self::REFUSED;
        }

        return self::RETRY;
    }
}
