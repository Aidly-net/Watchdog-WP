<?php

namespace AidlyIncidentAlerts\Agent\Local;

use AidlyIncidentAlerts\Agent\Http\Client;
use AidlyIncidentAlerts\Agent\Http\DeliveryState;
use AidlyIncidentAlerts\Agent\Sanitizer;

// These custom tables require direct queries and fresh reads for transactions, locks, and delivery state.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
class Store
{
    private const VERSION = '4';
    private const ACTIONS = ['plugin_updated', 'plugin_activated', 'plugin_deactivated', 'theme_updated', 'theme_switched'];
    private const SEVERITIES = ['info', 'warning', 'error', 'critical'];
    private static $delivery_active = false;

    public function install(): bool
    {
        global $wpdb;
        if (self::VERSION === get_option('aidly_incident_alerts_local_schema_version')) {
            if (get_option('aidly_incident_alerts_storage_error', false)) {
                delete_option('aidly_incident_alerts_storage_error');
            }
            return true;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $incidents = $wpdb->prefix . 'aidly_incident_alerts_incidents';
        $changes = $wpdb->prefix . 'aidly_incident_alerts_changes';
        $outbox = $wpdb->prefix . 'aidly_incident_alerts_outbox';
        $alerts = $wpdb->prefix . 'aidly_incident_alerts_fallback_alerts';
        dbDelta("CREATE TABLE $incidents (
            id char(36) NOT NULL,
            fingerprint char(64) NOT NULL,
            payload longtext NOT NULL,
            status varchar(20) NOT NULL,
            mute_future tinyint NOT NULL DEFAULT 0,
            revision bigint unsigned NOT NULL DEFAULT 1,
            occurrences bigint unsigned NOT NULL DEFAULT 1,
            first_seen datetime NOT NULL,
            last_seen datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY fingerprint (fingerprint),
            KEY last_seen (last_seen)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $changes (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            occurred_at datetime NOT NULL,
            payload longtext NOT NULL,
            shareable tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY occurred_at (occurred_at)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $outbox (
            id bigint unsigned NOT NULL AUTO_INCREMENT,
            event_id char(36) NOT NULL,
            payload longtext NOT NULL,
            created_at datetime NOT NULL,
            attempts smallint unsigned NOT NULL DEFAULT 0,
            exhausted tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY event_id (event_id),
            KEY exhausted (exhausted, id)
        ) ENGINE=InnoDB $charset;");
        dbDelta("CREATE TABLE $alerts (
            event_id char(36) NOT NULL,
            incident_id char(36) NOT NULL,
            created_at datetime NOT NULL,
            sent tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY  (event_id),
            KEY created_at (created_at)
        ) ENGINE=InnoDB $charset;");
        // Check the schema immediately after dbDelta.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.SchemaChange
        foreach ([$incidents, $changes, $outbox, $alerts] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                return $this->installation_failed('Aidly Incident Alerts could not create local storage.');
            }
        }
        if (!$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $changes, 'shareable'))
            || !$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $outbox, 'attempts'))
            || !$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $outbox, 'exhausted'))
            || !$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $alerts, 'sent'))) {
            return $this->installation_failed('Aidly Incident Alerts could not update local storage.');
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.SchemaChange
        update_option('aidly_incident_alerts_local_schema_version', self::VERSION, false);
        delete_option('aidly_incident_alerts_storage_error');
        return true;
    }

    private function installation_failed(string $message): bool
    {
        error_log($message); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        update_option('aidly_incident_alerts_storage_error', 1, false);

        return false;
    }

    public function record_change(array $event, bool $shareable = false): bool
    {
        global $wpdb;
        if (!$this->install() || !isset($event['payload']) || !is_array($event['payload'])) {
            return false;
        }
        $time = strtotime((string) ($event['timestamp'] ?? ''));
        $json = wp_json_encode(Sanitizer::clean_payload($event['payload']));
        if (false === $time || false === $json) {
            error_log('Aidly Incident Alerts could not encode a local change.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        if (false === $wpdb->insert($wpdb->prefix . 'aidly_incident_alerts_changes', [
            'occurred_at' => gmdate('Y-m-d H:i:s', $time), 'payload' => $json, 'shareable' => $shareable ? 1 : 0,
        ], ['%s', '%s', '%d'])) {
            error_log('Aidly Incident Alerts could not save a local change.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        return true;
    }

    public function capture(array $event): bool
    {
        global $wpdb;
        if (!$this->install() || !isset($event['payload']) || !is_array($event['payload'])) {
            return false;
        }
        $payload = $event['payload'];
        $time = strtotime((string) ($event['timestamp'] ?? ''));
        $json = wp_json_encode($payload);
        if (false === $time || false === $json || !isset($payload['source'], $payload['details'])
            || '' === (string) $payload['source'] || '' === (string) $payload['details']
            || (isset($payload['severity']) && !in_array($payload['severity'], self::SEVERITIES, true))) {
            error_log('Aidly Incident Alerts could not encode a local incident.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        $fingerprint = hash('sha256', wp_json_encode([$payload['error_type'] ?? '', $payload['source'], $payload['details']]));
        $date = gmdate('Y-m-d H:i:s', $time);
        $table = $wpdb->prefix . 'aidly_incident_alerts_incidents';
        if (false === $wpdb->query('START TRANSACTION')) {
            return false;
        }
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT INTO %i (id, fingerprint, payload, status, first_seen, last_seen) VALUES (%s, %s, %s, 'new', %s, %s) ON DUPLICATE KEY UPDATE fingerprint = fingerprint",
            $table, wp_generate_uuid4(), $fingerprint, $json, $date, $date
        ));
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE fingerprint = %s FOR UPDATE', $table, $fingerprint), ARRAY_A);
        if (false === $inserted || !$row) {
            $wpdb->query('ROLLBACK');
            error_log('Aidly Incident Alerts could not save a local incident.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        $cloud_delivery = 'cloud' === get_option('aidly_incident_alerts_notification_method', 'email');
        $notify = 1 === $inserted;
        $sync = $cloud_delivery && $notify;
        if (!$notify) {
            $reopened = 'resolved' === $row['status'] || ('muted' === $row['status'] && !(bool) $row['mute_future']);
            $previous = json_decode($row['payload'], true);
            $severity_changed = ($previous['severity'] ?? null) !== ($payload['severity'] ?? null);
            $row['status'] = $reopened ? 'reopened' : $row['status'];
            $row['revision'] = (int) $row['revision'] + ($reopened || $severity_changed ? 1 : 0);
            $row['last_seen'] = max($row['last_seen'], $date);
            $row['payload'] = $json;
            $updated = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET occurrences = occurrences + 1, last_seen = %s, payload = %s, status = %s, revision = %d WHERE id = %s',
                $table, $row['last_seen'], $json, $row['status'], $row['revision'], $row['id']
            ));
            if (false === $updated) {
                $wpdb->query('ROLLBACK');
                error_log('Aidly Incident Alerts could not update a local incident.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return false;
            }
            $notify = $reopened;
            $sync = $cloud_delivery && ($reopened || $severity_changed);
        }
        $event_id = null;
        if ($sync) {
            $event_id = $this->enqueue($row, $notify);
            if (null === $event_id) {
                $wpdb->query('ROLLBACK');
                return false;
            }
        }
        if (false === $wpdb->query('COMMIT')) {
            error_log('Aidly Incident Alerts could not commit a local incident.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        if ($notify && !$cloud_delivery) {
            (new IncidentEmailNotifier())->send($row);
        }
        if ($sync) {
            $this->schedule_flush();
            if (!$this->deliver_now($event_id) && $notify) {
                $this->send_fallback($event_id);
            }
        }
        return true;
    }

    public function recent_changes(int $time): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_changes';
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, occurred_at, payload, shareable FROM %i WHERE occurred_at >= %s AND occurred_at <= %s ORDER BY occurred_at DESC, id DESC',
            $table, gmdate('Y-m-d H:i:s', $time - 900), gmdate('Y-m-d H:i:s', $time)
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not read local changes.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        $changes = [];
        foreach ($rows as $row) {
            $payload = json_decode($row['payload'], true);
            if (is_array($payload)) {
                $changes[] = ['id' => (int) $row['id'], 'timestamp' => strtotime($row['occurred_at'] . ' UTC'), 'payload' => $payload, 'shareable' => (bool) $row['shareable']];
            }
        }
        return $changes;
    }

    private function enqueue(array $incident, bool $notify): ?string
    {
        global $wpdb;
        $local_payload = json_decode($incident['payload'], true);
        if (!is_array($local_payload) || (isset($local_payload['severity']) && !in_array($local_payload['severity'], self::SEVERITIES, true))) {
            error_log('Aidly Incident Alerts could not read local incident severity.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        $time = strtotime($incident['last_seen'] . ' UTC');
        $changes = [];
        $recent = $this->recent_changes($time);
        if (null === $recent) {
            return null;
        }
        foreach ($recent as $change) {
            $payload = $change['payload'];
            if (!$change['shareable'] || !in_array($payload['action'] ?? '', self::ACTIONS, true) || empty($payload['target'])) {
                continue;
            }
            $item = [
                'action' => $payload['action'],
                'target' => $this->limit_text((string) $payload['target'], 255),
                'timestamp' => gmdate('c', $change['timestamp']),
            ];
            foreach (['old_version', 'new_version'] as $field) {
                if (!empty($payload[$field]) && is_string($payload[$field])) {
                    $item[$field] = $this->limit_text($payload[$field], 100);
                }
            }
            $changes[] = $item;
            if (count($changes) === 20) {
                break;
            }
        }
        $event_id = wp_generate_uuid4();
        $body = [
            'event_id' => $event_id,
            'local_id' => $incident['id'],
            'revision' => (int) $incident['revision'],
            'status' => $incident['status'],
            'mute_future' => (bool) $incident['mute_future'],
            'last_seen_at' => gmdate('c', $time),
            'incident_url' => add_query_arg([
                'page' => 'aidly-incident-alerts-settings', 'tab' => 'incidents', 'incident_id' => $incident['id'],
            ], admin_url('admin.php')),
            'recent_changes' => $changes,
            'notify' => $notify,
        ];
        if (isset($local_payload['severity'])) {
            $body['severity'] = $local_payload['severity'];
        }
        $json = wp_json_encode($body);
        if (false === $json || false === $wpdb->insert($wpdb->prefix . 'aidly_incident_alerts_outbox', [
            'event_id' => $event_id, 'payload' => $json, 'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['%s', '%s', '%s'])) {
            error_log('Aidly Incident Alerts could not queue a local incident update.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        if ($notify && false === $wpdb->insert($wpdb->prefix . 'aidly_incident_alerts_fallback_alerts', [
            'event_id' => $event_id, 'incident_id' => $incident['id'], 'created_at' => gmdate('Y-m-d H:i:s'),
        ], ['%s', '%s', '%s'])) {
            error_log('Aidly Incident Alerts could not record a fallback alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        return $event_id;
    }

    private function limit_text(string $text, int $length): string
    {
        if (!preg_match_all('/./us', $text, $characters)) {
            return '';
        }
        $result = '';
        $units = 0;
        foreach ($characters[0] as $character) {
            $units += strlen($character) === 4 ? 2 : 1;
            if ($units > $length) {
                break;
            }
            $result .= $character;
        }
        return $result;
    }

    private function schedule_flush(): void
    {
        if (!wp_next_scheduled('aidly_incident_alerts_flush_local')) {
            wp_schedule_single_event(time() + 10, 'aidly_incident_alerts_flush_local');
        }
    }

    private function deliver_now(string $event_id): bool
    {
        global $wpdb;
        if ('' === (string) get_option('aidly_incident_alerts_api_key', '')
            || !get_option('aidly_incident_alerts_api_key_verified', false)) {
            return false;
        }
        $state = new DeliveryState();
        if ($state->is_backing_off()) {
            return false;
        }
        if (self::$delivery_active || 'cloud' !== get_option('aidly_incident_alerts_notification_method', 'email')
            || !$this->acquire_delivery_lock()) {
            return true;
        }
        self::$delivery_active = true;
        try {
            if ($state->is_backing_off()) {
                return false;
            }

            $table = $wpdb->prefix . 'aidly_incident_alerts_outbox';
            $row = $wpdb->get_row($wpdb->prepare('SELECT id, payload FROM %i WHERE event_id = %s AND exhausted = 0', $table, $event_id), ARRAY_A);
            if (!is_array($row)) {
                if ($wpdb->last_error) {
                    error_log('Aidly Incident Alerts could not read a local incident update.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                }
                return false;
            }

            $payload = json_decode($row['payload'], true);
            if (!is_array($payload)) {
                error_log('Aidly Incident Alerts found an invalid local outbox item.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                $this->exhaust_outbox_item((int) $row['id']);
                return false;
            }

            $result = (new Client())->deliver($payload, '/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/incidents/local');
            if (Client::RESULT_OK !== $result) {
                error_log('Aidly Incident Alerts could not deliver a local incident update: ' . $result); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                $this->record_outbox_failure((int) $row['id'], $result);
                return false;
            } elseif (false === $wpdb->delete($table, ['id' => $row['id']], ['%d'])) {
                error_log('Aidly Incident Alerts could not remove a delivered local update.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return true;
        } finally {
            self::$delivery_active = false;
            $this->release_delivery_lock();
        }
    }

    public function send_fallback(string $event_id, ?array $expiry = null): string
    {
        global $wpdb;
        $marker = null;
        if (null !== $expiry) {
            if ('cloud' !== get_option('aidly_incident_alerts_notification_method', 'email')
                || !isset($expiry['kind'], $expiry['expires_at'])
                || !in_array($expiry['kind'], ['ssl', 'domain'], true) || !is_string($expiry['expires_at'])) {
                return 'invalid';
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $expiry['expires_at'])) {
                return 'invalid';
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z', $expiry['expires_at'], new \DateTimeZone('UTC'));
            if (!$date || $date->format('Y-m-d\TH:i:s.v\Z') !== $expiry['expires_at']) {
                return 'invalid';
            }
            $marker = $expiry['kind'] . ':' . $expiry['expires_at'];
        }
        if (!$this->install()) {
            return 'error';
        }
        $table = $wpdb->prefix . 'aidly_incident_alerts_fallback_alerts';
        $lock = 'ww_fallback_' . md5($wpdb->prefix . $event_id);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            error_log('Aidly Incident Alerts could not lock a fallback alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return 'error';
        }
        try {
            if (null !== $marker && false === $wpdb->query($wpdb->prepare(
                'INSERT INTO %i (event_id, incident_id, created_at) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE event_id = event_id',
                $table, $event_id, $marker, gmdate('Y-m-d H:i:s')
            ))) {
                error_log('Aidly Incident Alerts could not record an expiry fallback alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return 'error';
            }
            $alert = $wpdb->get_row($wpdb->prepare('SELECT incident_id, sent FROM %i WHERE event_id = %s', $table, $event_id), ARRAY_A);
            if ($wpdb->last_error) {
                error_log('Aidly Incident Alerts could not read a fallback alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return 'error';
            }
            if (!$alert) {
                return 'not_found';
            }
            if (null !== $marker && $marker !== $alert['incident_id']) {
                return 'invalid';
            }
            if ((bool) $alert['sent']) {
                return 'sent';
            }
            $notifier = new IncidentEmailNotifier();
            if (null !== $marker) {
                $sent = $notifier->send_expiry($expiry['kind'], $expiry['expires_at']);
            } else {
                $incident = $this->get_incident($alert['incident_id']);
                $sent = is_array($incident) && $notifier->send($incident, true);
            }
            if (!$sent) {
                error_log('Aidly Incident Alerts could not send a fallback incident alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return 'error';
            }
            if (false === $wpdb->update($table, ['sent' => 1], ['event_id' => $event_id], ['%d'], ['%s'])) {
                error_log('Aidly Incident Alerts could not record a fallback incident alert.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return 'error';
            }
            return 'sent';
        } finally {
            if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock))) {
                error_log('Aidly Incident Alerts could not release a fallback alert lock.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        }
    }

    public function get_incident(string $id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_incidents';
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s', $table, $id), ARRAY_A);
        if ($wpdb->last_error) {
            error_log('Aidly Incident Alerts could not read a local incident.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        return is_array($row) ? $row : null;
    }

    public function list_incidents(int $page, int $per_page = 20): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_incidents';
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i ORDER BY last_seen DESC, id DESC LIMIT %d OFFSET %d',
            $table, $per_page, (max(1, $page) - 1) * $per_page
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not read local incidents.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        return $rows;
    }

    public function count_incidents(): ?int
    {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aidly_incident_alerts_incidents'));
        if (null === $count || $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not count local incidents.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        return (int) $count;
    }

    public function list_events(int $page, int $per_page = 20): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_changes';
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, occurred_at, payload, shareable FROM %i ORDER BY occurred_at DESC, id DESC LIMIT %d OFFSET %d',
            $table, $per_page, (max(1, $page) - 1) * $per_page
        ), ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not read local events.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        return $rows;
    }

    public function count_events(): ?int
    {
        global $wpdb;
        $count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $wpdb->prefix . 'aidly_incident_alerts_changes'));
        if (null === $count || $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not count local events.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return null;
        }
        return (int) $count;
    }

    public function get_event(int $id)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_changes';
        $row = $wpdb->get_row($wpdb->prepare('SELECT id, occurred_at, payload, shareable FROM %i WHERE id = %d', $table, $id), ARRAY_A);
        if ($wpdb->last_error) {
            error_log('Aidly Incident Alerts could not read a local event.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        return is_array($row) ? $row : null;
    }

    public function update_status(string $id, int $revision, string $status, bool $mute_future): string
    {
        global $wpdb;
        if (!in_array($status, ['new', 'investigating', 'resolved', 'reopened', 'muted'], true)) {
            return 'invalid';
        }
        $table = $wpdb->prefix . 'aidly_incident_alerts_incidents';
        if (false === $wpdb->query('START TRANSACTION')) {
            return 'error';
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s FOR UPDATE', $table, $id), ARRAY_A);
        if (!$row) {
            $wpdb->query('ROLLBACK');
            return 'not_found';
        }
        if ((int) $row['revision'] !== $revision) {
            $wpdb->query('ROLLBACK');
            return 'conflict';
        }
        $row['status'] = $status;
        $row['mute_future'] = 'muted' === $status && $mute_future ? 1 : 0;
        $row['revision'] = $revision + 1;
        $cloud_delivery = 'cloud' === get_option('aidly_incident_alerts_notification_method', 'email');
        $updated = $wpdb->update($table, [
            'status' => $status, 'mute_future' => $row['mute_future'], 'revision' => $row['revision'],
        ], ['id' => $id], ['%s', '%d', '%d'], ['%s']);
        if (false === $updated || ($cloud_delivery && !$this->enqueue($row, false))) {
            $wpdb->query('ROLLBACK');
            error_log('Aidly Incident Alerts could not update local incident status.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return 'error';
        }
        if (false === $wpdb->query('COMMIT')) {
            $wpdb->query('ROLLBACK');
            error_log('Aidly Incident Alerts could not commit local incident status.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return 'error';
        }
        if ($cloud_delivery) {
            $this->schedule_flush();
        }
        return 'ok';
    }

    public function flush_outbox(): void
    {
        global $wpdb;
        if (self::$delivery_active || !$this->install()
            || 'cloud' !== get_option('aidly_incident_alerts_notification_method', 'email')
            || '' === (string) get_option('aidly_incident_alerts_api_key', '')) {
            return;
        }
        $state = new DeliveryState();
        if ($state->is_backing_off() || !$this->acquire_delivery_lock()) {
            return;
        }
        self::$delivery_active = true;
        try {
            if ($state->is_backing_off()) {
                return;
            }

            $table = $wpdb->prefix . 'aidly_incident_alerts_outbox';
            $rows = $wpdb->get_results($wpdb->prepare('SELECT id, payload FROM %i WHERE exhausted = 0 ORDER BY id ASC LIMIT 10', $table), ARRAY_A);
            if (!is_array($rows)) {
                error_log('Aidly Incident Alerts could not read the local incident outbox.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                return;
            }
            if (!$rows) {
                return;
            }

            $client = new Client();
            $verified = $client->verify();
            if (true !== $verified) {
                if (null === $verified) {
                    $state->record_failure();
                }
                foreach ($rows as $row) {
                    $payload = json_decode($row['payload'], true);
                    if (is_array($payload) && !empty($payload['notify']) && !empty($payload['event_id'])) {
                        $this->send_fallback($payload['event_id']);
                    }
                }
                return;
            }

            foreach ($rows as $row) {
                $payload = json_decode($row['payload'], true);
                if (!is_array($payload)) {
                    error_log('Aidly Incident Alerts found an invalid local outbox item.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                    $this->exhaust_outbox_item((int) $row['id']);
                    continue;
                }
                $result = $client->deliver($payload, '/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/incidents/local');
                if (Client::RESULT_OK === $result) {
                    if (false === $wpdb->delete($table, ['id' => $row['id']], ['%d'])) {
                        error_log('Aidly Incident Alerts could not remove a delivered local update.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                        break;
                    }
                    continue;
                }
                if (!empty($payload['notify']) && !empty($payload['event_id'])) {
                    $this->send_fallback($payload['event_id']);
                }
                if (Client::RESULT_DROP === $result) {
                    $this->exhaust_outbox_item((int) $row['id']);
                } elseif (Client::RESULT_RETRY === $result) {
                    $this->record_outbox_failure((int) $row['id'], $result);
                }
                error_log('Aidly Incident Alerts could not deliver a local incident update: ' . $result); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                break;
            }
            if (count($rows) === 10) {
                $this->schedule_flush();
            }
        } finally {
            self::$delivery_active = false;
            $this->release_delivery_lock();
        }
    }

    private function record_outbox_failure(int $id, string $result): void
    {
        if (Client::RESULT_UNAUTHORIZED === $result) {
            return;
        }
        if (Client::RESULT_DROP === $result) {
            $this->exhaust_outbox_item($id);
            return;
        }
        if (Client::RESULT_RETRY !== $result) {
            return;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'aidly_incident_alerts_outbox';
        $attempts = $wpdb->get_var($wpdb->prepare('SELECT attempts FROM %i WHERE id = %d', $table, $id));
        if (null === $attempts) {
            error_log('Aidly Incident Alerts could not read incident delivery attempts.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return;
        }
        $attempts = (int) $attempts + 1;
        if (false === $wpdb->update($table, [
            'attempts' => $attempts,
            'exhausted' => $attempts >= DeliveryState::MAX_DELIVERY_ATTEMPTS ? 1 : 0,
        ], ['id' => $id], ['%d', '%d'], ['%d'])) {
            error_log('Aidly Incident Alerts could not update incident delivery attempts.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return;
        }
        if ($attempts >= DeliveryState::MAX_DELIVERY_ATTEMPTS) {
            error_log('Aidly Incident Alerts exhausted incident delivery attempts; the update remains in the local outbox.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    private function exhaust_outbox_item(int $id): void
    {
        global $wpdb;
        if (false === $wpdb->update($wpdb->prefix . 'aidly_incident_alerts_outbox', ['exhausted' => 1], ['id' => $id], ['%d'], ['%d'])) {
            error_log('Aidly Incident Alerts could not mark a local incident update as exhausted.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    private function acquire_delivery_lock(): bool
    {
        global $wpdb;
        $name = 'ww_incident_' . md5($wpdb->prefix);
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
        if ('1' === (string) $result) {
            return true;
        }
        if (null === $result && $wpdb->last_error) {
            error_log('Aidly Incident Alerts could not claim the incident delivery worker.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
        return false;
    }

    private function release_delivery_lock(): void
    {
        global $wpdb;
        $name = 'ww_incident_' . md5($wpdb->prefix);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name))) {
            error_log('Aidly Incident Alerts could not release the incident delivery worker claim.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }
    }

    public function cleanup(): void
    {
        global $wpdb;
        if (!$this->install()) {
            return;
        }
        $cutoff = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        foreach (['incidents' => 'last_seen', 'changes' => 'occurred_at', 'fallback_alerts' => 'created_at'] as $table => $column) {
            $name = $wpdb->prefix . 'aidly_incident_alerts_' . $table;
            if (false === $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE %i < %s', $name, $column, $cutoff))) {
                error_log('Aidly Incident Alerts could not clean local records.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
        }
    }
}
