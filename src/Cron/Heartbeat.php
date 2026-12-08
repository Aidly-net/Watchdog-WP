<?php

namespace AidlyIncidentAlerts\Agent\Cron;

use AidlyIncidentAlerts\Agent\Http\Client;
use AidlyIncidentAlerts\Agent\Http\Queue;
use AidlyIncidentAlerts\Agent\Local\Store;

class Heartbeat
{
    public function register(): void
    {
        add_filter('cron_schedules', [$this, 'register_schedule']);

        if (!wp_next_scheduled('aidly_incident_alerts_retry_queue')) {
            wp_schedule_event(time(), '15minutes', 'aidly_incident_alerts_retry_queue');
        }

        if (!wp_next_scheduled('aidly_incident_alerts_heartbeat')) {
            wp_schedule_event(time(), '15minutes', 'aidly_incident_alerts_heartbeat');
        }

        add_action('aidly_incident_alerts_retry_queue', [$this, 'run_queue_flush']);
        add_action('aidly_incident_alerts_heartbeat', [$this, 'send_ping']);
        add_action('aidly_incident_alerts_flush_local', [$this, 'flush_local']);
    }

    public function register_schedule(array $schedules): array
    {
        if (!isset($schedules['15minutes'])) {
            $schedules['15minutes'] = [
                'interval' => 15 * MINUTE_IN_SECONDS,
                'display' => __('Every 15 Minutes', 'aidly-incident-alerts'),
            ];
        }

        return $schedules;
    }

    public function run_queue_flush(): void
    {
        $store = $this->flush_deliveries();
        $store->cleanup();
    }

    public function flush_local(): void
    {
        $this->flush_deliveries();
    }

    private function flush_deliveries(): Store
    {
        (new Queue())->flush();
        $store = new Store();
        $store->flush_outbox();
        return $store;
    }

    public function send_ping(): void
    {
        $client = new Client();
        $client->dispatch([
            'event_type' => 'site_ping',
            'timestamp' => gmdate('c'),
            'payload' => [
                'agent_version' => AIDLY_INCIDENT_ALERTS_VERSION,
                'wp_version' => get_bloginfo('version'),
                'php_version' => PHP_VERSION,
                'site_url' => home_url(),
            ],
        ], false, '/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/sites/ping');
    }
}
