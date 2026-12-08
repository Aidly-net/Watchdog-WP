<?php

namespace WebsiteWatchdog\Agent\Admin;

use WebsiteWatchdog\Agent\Api;
use WebsiteWatchdog\Agent\Http\Client;
use WebsiteWatchdog\Agent\Trappers\ErrorTrapper;

class Settings
{
    protected $incidents_view;

    public function __construct()
    {
        $this->incidents_view = new IncidentsView();
    }

    public static function is_api_key_verified(): bool
    {
        return (bool) get_option('aidly_website_watchdog_api_key_verified', false);
    }

    public static function mark_api_key_verified(bool $verified): void
    {
        update_option('aidly_website_watchdog_api_key_verified', $verified, false);
    }

    public function register(): void
    {
        (new WelcomeScreen())->register();
        add_action('admin_menu', [$this, 'add_menu_page']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'render_verification_notice']);
        add_action('admin_notices', [$this, 'render_fallback_notice']);
        add_action('admin_notices', [$this, 'render_storage_notice']);
        add_action('admin_post_aidly_website_watchdog_test_event', [$this, 'handle_test_event']);
        add_action('admin_post_aidly_website_watchdog_test_incident', [$this, 'handle_test_incident']);
        add_action('admin_post_aidly_website_watchdog_test_error_handler', [$this, 'handle_test_error_handler']);
        add_action('admin_post_aidly_website_watchdog_test_exception_handler', [$this, 'handle_test_exception_handler']);
        add_action('admin_post_aidly_website_watchdog_test_shutdown_handler', [$this, 'handle_test_shutdown_handler']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('admin_post_aidly_website_watchdog_incident_status', [$this->incidents_view, 'handle_status']);
    }

    public function validate_api_key_option($value, $old_value, $option): string
    {
        $api_key = is_string($value) ? trim(wp_unslash($value)) : '';
        $api_key = sanitize_text_field($api_key);

        // WordPress updates every registered setting, including omitted disabled fields.
        // This only detects an omitted field; settings submissions are checked in register_settings().
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        if (
            $api_key === $old_value && isset($_POST['option_page']) && 'aidly_website_watchdog_settings_group' === $_POST['option_page']
            && !isset($_POST['aidly_website_watchdog_api_key'])
        ) {
            return $api_key;
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ('' === $api_key) {
            self::mark_api_key_verified(false);

            return '';
        }

        $result = (new Client())->check_key($api_key);

        if (true !== $result['valid']) {
            self::mark_api_key_verified(false);
            if (defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
                error_log('Failed to verify API Key with Watchdog server: ' . $result['error']); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            add_settings_error('aidly_website_watchdog_api_key', 'invalid_key', __('Could not verify API Key with Watchdog server.', 'aidly-website-watchdog'));

            return $old_value;
        }

        $site_id = $result['site_id'];
        remove_filter('pre_update_option_aidly_website_watchdog_api_key', [$this, 'validate_api_key_option']);
        update_option('aidly_website_watchdog_api_key', $api_key);
        add_filter('pre_update_option_aidly_website_watchdog_api_key', [$this, 'validate_api_key_option'], 10, 3);

        update_option('aidly_website_watchdog_site_id', $site_id);
        self::mark_api_key_verified(true);
        return $api_key;
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if (!in_array($hook, ['toplevel_page_aidly-website-watchdog-settings', 'admin_page_aidly-website-watchdog-welcome'], true)) {
            return;
        }
        wp_enqueue_style(
            'aidly-website-watchdog-admin',
            plugins_url('assets/css/admin.css', WEBSITE_WATCHDOG_PATH . 'aidly-website-watchdog.php'),
            [],
            WEBSITE_WATCHDOG_VERSION
        );
        if ('toplevel_page_aidly-website-watchdog-settings' === $hook) {
            wp_enqueue_script(
                'aidly-website-watchdog-settings',
                plugins_url('assets/js/settings.js', WEBSITE_WATCHDOG_PATH . 'aidly-website-watchdog.php'),
                [],
                WEBSITE_WATCHDOG_VERSION,
                true
            );
        }
    }

    public function add_menu_page(): void
    {
        add_menu_page(
            __('Website Watchdog', 'aidly-website-watchdog'),
            __('Website Watchdog', 'aidly-website-watchdog'),
            'manage_options',
            'aidly-website-watchdog-settings',
            [$this, 'render_page'],
            'dashicons-shield'
        );
    }

    public function register_settings(): void
    {
        // The nonce is verified immediately below once the option page is identified.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $option_page = isset($_POST['option_page']) ? sanitize_key(wp_unslash($_POST['option_page'])) : '';

        if ('aidly_website_watchdog_settings_group' === $option_page) {
            if (!current_user_can('manage_options')) {
                wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-website-watchdog'));
            }

            check_admin_referer('aidly_website_watchdog_settings_action', 'aidly_website_watchdog_settings_nonce');
        }

        add_filter('pre_update_option_aidly_website_watchdog_api_key', [$this, 'validate_api_key_option'], 10, 3);

        add_settings_section('aidly_website_watchdog_main', __('Notification', 'aidly-website-watchdog'), null, 'aidly_website_watchdog_settings_group');

        register_setting(
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_notification_method',
            [
                'sanitize_callback' => [$this, 'sanitize_notification_method'],
                'default' => 'email',
            ]
        );

        register_setting(
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_notification_email',
            [
                'sanitize_callback' => [$this, 'sanitize_notification_email'],
                'default' => '',
            ]
        );

        register_setting(
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_api_key',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitize_api_key'],
                'default' => '',
            ]
        );

        register_setting(
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_usage_telemetry',
            [
                'sanitize_callback' => [$this, 'sanitize_usage_telemetry'],
                'default' => 0,
            ]
        );

        add_settings_field(
            'aidly_website_watchdog_notification_method',
            __('Notification method', 'aidly-website-watchdog'),
            [$this, 'render_notification_method_field'],
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_main'
        );

        add_settings_field(
            'aidly_website_watchdog_notification_email',
            __('Recipient e-mail address', 'aidly-website-watchdog'),
            [$this, 'render_notification_email_field'],
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_main'
        );

        add_settings_field(
            'aidly_website_watchdog_cloud_intro',
            '',
            [$this, 'render_section_intro'],
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_main',
            ['class' => 'watchdog-cloud-only']
        );

        add_settings_field(
            'aidly_website_watchdog_api_key',
            __('API Key', 'aidly-website-watchdog'),
            [$this, 'render_api_key_field'],
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_main',
            ['class' => 'watchdog-cloud-only']
        );

        add_settings_field(
            'aidly_website_watchdog_usage_telemetry',
            __('Pseudonymous usage statistics', 'aidly-website-watchdog'),
            [$this, 'render_usage_telemetry_field'],
            'aidly_website_watchdog_settings_group',
            'aidly_website_watchdog_main'
        );
    }

    public function sanitize_notification_method($value): string
    {
        $method = is_string($value) ? sanitize_key(wp_unslash($value)) : '';
        if (in_array($method, ['email', 'cloud'], true)) {
            return $method;
        }

        add_settings_error(
            'aidly_website_watchdog_notification_method',
            'invalid_method',
            __('Select a valid notification method.', 'aidly-website-watchdog')
        );
        return (string) get_option('aidly_website_watchdog_notification_method', 'email');
    }

    public function sanitize_notification_email($value): string
    {
        if (null === $value) {
            return (string) get_option('aidly_website_watchdog_notification_email', '');
        }
        $email = is_string($value) ? sanitize_email(trim(wp_unslash($value))) : '';
        if ('' === $email) {
            add_settings_error(
                'aidly_website_watchdog_notification_email',
                'missing_recipient',
                __('Enter a recipient e-mail address for e-mail notifications.', 'aidly-website-watchdog')
            );
            return (string) get_option('aidly_website_watchdog_notification_email', '');
        }
        if ('' !== $email && !is_email($email)) {
            add_settings_error(
                'aidly_website_watchdog_notification_email',
                'invalid_recipient',
                __('Enter a valid recipient e-mail address.', 'aidly-website-watchdog')
            );
            return (string) get_option('aidly_website_watchdog_notification_email', '');
        }

        return $email;
    }

    public function render_notification_method_field(): void
    {
        $method = get_option('aidly_website_watchdog_notification_method', 'email');
        echo '<select id="aidly_website_watchdog_notification_method" name="aidly_website_watchdog_notification_method">';
        echo '<option value="email" ' . selected($method, 'email', false) . '>' . esc_html__('E-mail', 'aidly-website-watchdog') . '</option>';
        echo '<option value="cloud" ' . selected($method, 'cloud', false) . '>' . esc_html__('Cloud', 'aidly-website-watchdog') . '</option>';
        echo '</select>';
    }

    public function render_notification_email_field(): void
    {
        $value = get_option('aidly_website_watchdog_notification_email', '');
        echo '<input type="email" id="aidly_website_watchdog_notification_email" name="aidly_website_watchdog_notification_email" value="' . esc_attr($value) . '" class="regular-text" />';
        echo '<p class="description">' . esc_html__('Used for incident alerts in E-mail mode and as a fallback if Cloud notification fails. Incident details stay on this site.', 'aidly-website-watchdog') . '</p>';
    }

    public function sanitize_usage_telemetry($value): int
    {
        if (null === $value) {
            return (int) (bool) get_option('aidly_website_watchdog_usage_telemetry', false);
        }
        return in_array($value, [1, '1', true], true) ? 1 : 0;
    }

    public function render_usage_telemetry_field(): void
    {
        $consent = (bool) get_option('aidly_website_watchdog_usage_telemetry', false);
        echo '<input type="hidden" name="aidly_website_watchdog_usage_telemetry" value="0" />';
        echo '<label><input type="checkbox" name="aidly_website_watchdog_usage_telemetry" value="1" ' . checked($consent, true, false) . ' /> '
            . esc_html__('Send pseudonymous usage information such as WordPress/Plugin/PHP versions.', 'aidly-website-watchdog') . '</label>';
        echo '<p class="description">' . esc_html__('No incident details, error messages, or custom event data are sent. Help us improve Website Watchdog.', 'aidly-website-watchdog') . '</p>';
        echo '<p class="description">' . esc_html__('A random installation ID is used to count opt-in installations. Reports do not include your site URL or API key.', 'aidly-website-watchdog') . '</p>';
    }

    public function sanitize_api_key($value): string
    {
        if (null === $value) {
            return (string) get_option('aidly_website_watchdog_api_key', '');
        }
        $value = is_string($value) ? trim(wp_unslash($value)) : '';

        return sanitize_text_field($value);
    }

    public function render_section_intro(): void
    {
        echo '<p><strong>' . esc_html__('Connect to Website Watchdog Cloud', 'aidly-website-watchdog') . '</strong></p>';
        echo '<p>' . esc_html__('Get remote uptime monitoring, SSL/domain expiration alerts, and Cloud notifications.', 'aidly-website-watchdog') . '</p>';
        echo '<p><em>' . esc_html__('Your diagnostic data stays on your WordPress site.', 'aidly-website-watchdog') . '</em></p>';
    }

    public function render_api_key_field(): void
    {
        $value = get_option('aidly_website_watchdog_api_key', '');

        echo '<input type="text" id="aidly_website_watchdog_api_key" name="aidly_website_watchdog_api_key" value="' . esc_attr($value) . '" class="regular-text" />';
        echo '<p class="description">' . esc_html__('Enter the API key provided by Website Watchdog.', 'aidly-website-watchdog')
            . ' <a href="' . esc_url(WEBSITE_WATCHDOG_URL) . '/settings" target="_blank" rel="noopener noreferrer">'
            . esc_html__('(Click here to get one)', 'aidly-website-watchdog') . '</a></p>';
    }

    public function render_verification_notice(): void
    {
        if (
            !current_user_can('manage_options') || self::is_api_key_verified()
            || 'cloud' !== get_option('aidly_website_watchdog_notification_method', 'email')
        ) {
            return;
        }

        $api_key = get_option('aidly_website_watchdog_api_key', '');
        if ('' === $api_key) {
            return;
        }

        echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__('Website Watchdog:', 'aidly-website-watchdog') . '</strong> ' . esc_html__('Your API key is not verified, so event delivery is paused until the key is updated and re-validated.', 'aidly-website-watchdog') . '</p></div>';
    }

    public function render_fallback_notice(): void
    {
        if (!current_user_can('manage_options')
            || 'cloud' !== get_option('aidly_website_watchdog_notification_method', 'email')
            || is_email((string) get_option('aidly_website_watchdog_notification_email', ''))) {
            return;
        }
        $url = admin_url('admin.php?page=aidly-website-watchdog-settings');
        echo '<div class="notice notice-warning"><p>' . esc_html__('Website Watchdog: Set a recipient e-mail address to enable fallback incident alerts.', 'aidly-website-watchdog')
            . ' <a href="' . esc_url($url) . '">' . esc_html__('Notification settings', 'aidly-website-watchdog') . '</a></p></div>';
    }

    public function render_storage_notice(): void
    {
        if (!current_user_can('manage_options') || !get_option('aidly_website_watchdog_storage_error', false)) {
            return;
        }

        echo '<div class="notice notice-error"><p><strong>' . esc_html__('Website Watchdog:', 'aidly-website-watchdog') . '</strong> '
            . esc_html__('Local database tables could not be created or updated. Check database permissions and the server error log; incident monitoring may not work until this is resolved.', 'aidly-website-watchdog')
            . '</p></div>';
    }

    public function handle_test_event(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-website-watchdog'));
        }

        check_admin_referer('aidly_website_watchdog_test_event_nonce');

        $action = isset($_POST['event_action']) ? sanitize_key(wp_unslash($_POST['event_action'])) : '';
        $target = isset($_POST['event_target']) ? sanitize_text_field(wp_unslash($_POST['event_target'])) : '';
        $message = isset($_POST['event_message']) ? sanitize_textarea_field(wp_unslash($_POST['event_message'])) : '';

        if ('' === $action || '' === $target || '' === $message) {
            $this->redirect_with_test_result('event', false, __('Action, target, and details are required.', 'aidly-website-watchdog'));
        }

        $sent = Api::capture_event($action, ['message' => $message], $target);
        $this->redirect_with_test_result('event', $sent, $sent ? __('Test event stored locally.', 'aidly-website-watchdog') : __('Test event could not be stored.', 'aidly-website-watchdog'));
    }

    public function handle_test_incident(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-website-watchdog'));
        }

        check_admin_referer('aidly_website_watchdog_test_incident_nonce');

        $details = isset($_POST['incident_details']) ? sanitize_textarea_field(wp_unslash($_POST['incident_details'])) : '';
        $severity = isset($_POST['incident_severity']) ? sanitize_key(wp_unslash($_POST['incident_severity'])) : 'error';
        $source = isset($_POST['incident_source']) ? sanitize_text_field(wp_unslash($_POST['incident_source'])) : '';

        if ('' === $details) {
            $this->redirect_with_test_result('incident', false, __('Incident details are required.', 'aidly-website-watchdog'));
        }

        $sent = Api::capture_incident($details, $severity, '' !== $source ? $source : null);
        $this->redirect_with_test_result('incident', $sent, $sent ? __('Test incident stored locally.', 'aidly-website-watchdog') : __('Test incident could not be stored.', 'aidly-website-watchdog'));
    }

    public function handle_test_error_handler(): void
    {
        $this->authorize_test_handler('aidly_website_watchdog_test_error_handler_nonce');

        $handled = (new ErrorTrapper())->handle_error(E_ERROR, 'Website Watchdog test: simulated PHP error handler event.', __FILE__, __LINE__);
        $message = $handled
            ? __('PHP error handler test triggered. Check your local incident history.', 'aidly-website-watchdog')
            : __('PHP error handler did not handle the simulated error. Check your PHP error reporting configuration.', 'aidly-website-watchdog');
        $this->redirect_with_test_result('error_handler', $handled, $message);
    }

    public function handle_test_exception_handler(): void
    {
        $this->authorize_test_handler('aidly_website_watchdog_test_exception_handler_nonce');

        (new ErrorTrapper())->handle_exception(new \RuntimeException('Website Watchdog test: simulated exception handler event.'));
        $this->redirect_with_test_result('exception_handler', true, __('Exception handler test triggered. Check your local incident history.', 'aidly-website-watchdog'));
    }

    public function handle_test_shutdown_handler(): void
    {
        $this->authorize_test_handler('aidly_website_watchdog_test_shutdown_handler_nonce');

        (new ErrorTrapper())->handle_shutdown([
            'type' => E_ERROR,
            'message' => 'Website Watchdog test: simulated shutdown handler event.',
            'file' => __FILE__,
            'line' => __LINE__,
        ]);
        $this->redirect_with_test_result('shutdown_handler', true, __('Shutdown handler test triggered. Check your local incident history.', 'aidly-website-watchdog'));
    }

    protected function authorize_test_handler(string $nonce_action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-website-watchdog'));
        }

        check_admin_referer($nonce_action);
    }

    protected function redirect_with_test_result(string $type, bool $success, string $message): void
    {
        $url = add_query_arg([
            'page' => 'aidly-website-watchdog-settings',
            'tab' => 'test',
            'aidly_website_watchdog_test' => $type,
            'aidly_website_watchdog_test_status' => $success ? 'success' : 'error',
            'aidly_website_watchdog_test_message' => $message,
        ], admin_url('admin.php'));

        wp_safe_redirect($url);
        exit;
    }

    public function render_test_result(): void
    {
        // Display-only redirect result; no state is changed, and output is escaped.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['aidly_website_watchdog_test_message'], $_GET['aidly_website_watchdog_test_status'])) {
            return;
        }

        $status = 'success' === sanitize_key(wp_unslash($_GET['aidly_website_watchdog_test_status'])) ? 'success' : 'error';
        $message = sanitize_text_field(wp_unslash($_GET['aidly_website_watchdog_test_message']));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        echo '<div class="notice notice-' . esc_attr($status) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }

    public function render_test_forms(): void
    {
?>
        <hr />
        <h2><?php echo esc_html__('Send Test Data', 'aidly-website-watchdog'); ?></h2>
        <p><?php echo esc_html__('Use these forms to record test events and incidents locally. Incident notifications require a verified API key.', 'aidly-website-watchdog'); ?></p>
        <h3><?php echo esc_html__('Custom Event', 'aidly-website-watchdog'); ?></h3>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aidly-website-watchdog-cont-tests">
            <input type="hidden" name="action" value="aidly_website_watchdog_test_event" />
            <?php wp_nonce_field('aidly_website_watchdog_test_event_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_event_action"><?php echo esc_html__('Action', 'aidly-website-watchdog'); ?></label></th>
                    <td><input type="text" id="aidly_website_watchdog_event_action" name="event_action" value="test_event" class="regular-text" required /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_event_target"><?php echo esc_html__('Target', 'aidly-website-watchdog'); ?></label></th>
                    <td><input type="text" id="aidly_website_watchdog_event_target" name="event_target" value="Website Watchdog" class="regular-text" required /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_event_message"><?php echo esc_html__('Details', 'aidly-website-watchdog'); ?></label></th>
                    <td><textarea id="aidly_website_watchdog_event_message" name="event_message" rows="3" class="large-text" required></textarea></td>
                </tr>
            </table>
            <?php submit_button(__('Send Test Event', 'aidly-website-watchdog'), 'primary', 'submit', false); ?>
        </form>
        <h3><?php echo esc_html__('Custom Incident', 'aidly-website-watchdog'); ?></h3>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="aidly-website-watchdog-cont-tests">
            <input type="hidden" name="action" value="aidly_website_watchdog_test_incident" />
            <?php wp_nonce_field('aidly_website_watchdog_test_incident_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_incident_severity"><?php echo esc_html__('Severity', 'aidly-website-watchdog'); ?></label></th>
                    <td>
                        <select id="aidly_website_watchdog_incident_severity" name="incident_severity">
                            <?php foreach (['info', 'warning', 'error', 'critical'] as $severity) : ?>
                                <option value="<?php echo esc_attr($severity); ?>" <?php selected('error', $severity); ?>><?php echo esc_html(ucfirst($severity)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_incident_source"><?php echo esc_html__('Source', 'aidly-website-watchdog'); ?></label></th>
                    <td><input type="text" id="aidly_website_watchdog_incident_source" name="incident_source" value="aidly-website-watchdog-settings" class="regular-text" /></td>
                </tr>
                <tr>
                    <th scope="row"><label for="aidly_website_watchdog_incident_details"><?php echo esc_html__('Details', 'aidly-website-watchdog'); ?></label></th>
                    <td><textarea id="aidly_website_watchdog_incident_details" name="incident_details" rows="3" class="large-text" required></textarea></td>
                </tr>
            </table>
            <?php submit_button(__('Send Test Incident', 'aidly-website-watchdog'), 'primary', 'submit', false); ?>
        </form>
        <h3><?php echo esc_html__('PHP Error Handlers', 'aidly-website-watchdog'); ?></h3>
        <div class="aidly-website-watchdog-cont-tests">
            <p><?php echo esc_html__('These tests invoke the handlers with simulated errors and do not cause a real PHP fatal error. Incidents are stored locally; notifications require a verified API key.', 'aidly-website-watchdog'); ?></p>
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 12px;">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="aidly_website_watchdog_test_error_handler" />
                    <?php wp_nonce_field('aidly_website_watchdog_test_error_handler_nonce'); ?>
                    <?php submit_button(__('Test PHP Error Handler', 'aidly-website-watchdog'), 'primary', 'submit', false); ?>
                </form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="aidly_website_watchdog_test_exception_handler" />
                    <?php wp_nonce_field('aidly_website_watchdog_test_exception_handler_nonce'); ?>
                    <?php submit_button(__('Test Exception Handler', 'aidly-website-watchdog'), 'primary', 'submit', false); ?>
                </form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="aidly_website_watchdog_test_shutdown_handler" />
                    <?php wp_nonce_field('aidly_website_watchdog_test_shutdown_handler_nonce'); ?>
                    <?php submit_button(__('Test Shutdown Handler', 'aidly-website-watchdog'), 'primary', 'submit', false); ?>
                </form>
            </div>
        </div>
    <?php
    }

    protected function get_active_tab(): string
    {
        // Tab selection is read-only navigation.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        return in_array($tab, ['settings', 'test', 'incidents', 'events'], true) ? $tab : 'settings';
    }

    protected function render_tabs(string $active_tab): void
    {
        $tabs = [
            'events' => __('Event History', 'aidly-website-watchdog'),
            'incidents' => __('Incident History', 'aidly-website-watchdog'),
            'test' => __('Send Test Data', 'aidly-website-watchdog'),
            'settings' => __('Notification', 'aidly-website-watchdog'),
        ];

        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $tab => $label) {
            $url = add_query_arg([
                'page' => 'aidly-website-watchdog-settings',
                'tab' => $tab,
            ], admin_url('admin.php'));
            $class = $active_tab === $tab ? ' nav-tab-active' : '';

            echo '<a href="' . esc_url($url) . '" class="nav-tab' . esc_attr($class) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'aidly-website-watchdog'));
        }

    ?>
        <div class="wrap">
            <h1><?php echo esc_html__('Website Watchdog Settings', 'aidly-website-watchdog'); ?></h1>
            <?php $active_tab = $this->get_active_tab(); ?>
            <?php $this->render_tabs($active_tab); ?>
            <?php if ('cloud' === get_option('aidly_website_watchdog_notification_method', 'email') && !self::is_api_key_verified() && '' !== get_option('aidly_website_watchdog_api_key', '')) : ?>
                <div class="notice notice-warning inline">
                    <p><?php echo esc_html__('Warning: this API key is not verified. Events are paused until the key is corrected and re-verified.', 'aidly-website-watchdog'); ?></p>
                </div>
            <?php endif; ?>
            <?php if ('settings' === $active_tab) : ?>
                <?php settings_errors(); ?>
                <form method="post" action="options.php">
                    <?php settings_fields('aidly_website_watchdog_settings_group'); ?>
                    <?php wp_nonce_field('aidly_website_watchdog_settings_action', 'aidly_website_watchdog_settings_nonce'); ?>
                    <?php do_settings_sections('aidly_website_watchdog_settings_group'); ?>
                    <?php submit_button(__('Save Settings', 'aidly-website-watchdog')); ?>
                </form>
            <?php elseif ('test' === $active_tab) : ?>
                <?php $this->render_test_result(); ?>
                <?php $this->render_test_forms(); ?>
            <?php elseif ('incidents' === $active_tab) : ?>
                <?php $this->incidents_view->render(); ?>
            <?php else : ?>
                <?php $this->incidents_view->render_events(); ?>
            <?php endif; ?>
        </div>
<?php
    }
}
