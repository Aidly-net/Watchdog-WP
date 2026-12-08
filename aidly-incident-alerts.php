<?php

/**
 * Plugin Name: Aidly Incident Alerts and Site Error Monitor
 * Plugin URI: https://wd.aidly.net/
 * Description: WordPress Agent plugin for Aidly Incident Alerts.
 * Version: 1.6.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Aidly
 * Author URI: https://wd.aidly.net/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: aidly-incident-alerts
 */

defined('ABSPATH') || exit;

$aidly_incident_alerts_compatibility_error = null;
if (version_compare(PHP_VERSION, '7.4', '<')) {
    $aidly_incident_alerts_compatibility_error = __('Aidly Incident Alerts requires PHP 7.4 or newer.', 'aidly-incident-alerts');
} elseif (!isset($GLOBALS['wp_version']) || version_compare($GLOBALS['wp_version'], '6.5', '<')) {
    $aidly_incident_alerts_compatibility_error = __('Aidly Incident Alerts requires WordPress 6.5 or newer.', 'aidly-incident-alerts');
} elseif (!extension_loaded('json')) {
    $aidly_incident_alerts_compatibility_error = __('Aidly Incident Alerts requires the PHP JSON extension.', 'aidly-incident-alerts');
}

if (null !== $aidly_incident_alerts_compatibility_error) {
    add_action('admin_notices', static function () use ($aidly_incident_alerts_compatibility_error): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html($aidly_incident_alerts_compatibility_error) . '</p></div>';
        }
    });

    return;
}

if (!defined('AIDLY_INCIDENT_ALERTS_VERSION')) {
    define('AIDLY_INCIDENT_ALERTS_VERSION', '1.6.0');
}

if (!defined('AIDLY_INCIDENT_ALERTS_PATH')) {
    define('AIDLY_INCIDENT_ALERTS_PATH', plugin_dir_path(__FILE__));
}

if (!defined('AIDLY_INCIDENT_ALERTS_URL')) {
    define('AIDLY_INCIDENT_ALERTS_URL', 'https://wd.aidly.net');
}

if (!defined('AIDLY_INCIDENT_ALERTS_API_URL')) {
    define('AIDLY_INCIDENT_ALERTS_API_URL', AIDLY_INCIDENT_ALERTS_URL . '/api');
}

if (!defined('AIDLY_INCIDENT_ALERTS_API_VERSION')) {
    define('AIDLY_INCIDENT_ALERTS_API_VERSION', 'v1');
}

spl_autoload_register(static function ($class): void {
    $prefix = 'AidlyIncidentAlerts\\Agent\\';

    if (0 !== strpos($class, $prefix)) {
        return;
    }

    $relative_class = substr($class, strlen($prefix));
    $file = AIDLY_INCIDENT_ALERTS_PATH . 'src/' . str_replace('\\', '/', $relative_class) . '.php';

    if (is_readable($file)) {
        require_once $file;
    }
});

// Optional in-site test runner (Tools > Incident Alerts Self-Test); enable with define('AIDLY_INCIDENT_ALERTS_SELFTEST', true) in wp-config.php.
if (defined('AIDLY_INCIDENT_ALERTS_SELFTEST') && AIDLY_INCIDENT_ALERTS_SELFTEST && is_admin() && is_readable(AIDLY_INCIDENT_ALERTS_PATH . 'tests/site/admin-page.php')) {
    require_once AIDLY_INCIDENT_ALERTS_PATH . 'tests/site/admin-page.php';
}

register_activation_hook(__FILE__, static function (): void {
    (new \AidlyIncidentAlerts\Agent\Local\Store())->install();
    if (!get_option('aidly_incident_alerts_welcome_completed', false)) {
        update_option('aidly_incident_alerts_welcome_pending', 1, false);
    }
});

register_deactivation_hook(__FILE__, static function (): void {
    \AidlyIncidentAlerts\Agent\UsageTelemetry::deactivate();
    \AidlyIncidentAlerts\Agent\Api::send_plugin_state_event('plugin_deactivated');
});
add_action('plugins_loaded', static function (): void {
    $plugin = new \AidlyIncidentAlerts\Agent\Plugin();
    $plugin->register();
});

if (!function_exists('aidly_incident_alerts_capture_event')) {
    function aidly_incident_alerts_capture_event(string $action, array $details = [], ?string $target = null): bool
    {
        return \AidlyIncidentAlerts\Agent\Api::capture_event($action, $details, $target);
    }
}

if (!function_exists('aidly_incident_alerts_capture_incident')) {
    function aidly_incident_alerts_capture_incident(string $details, string $severity = 'error', ?string $source = null): bool
    {
        return \AidlyIncidentAlerts\Agent\Api::capture_incident($details, $severity, $source);
    }
}
