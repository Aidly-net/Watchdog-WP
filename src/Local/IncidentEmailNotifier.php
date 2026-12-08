<?php

namespace AidlyIncidentAlerts\Agent\Local;

class IncidentEmailNotifier
{
    public function send(array $incident, bool $fallback = false): bool
    {
        if (!$fallback && 'email' !== get_option('aidly_incident_alerts_notification_method', 'email')) {
            return false;
        }

        $id = sanitize_text_field((string) ($incident['id'] ?? ''));
        if ('' === $id) {
            error_log('Aidly Incident Alerts could not send an incident alert: incident ID is missing.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }

        $payload = json_decode((string) ($incident['payload'] ?? ''), true);
        $severity = is_array($payload) && in_array($payload['severity'] ?? '', ['info', 'warning', 'error', 'critical'], true)
            ? $payload['severity']
            : 'unknown';
        $incident_url = add_query_arg([
            'page' => 'aidly-incident-alerts-settings',
            'tab' => 'incidents',
            'incident_id' => $id,
        ], admin_url('admin.php'));
        $message = sprintf(
            /* translators: 1: incident severity, 2: local WordPress incident link */
            __("A new incident was reported.\nSeverity: %1\$s\nReview incident: %2\$s", 'aidly-incident-alerts'),
            $severity,
            $incident_url
        );

        return $this->send_mail(__('Aidly Incident Alerts: New incident', 'aidly-incident-alerts'), $message);
    }

    public function send_expiry(string $kind, string $expires_at): bool
    {
        $description = 'ssl' === $kind
            ? __('SSL certificate', 'aidly-incident-alerts')
            : __('Domain registration', 'aidly-incident-alerts');
        $message = sprintf(
            /* translators: 1: expiration type, 2: UTC expiration time, 3: site URL, 4: Cloud incidents page */
            __("%1\$s expires at %2\$s.\nSite: %3\$s\nReview Cloud incidents: %4\$s", 'aidly-incident-alerts'),
            $description,
            $expires_at,
            home_url(),
            rtrim(AIDLY_INCIDENT_ALERTS_URL, '/') . '/incidents'
        );
        return $this->send_mail(__('Aidly Incident Alerts: Expiration alert', 'aidly-incident-alerts'), $message);
    }

    private function send_mail(string $subject, string $message): bool
    {
        $recipient = sanitize_email((string) get_option('aidly_incident_alerts_notification_email', ''));
        if (!is_email($recipient)) {
            error_log('Aidly Incident Alerts could not send an incident alert: recipient e-mail address is invalid.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        if (!wp_mail($recipient, $subject, $message)) {
            error_log('Aidly Incident Alerts could not send an incident alert using WordPress mail.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }

        return true;
    }
}
