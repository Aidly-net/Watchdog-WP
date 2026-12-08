<?php

namespace WebsiteWatchdog\Agent\Local;

class IncidentEmailNotifier
{
    public function send(array $incident, bool $fallback = false): bool
    {
        if (!$fallback && 'email' !== get_option('aidly_website_watchdog_notification_method', 'email')) {
            return false;
        }

        $id = sanitize_text_field((string) ($incident['id'] ?? ''));
        if ('' === $id) {
            error_log('Website Watchdog could not send an incident alert: incident ID is missing.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }

        $payload = json_decode((string) ($incident['payload'] ?? ''), true);
        $severity = is_array($payload) && in_array($payload['severity'] ?? '', ['info', 'warning', 'error', 'critical'], true)
            ? $payload['severity']
            : 'unknown';
        $incident_url = add_query_arg([
            'page' => 'aidly-website-watchdog-settings',
            'tab' => 'incidents',
            'incident_id' => $id,
        ], admin_url('admin.php'));
        $message = sprintf(
            /* translators: 1: incident severity, 2: local WordPress incident link */
            __("A new incident was reported.\nSeverity: %1\$s\nReview incident: %2\$s", 'aidly-website-watchdog'),
            $severity,
            $incident_url
        );

        return $this->send_mail(__('Website Watchdog: New incident', 'aidly-website-watchdog'), $message);
    }

    public function send_expiry(string $kind, string $expires_at): bool
    {
        $description = 'ssl' === $kind
            ? __('SSL certificate', 'aidly-website-watchdog')
            : __('Domain registration', 'aidly-website-watchdog');
        $message = sprintf(
            /* translators: 1: expiration type, 2: UTC expiration time, 3: site URL, 4: Cloud incidents page */
            __("%1\$s expires at %2\$s.\nSite: %3\$s\nReview Cloud incidents: %4\$s", 'aidly-website-watchdog'),
            $description,
            $expires_at,
            home_url(),
            rtrim(WEBSITE_WATCHDOG_URL, '/') . '/incidents'
        );
        return $this->send_mail(__('Website Watchdog: Expiration alert', 'aidly-website-watchdog'), $message);
    }

    private function send_mail(string $subject, string $message): bool
    {
        $recipient = sanitize_email((string) get_option('aidly_website_watchdog_notification_email', ''));
        if (!is_email($recipient)) {
            error_log('Website Watchdog could not send an incident alert: recipient e-mail address is invalid.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }
        if (!wp_mail($recipient, $subject, $message)) {
            error_log('Website Watchdog could not send an incident alert using WordPress mail.'); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            return false;
        }

        return true;
    }
}
