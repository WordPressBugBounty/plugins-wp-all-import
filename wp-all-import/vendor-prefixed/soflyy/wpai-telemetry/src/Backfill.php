<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Backfill
{
    private $client;

    private $sender;

    private $buffer = [];

    private $failed = false;

    public function __construct(Client $client, callable $sender)
    {
        $this->client = $client;
        $this->sender = $sender;
    }

    public function add($event, array $properties, $timestamp, $seed, array $private = [])
    {
        if ($this->failed || !$this->client->isEnabled()) {
            $this->failed = true;
            $this->buffer = [];
            return false;
        }

        $now = time();
        if ($timestamp > $now) {
            // Count the run rather than discard it. The stable source seed keeps
            // its UUID unchanged even when a retry clamps to a later moment.
            $timestamp = $now;
            error_log('wpai-telemetry: clamped future history timestamp to now');
        }

        $this->buffer[] = $this->client->build($event, $properties + ['is_backfill' => true], $private, $timestamp, $seed);
        if (count($this->buffer) >= Client::BATCH_SIZE) {
            $this->sendBuffer();
        }

        return !$this->failed;
    }

    public function finish()
    {
        if ($this->buffer && !$this->failed) {
            $this->sendBuffer();
        }

        return !$this->failed;
    }

    private function sendBuffer()
    {
        if (!call_user_func($this->sender, $this->buffer)) {
            $this->failed = true;
        }
        $this->buffer = [];
    }
}
