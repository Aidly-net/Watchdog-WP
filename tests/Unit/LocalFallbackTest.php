<?php

namespace AidlyIncidentAlerts\Agent\Tests\Unit;

use AidlyIncidentAlerts\Agent\Local\Store;
use AidlyIncidentAlerts\Agent\Tests\TestCase;
use WPState;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class LocalFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 2) . '/src/Local/Store.php';
        if (!defined('ARRAY_A')) {
            define('ARRAY_A', 'ARRAY_A');
        }
        WPState::$options['aidly_incident_alerts_local_schema_version'] = '4';
        WPState::$options['aidly_incident_alerts_notification_method'] = 'cloud';
        WPState::$options['aidly_incident_alerts_notification_email'] = 'alerts@example.com';
        $GLOBALS['wpdb'] = new FallbackDatabase();
    }

    public function test_fallback_is_sent_once_and_unknown_events_are_rejected(): void
    {
        $store = new \AidlyIncidentAlerts\Agent\Local\Store();
        $this->assertSame('sent', $store->send_fallback('event'));
        $this->assertSame('sent', $store->send_fallback('event'));
        $this->assertSame('not_found', $store->send_fallback('unknown'));
        $this->assertCount(1, WPState::$mail_calls);
        $this->assertStringNotContainsString('PRIVATE', WPState::$mail_calls[0]['message']);
    }

    public function test_failed_mail_can_be_retried(): void
    {
        $store = new \AidlyIncidentAlerts\Agent\Local\Store();
        WPState::$mail_result = false;
        $this->assertFailedFallback($store, 'event');
        WPState::$mail_result = true;
        $this->assertSame('sent', $store->send_fallback('event'));
        $this->assertSame('sent', $store->send_fallback('event'));
        $this->assertCount(2, WPState::$mail_calls);
    }

    public function test_unverified_cloud_connection_sends_fallback_after_capture(): void
    {
        $store = new \AidlyIncidentAlerts\Agent\Local\Store();
        $this->assertTrue($store->capture([
            'timestamp' => gmdate('c'),
            'payload' => ['severity' => 'critical', 'source' => 'PRIVATE_SOURCE', 'details' => 'PRIVATE_DETAILS'],
        ]));
        $this->assertCount(1, WPState::$mail_calls);
        $this->assertSame('alerts@example.com', WPState::$mail_calls[0]['to']);
        $this->assertStringContainsString('Severity: critical', WPState::$mail_calls[0]['message']);
        $this->assertStringNotContainsString('PRIVATE', WPState::$mail_calls[0]['message']);
        $this->assertNotEmpty(WPState::$scheduled['aidly_incident_alerts_flush_local']);
    }

    public function test_expiry_fallback_is_validated_and_deduplicated(): void
    {
        $store = new \AidlyIncidentAlerts\Agent\Local\Store();
        $ssl = ['kind' => 'ssl', 'expires_at' => '2026-12-10T12:00:00.000Z'];
        $domain = ['kind' => 'domain', 'expires_at' => '2026-12-11T12:00:00.000Z'];
        $this->assertSame('sent', $store->send_fallback('ssl-event', $ssl));
        $this->assertSame('sent', $store->send_fallback('ssl-event', $ssl));
        $this->assertSame('invalid', $store->send_fallback('ssl-event', $domain));
        $this->assertSame('sent', $store->send_fallback('domain-event', $domain));
        $this->assertSame('invalid', $store->send_fallback('bad', ['kind' => 'downtime', 'expires_at' => $ssl['expires_at']]));
        $this->assertSame('invalid', $store->send_fallback('bad', ['kind' => 'ssl', 'expires_at' => '2026-02-31T12:00:00.000Z']));
        $this->assertSame('invalid', $store->send_fallback('bad', ['kind' => 'ssl', 'expires_at' => "\0"]));
        $this->assertCount(2, WPState::$mail_calls);
        $this->assertStringContainsString('SSL certificate expires at 2026-12-10T12:00:00.000Z', WPState::$mail_calls[0]['message']);
        $this->assertStringContainsString('Domain registration expires at 2026-12-11T12:00:00.000Z', WPState::$mail_calls[1]['message']);
    }

    public function test_failed_expiry_mail_can_be_retried(): void
    {
        $store = new \AidlyIncidentAlerts\Agent\Local\Store();
        $expiry = ['kind' => 'ssl', 'expires_at' => '2026-12-10T12:00:00.000Z'];
        WPState::$mail_result = false;
        $this->assertFailedFallback($store, 'expiry-event', $expiry);
        WPState::$mail_result = true;
        $this->assertSame('sent', $store->send_fallback('expiry-event', $expiry));
        $this->assertSame('sent', $store->send_fallback('expiry-event', $expiry));
        $this->assertCount(2, WPState::$mail_calls);
    }

    private function assertFailedFallback(Store $store, string $event_id, ?array $expiry = null): void
    {
        $log = tempnam(sys_get_temp_dir(), 'aidly-incident-alerts-test-');
        $this->assertNotFalse($log);
        $previous_log = ini_set('error_log', $log);
        try {
            $this->assertNotFalse($previous_log);
            $this->assertSame('error', $store->send_fallback($event_id, $expiry));
            $contents = file_get_contents($log);
            $this->assertNotFalse($contents);
            $this->assertStringContainsString('Aidly Incident Alerts could not send an incident alert using WordPress mail.', $contents);
            $this->assertStringContainsString('Aidly Incident Alerts could not send a fallback incident alert.', $contents);
        } finally {
            if (false !== $previous_log) {
                ini_set('error_log', $previous_log);
            }
            unlink($log);
        }
    }
}

class FallbackDatabase
{
    public $prefix = 'wp_';
    public $last_error = '';
    private $sent = 0;
    private $alerts = [];
    private $incident;

    public function prepare(string $sql, ...$args): array
    {
        return [$sql, $args];
    }

    public function get_var(array $query)
    {
        if (false !== strpos($query[0], 'GET_LOCK') || false !== strpos($query[0], 'RELEASE_LOCK')) {
            return '1';
        }
        throw new \RuntimeException('Unexpected query');
    }

    public function get_row(array $query, $format)
    {
        if (false !== strpos($query[0], 'aidly_incident_alerts')) {
            throw new \RuntimeException('Unexpected unprepared table name');
        }
        if ('wp_aidly_incident_alerts_fallback_alerts' === $query[1][0]) {
            if (isset($this->alerts[$query[1][1]])) {
                return $this->alerts[$query[1][1]];
            }
            return 'event' === $query[1][1] ? ['incident_id' => 'incident', 'sent' => $this->sent] : null;
        }
        if ('wp_aidly_incident_alerts_incidents' === $query[1][0]) {
            if ($this->incident) {
                return $this->incident;
            }
            return ['id' => 'incident', 'payload' => '{"severity":"error","details":"PRIVATE"}'];
        }
        throw new \RuntimeException('Unexpected query');
    }

    public function update($table, $values, $where, $formats, $where_formats)
    {
        if (isset($this->alerts[$where['event_id']])) {
            $this->alerts[$where['event_id']]['sent'] = $values['sent'];
        }
        $this->sent = $values['sent'];
        return 1;
    }

    public function query($query)
    {
        if (is_string($query)) {
            return 1;
        }
        if (false !== strpos($query[0], 'INSERT INTO')) {
            if ('wp_aidly_incident_alerts_fallback_alerts' === $query[1][0]) {
                if (!isset($this->alerts[$query[1][1]])) {
                    $this->alerts[$query[1][1]] = ['incident_id' => $query[1][2], 'sent' => 0];
                }
                return 1;
            }
            $this->incident = [
                'id' => $query[1][1], 'payload' => $query[1][3], 'status' => 'new',
                'revision' => 1, 'mute_future' => 0, 'last_seen' => $query[1][5],
            ];
            return 1;
        }
        throw new \RuntimeException('Unexpected query');
    }

    public function get_results($query, $format): array
    {
        return [];
    }

    public function insert($table, $values, $formats)
    {
        if ('wp_aidly_incident_alerts_fallback_alerts' === $table) {
            $this->alerts[$values['event_id']] = ['incident_id' => $values['incident_id'], 'sent' => 0];
        }
        return 1;
    }
}
