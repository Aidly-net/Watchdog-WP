<?php

namespace AidlyIncidentAlerts\Agent\SelfTest\Cases;

use AidlyIncidentAlerts\Agent\Plugin;
use AidlyIncidentAlerts\Agent\SelfTest\Sandbox;
use AidlyIncidentAlerts\Agent\SelfTest\TestCase;

class PluginTest extends TestCase
{
    private const HANDLE = 'aidly-incident-alerts-frontend';

    public function tearDown(): void
    {
        wp_dequeue_script(self::HANDLE);
        wp_deregister_script(self::HANDLE);
    }

    public function test_plugin_can_be_instantiated(): void
    {
        $this->assert_instance_of(Plugin::class, new Plugin());
    }

    public function test_activation_installs_storage_silently_without_contacting_cloud(): void
    {
        global $wpdb;
        $this->use_notification_method('cloud');
        $this->configure_verified_key();
        $this->set_option('aidly_incident_alerts_local_schema_version', '0');
        $this->set_option('aidly_incident_alerts_welcome_pending', 0);
        $this->set_option('aidly_incident_alerts_welcome_completed', 0);

        ob_start();
        do_action('activate_' . plugin_basename(AIDLY_INCIDENT_ALERTS_PATH . 'aidly-incident-alerts.php'));
        $output = ob_get_clean();

        $this->assert_same('', $output);
        $this->assert_same([], Sandbox::$php_notices);
        $this->assert_same('4', get_option('aidly_incident_alerts_local_schema_version'));
        $this->assert_same(1, get_option('aidly_incident_alerts_welcome_pending'));
        $this->assert_count(0, $this->http_calls());
        foreach (['aidly_incident_alerts_incidents', 'aidly_incident_alerts_changes', 'aidly_incident_alerts_outbox', 'aidly_incident_alerts_fallback_alerts'] as $name) {
            $table = $wpdb->prefix . $name;
            $this->assert_same($table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))));
        }

        $this->set_option('aidly_incident_alerts_welcome_completed', 1);
        $this->set_option('aidly_incident_alerts_welcome_pending', 0);
        do_action('activate_' . plugin_basename(AIDLY_INCIDENT_ALERTS_PATH . 'aidly-incident-alerts.php'));
        $this->assert_same(0, get_option('aidly_incident_alerts_welcome_pending'));
    }

    public function test_frontend_script_is_enqueued_in_footer_with_plugin_version(): void
    {
        $this->as_admin();
        (new Plugin())->enqueue_frontend_script();

        $this->assert_true(wp_script_is(self::HANDLE, 'enqueued'));
        $script = wp_scripts()->registered[self::HANDLE];
        $this->assert_contains('assets/js/aidly-incident-alerts-frontend.js', $script->src);
        $this->assert_same(AIDLY_INCIDENT_ALERTS_VERSION, $script->ver);
        $this->assert_same(1, wp_scripts()->get_data(self::HANDLE, 'group'), 'Script should load in the footer');
        $config = wp_scripts()->get_data(self::HANDLE, 'data');
        $this->assert_contains(rest_url('aidly-incident-alerts/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/js-error'), str_replace('\\/', '/', $config));
        $this->assert_contains(wp_create_nonce('wp_rest'), $config);
    }

    public function test_frontend_script_is_not_enqueued_for_visitors(): void
    {
        $this->as_visitor();
        (new Plugin())->enqueue_frontend_script();

        $this->assert_true(!wp_script_is(self::HANDLE, 'enqueued'));
        $this->assert_array_has_key('/aidly-incident-alerts/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/js-error', rest_get_server()->get_routes());
    }
}
