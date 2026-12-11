<?php

namespace Soflyy\WpAllImport\Vendor\Soflyy\WpaiTelemetry;

final class Queue
{
    const CAP = 1000;

    private $prefix;

    public function __construct($product)
    {
        $this->prefix = 'wpai_telemetry_q_' . $product . '_';
    }

    public function push(array $event)
    {
        $uuid = isset($event['uuid']) ? (string) $event['uuid'] : Uuid::v4();
        // add_option() never overwrites: a uuid already queued stays queued once.
        add_option($this->prefix . $uuid, $event, '', false);

        $excess = $this->count() - self::CAP;
        if ($excess > 0) {
            foreach (array_keys($this->rows($excess)) as $name) {
                delete_option($name);
            }
        }
    }

    public function peek($limit)
    {
        return $this->rows((int) $limit);
    }

    public function drop(array $names)
    {
        foreach ($names as $name) {
            if (strpos($name, $this->prefix) === 0) {
                delete_option($name);
            }
        }
    }

    public function count()
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like($this->prefix) . '%'
        ));
    }

    public function clear()
    {
        foreach (array_keys($this->rows(0)) as $name) {
            delete_option($name);
        }
    }

    private function rows($limit)
    {
        global $wpdb;

        if ($limit > 0) {
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d",
                $wpdb->esc_like($this->prefix) . '%',
                (int) $limit
            ));
        } else {
            $results = $wpdb->get_results($wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC",
                $wpdb->esc_like($this->prefix) . '%'
            ));
        }

        $rows = [];
        foreach ((array) $results as $row) {
            $event = maybe_unserialize($row->option_value);
            if (is_array($event)) {
                $rows[$row->option_name] = $event;
            } else {
                delete_option($row->option_name);
            }
        }

        return $rows;
    }
}
