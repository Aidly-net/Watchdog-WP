<?php
/**
 * Browser entry point for sites without WP-CLI. Only loaded when wp-config.php defines
 * AIDLY_INCIDENT_ALERTS_SELFTEST as true (see aidly-incident-alerts.php). Adds Tools > Incident Alerts Self-Test.
 */

defined('ABSPATH') || exit;

add_action('admin_menu', static function (): void {
    add_management_page(
        'Aidly Incident Alerts Self-Test',
        'Incident Alerts Self-Test',
        'manage_options',
        'aidly-incident-alerts-selftest',
        static function (): void {
            if (!current_user_can('manage_options')) {
                wp_die('You do not have sufficient permissions to access this page.');
            }

            echo '<div class="wrap"><h1>Aidly Incident Alerts Self-Test</h1>';
            echo '<p>Runs the plugin test suite against this site. No data is sent to the Aidly Incident Alerts service and all settings are restored afterwards.</p>';

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified just below.
            if (isset($_POST['aidly_incident_alerts_run_selftest'])) {
                check_admin_referer('aidly_incident_alerts_selftest');
                require_once __DIR__ . '/Runner.php';

                $filter = isset($_POST['filter']) ? sanitize_text_field(wp_unslash($_POST['filter'])) : '';
                $results = \AidlyIncidentAlerts\Agent\SelfTest\Runner::run($filter);
                echo \AidlyIncidentAlerts\Agent\SelfTest\Runner::html($results); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside the reporter.
            }

            echo '<form method="post" style="margin-top:1em">';
            wp_nonce_field('aidly_incident_alerts_selftest');
            echo '<input type="text" name="filter" placeholder="Optional name filter, e.g. ClientTest" class="regular-text" /> ';
            echo '<input type="submit" name="aidly_incident_alerts_run_selftest" class="button button-primary" value="Run tests" />';
            echo '</form></div>';
        }
    );
});
