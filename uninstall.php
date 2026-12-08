<?php

defined('WP_UNINSTALL_PLUGIN') || exit;

function aidly_incident_alerts_uninstall(): void
{
    global $wpdb;

    $options = [
        'aidly_incident_alerts_api_key',
        'aidly_incident_alerts_api_key_verified',
        'aidly_incident_alerts_site_id',
        'aidly_incident_alerts_notification_method',
        'aidly_incident_alerts_notification_email',
        'aidly_incident_alerts_offline_queue',
        'aidly_incident_alerts_local_schema_version',
        'aidly_incident_alerts_storage_error',
        'aidly_incident_alerts_welcome_pending',
        'aidly_incident_alerts_welcome_completed',
        'aidly_incident_alerts_usage_telemetry',
        'aidly_incident_alerts_usage_installation_id',
    ];

    foreach ($options as $option) {
        delete_option($option);
    }

    delete_transient('aidly_incident_alerts_js_seen');
    delete_transient('aidly_incident_alerts_js_site_rate');
    delete_transient('aidly_incident_alerts_backoff');
    delete_transient('aidly_incident_alerts_delivery_failures');
    delete_transient('aidly_incident_alerts_event_seen');

    $transient_prefixes = [
        '_transient_aidly_incident_alerts_js_rate_',
        '_transient_timeout_aidly_incident_alerts_js_rate_',
        '_transient_aidly_incident_alerts_js_unique_rate_',
        '_transient_timeout_aidly_incident_alerts_js_unique_rate_',
    ];

    foreach ($transient_prefixes as $prefix) {
        // One-off cleanup of paginated/rate-limit transients whose names are dynamic.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            )
        );
    }

    foreach (['aidly_incident_alerts_retry_queue', 'aidly_incident_alerts_heartbeat', 'aidly_incident_alerts_flush_local', 'aidly_incident_alerts_report_usage', 'aidly_incident_alerts_forget_usage'] as $hook) {
        wp_clear_scheduled_hook($hook);
    }

    foreach (['aidly_incident_alerts_incidents', 'aidly_incident_alerts_changes', 'aidly_incident_alerts_outbox', 'aidly_incident_alerts_fallback_alerts'] as $table) {
        // The plugin's own tables must be removed during uninstall.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . $table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
    }
}

if (is_multisite()) {
    $aidly_incident_alerts_site_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    foreach ($aidly_incident_alerts_site_ids as $aidly_incident_alerts_site_id) {
        switch_to_blog($aidly_incident_alerts_site_id);
        aidly_incident_alerts_uninstall();
        restore_current_blog();
    }
} else {
    aidly_incident_alerts_uninstall();
}
