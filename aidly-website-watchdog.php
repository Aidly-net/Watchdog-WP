<?php

/**
 * Plugin Name: Aidly Website Watchdog - Incident Alerts and Error Monitor
 * Plugin URI: https://wd.aidly.net/
 * Description: WordPress Agent plugin for Aidly Website Watchdog.
 * Version: 1.6.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Aidly
 * Author URI: https://wd.aidly.net/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: aidly-website-watchdog
 */

defined('ABSPATH') || exit;

$aidly_website_watchdog_compatibility_error = null;
if (version_compare(PHP_VERSION, '7.4', '<')) {
    $aidly_website_watchdog_compatibility_error = __('Aidly Website Watchdog requires PHP 7.4 or newer.', 'aidly-website-watchdog');
} elseif (!isset($GLOBALS['wp_version']) || version_compare($GLOBALS['wp_version'], '6.5', '<')) {
    $aidly_website_watchdog_compatibility_error = __('Aidly Website Watchdog requires WordPress 6.5 or newer.', 'aidly-website-watchdog');
} elseif (!extension_loaded('json')) {
    $aidly_website_watchdog_compatibility_error = __('Aidly Website Watchdog requires the PHP JSON extension.', 'aidly-website-watchdog');
}

if (null !== $aidly_website_watchdog_compatibility_error) {
    add_action('admin_notices', static function () use ($aidly_website_watchdog_compatibility_error): void {
        if (current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html($aidly_website_watchdog_compatibility_error) . '</p></div>';
        }
    });

    return;
}

if (!defined('WEBSITE_WATCHDOG_VERSION')) {
    define('WEBSITE_WATCHDOG_VERSION', '1.6.0');
}

if (!defined('WEBSITE_WATCHDOG_PATH')) {
    define('WEBSITE_WATCHDOG_PATH', plugin_dir_path(__FILE__));
}

if (!defined('WEBSITE_WATCHDOG_URL')) {
    define('WEBSITE_WATCHDOG_URL', 'https://wd.aidly.net');
}

if (!defined('WEBSITE_WATCHDOG_API_URL')) {
    define('WEBSITE_WATCHDOG_API_URL', WEBSITE_WATCHDOG_URL . '/api');
}

if (!defined('WEBSITE_WATCHDOG_API_VERSION')) {
    define('WEBSITE_WATCHDOG_API_VERSION', 'v1');
}

spl_autoload_register(static function ($class): void {
    $prefix = 'WebsiteWatchdog\\Agent\\';

    if (0 !== strpos($class, $prefix)) {
        return;
    }

    $relative_class = substr($class, strlen($prefix));
    $file = WEBSITE_WATCHDOG_PATH . 'src/' . str_replace('\\', '/', $relative_class) . '.php';

    if (is_readable($file)) {
        require_once $file;
    }
});

// Optional in-site test runner (Tools > Watchdog Self-Test); enable with define('WEBSITE_WATCHDOG_SELFTEST', true) in wp-config.php.
if (defined('WEBSITE_WATCHDOG_SELFTEST') && WEBSITE_WATCHDOG_SELFTEST && is_admin() && is_readable(WEBSITE_WATCHDOG_PATH . 'tests/site/admin-page.php')) {
    require_once WEBSITE_WATCHDOG_PATH . 'tests/site/admin-page.php';
}

register_activation_hook(__FILE__, static function (): void {
    (new \WebsiteWatchdog\Agent\Local\Store())->install();
    if (!get_option('aidly_website_watchdog_welcome_completed', false)) {
        update_option('aidly_website_watchdog_welcome_pending', 1, false);
    }
});

register_deactivation_hook(__FILE__, static function (): void {
    \WebsiteWatchdog\Agent\UsageTelemetry::deactivate();
    \WebsiteWatchdog\Agent\Api::send_plugin_state_event('plugin_deactivated');
});
add_action('plugins_loaded', static function (): void {
    $plugin = new \WebsiteWatchdog\Agent\Plugin();
    $plugin->register();
});

if (!function_exists('aidly_website_watchdog_capture_event')) {
    function aidly_website_watchdog_capture_event(string $action, array $details = [], ?string $target = null): bool
    {
        return \WebsiteWatchdog\Agent\Api::capture_event($action, $details, $target);
    }
}

if (!function_exists('aidly_website_watchdog_capture_incident')) {
    function aidly_website_watchdog_capture_incident(string $details, string $severity = 'error', ?string $source = null): bool
    {
        return \WebsiteWatchdog\Agent\Api::capture_incident($details, $severity, $source);
    }
}
