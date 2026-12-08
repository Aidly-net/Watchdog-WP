<?php

namespace AidlyIncidentAlerts\Agent\Http;

class Queue
{
    private const TRANSIENT_KEY = 'aidly_incident_alerts_offline_queue';
    private const ITEM_MARKER = '__aidly_incident_alerts_queue_item';
    private const MAX_ITEMS = 50;
    private const MAX_BYTES = 262144;
    private const FLUSH_BATCH = 10;

    public function add(array $payload, int $attempts = 0): void
    {
        $queue = get_option(self::TRANSIENT_KEY, []);
        $queue = is_array($queue) ? $queue : [];
        $queue[] = $this->make_item($payload, max(0, $attempts));
        $queue = $this->enforce_limits($queue);

        if (empty($queue)) {
            delete_option(self::TRANSIENT_KEY);
            return;
        }

        update_option(self::TRANSIENT_KEY, $queue, false);
    }

    public function flush(): array
    {
        $queue = get_option(self::TRANSIENT_KEY, []);
        $queue = is_array($queue) ? $queue : [];
        $queue = $this->enforce_limits($queue);

        if (empty($queue)) {
            delete_option(self::TRANSIENT_KEY);
            return [];
        }

        update_option(self::TRANSIENT_KEY, $queue, false);

        if ('cloud' !== get_option('aidly_incident_alerts_notification_method', 'email')) {
            return $this->payloads($queue);
        }

        $queue = $this->normalize_queue($queue);
        $queue = $this->enforce_limits($queue);
        if (empty($queue)) {
            delete_option(self::TRANSIENT_KEY);
            return [];
        }
        update_option(self::TRANSIENT_KEY, $queue, false);

        $state = new DeliveryState();
        if ($state->is_backing_off()) {
            return $this->payloads($queue);
        }

        $client = new Client();

        // Verify once before retrying; keep the queue untouched if the key is invalid or the server is down.
        $verified = $client->verify();
        if (true !== $verified) {
            if (null === $verified) {
                $state->record_failure();
            }

            return $this->payloads($queue);
        }

        $remaining = [];
        $sent = 0;
        $stopped = false;

        foreach ($queue as $item) {
            // Bounded batch; stop at the first failed delivery and keep the rest in order.
            if ($stopped || $sent >= self::FLUSH_BATCH) {
                $remaining[] = $item;
                continue;
            }

            $result = $client->deliver($item['payload']);
            $sent++;

            if (Client::RESULT_OK === $result || Client::RESULT_DROP === $result) {
                continue;
            }

            if (Client::RESULT_RETRY === $result) {
                $item['attempts']++;
                if ($item['attempts'] >= DeliveryState::MAX_DELIVERY_ATTEMPTS) {
                    error_log('Aidly Incident Alerts exhausted state-event delivery attempts; the event was dropped.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                } else {
                    $remaining[] = $item;
                }
            } else {
                $remaining[] = $item;
            }
            $stopped = true;
        }

        if (empty($remaining)) {
            delete_option(self::TRANSIENT_KEY);
        } else {
            update_option(self::TRANSIENT_KEY, $remaining, false);
        }

        return $this->payloads($remaining);
    }

    private function normalize_queue(array $queue): array
    {
        $normalized = [];
        foreach ($queue as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (array_key_exists(self::ITEM_MARKER, $item)) {
                if (1 !== $item[self::ITEM_MARKER] || !isset($item['payload'], $item['attempts'])
                    || !is_array($item['payload']) || !is_int($item['attempts']) || $item['attempts'] < 0) {
                    error_log('Aidly Incident Alerts found an invalid state-event queue item.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    continue;
                }
                if ($item['attempts'] >= DeliveryState::MAX_DELIVERY_ATTEMPTS) {
                    error_log('Aidly Incident Alerts exhausted state-event delivery attempts; the event was dropped.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    continue;
                }
                $normalized[] = $this->make_item($item['payload'], $item['attempts']);
                continue;
            }
            $normalized[] = $this->make_item($item);
        }

        return $normalized;
    }

    private function make_item(array $payload, int $attempts = 0): array
    {
        return [
            self::ITEM_MARKER => 1,
            'payload' => $payload,
            'attempts' => $attempts,
        ];
    }

    private function payloads(array $queue): array
    {
        $payloads = [];
        foreach ($queue as $item) {
            if (is_array($item) && 1 === ($item[self::ITEM_MARKER] ?? null) && isset($item['payload']) && is_array($item['payload'])) {
                $payloads[] = $item['payload'];
            } else {
                $payloads[] = $item;
            }
        }

        return $payloads;
    }

    private function enforce_limits(array $queue): array
    {
        while (count($queue) > self::MAX_ITEMS) {
            array_shift($queue);
        }

        while (count($queue) > 1 && $this->size($queue) > self::MAX_BYTES) {
            array_shift($queue);
        }

        return $queue;
    }

    private function size(array $queue): int
    {
        $json = wp_json_encode($queue);

        return false === $json ? 0 : strlen($json);
    }
}
