<?php

namespace AidlyIncidentAlerts\Agent;

use AidlyIncidentAlerts\Agent\Admin\Settings;
use AidlyIncidentAlerts\Agent\UsageTelemetry;
use AidlyIncidentAlerts\Agent\Cron\Heartbeat;
use AidlyIncidentAlerts\Agent\Rest\HealthEndpoint;
use AidlyIncidentAlerts\Agent\Rest\JsErrorEndpoint;
use AidlyIncidentAlerts\Agent\Rest\IncidentEndpoint;
use AidlyIncidentAlerts\Agent\Trappers\ErrorTrapper;
use AidlyIncidentAlerts\Agent\Trappers\StateChangeListener;
use AidlyIncidentAlerts\Agent\Local\Store;

class Plugin
{
    protected $settings;
    protected $error_trapper;
    protected $state_change_listener;
    protected $js_error_endpoint;
    protected $health_endpoint;
    protected $heartbeat;

    public function __construct()
    {
        $this->settings = new Settings();
        $this->error_trapper = new ErrorTrapper();
        $this->state_change_listener = new StateChangeListener();
        $this->js_error_endpoint = new JsErrorEndpoint();
        $this->health_endpoint = new HealthEndpoint();
        $this->heartbeat = new Heartbeat();
    }

    public function register(): void
    {
        (new Store())->install();
        UsageTelemetry::register();
        $this->settings->register();
        $this->error_trapper->register();
        $this->state_change_listener->register();
        $this->js_error_endpoint->register();
        $this->health_endpoint->register();
        (new IncidentEndpoint())->register();
        $this->heartbeat->register();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_script']);
    }

    public function enqueue_frontend_script(): void
    {
        if (!is_user_logged_in()) {
            return;
        }

        wp_enqueue_script(
            'aidly-incident-alerts-frontend',
            plugins_url('assets/js/aidly-incident-alerts-frontend.js', AIDLY_INCIDENT_ALERTS_PATH . 'aidly-incident-alerts.php'),
            [],
            AIDLY_INCIDENT_ALERTS_VERSION,
            true
        );
        wp_localize_script('aidly-incident-alerts-frontend', 'aidlyIncidentAlertsFrontend', [
            'endpoint' => rest_url('aidly-incident-alerts/' . AIDLY_INCIDENT_ALERTS_API_VERSION . '/js-error'),
            'nonce' => wp_create_nonce('wp_rest'),
        ]);
    }
}
