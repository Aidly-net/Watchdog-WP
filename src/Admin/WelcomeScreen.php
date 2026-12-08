<?php

namespace AidlyIncidentAlerts\Agent\Admin;

use AidlyIncidentAlerts\Agent\UsageTelemetry;

class WelcomeScreen
{
    public function register(): void
    {
        add_action('admin_init', [$this, 'redirect_after_activation'], 1);
        add_action('current_screen', [$this, 'ensure_admin_title']);
        add_action('admin_menu', [$this, 'add_page']);
        add_action('admin_post_aidly_incident_alerts_complete_welcome', [$this, 'complete']);
    }

    public function ensure_admin_title($screen): void
    {
        if (!is_object($screen) || !isset($screen->id) || 'admin_page_aidly-incident-alerts-welcome' !== $screen->id) {
            return;
        }

        global $title;
        if (!isset($title) || !is_string($title)) {
            $title = __('Aidly Incident Alerts is ready', 'aidly-incident-alerts');
        }
    }

    public function redirect_after_activation(): void
    {
        global $pagenow;
        // The page parameter only prevents a redirect loop; it does not change settings.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (
            !get_option('aidly_incident_alerts_welcome_pending', false)
            || !current_user_can('manage_options')
            || 'admin-post.php' === $pagenow
            || 'aidly-incident-alerts-welcome' === $page
        ) {
            return;
        }

        delete_option('aidly_incident_alerts_welcome_pending');
        wp_safe_redirect(admin_url('admin.php?page=aidly-incident-alerts-welcome'));
        exit;
    }

    public function add_page(): void
    {
        add_submenu_page(
            null,
            __('Aidly Incident Alerts is ready', 'aidly-incident-alerts'),
            __('Welcome', 'aidly-incident-alerts'),
            'manage_options',
            'aidly-incident-alerts-welcome',
            [$this, 'render']
        );
    }

    public function complete(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-incident-alerts'));
        }
        check_admin_referer('aidly_incident_alerts_complete_welcome');

        $consent = isset($_POST['send_usage'])
            && '1' === sanitize_text_field(wp_unslash($_POST['send_usage']));
        UsageTelemetry::set_consent($consent);
        update_option('aidly_incident_alerts_welcome_completed', 1, false);
        delete_option('aidly_incident_alerts_welcome_pending');

        wp_safe_redirect(admin_url('admin.php?page=aidly-incident-alerts-settings'));
        exit;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'aidly-incident-alerts'));
        }
        if (get_option('aidly_incident_alerts_welcome_completed', false)) {
            wp_safe_redirect(admin_url('admin.php?page=aidly-incident-alerts-settings'));
            exit;
        }
?>
        <div class="wrap aidly-incident-alerts-welcome">
            <h1><?php echo esc_html__('Aidly Incident Alerts is ready.', 'aidly-incident-alerts'); ?></h1>
            <p><?php echo esc_html__('Your site is being monitored locally.', 'aidly-incident-alerts'); ?></p>
            <p><?php echo esc_html__('Incidents and detailed diagnostic data stay on this site.', 'aidly-incident-alerts'); ?></p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="aidly_incident_alerts_complete_welcome" />
                <?php wp_nonce_field('aidly_incident_alerts_complete_welcome'); ?>
                <p>
                    <label>
                        <input type="checkbox" name="send_usage" value="1" />
                        <?php echo esc_html__('Send pseudonymous usage information such as WordPress/Plugin/PHP versions.', 'aidly-incident-alerts'); ?>
                        <strong><?php echo esc_html__('No incident details, error messages, or custom event data are sent.', 'aidly-incident-alerts'); ?></strong>
                    </label>
                </p>
                <p class="description"><?php echo esc_html__('Help us improve Aidly Incident Alerts.', 'aidly-incident-alerts'); ?></p>
                <p class="description"><?php echo esc_html__('A random installation ID is used to count opt-in installations. Reports do not include your site URL or API key.', 'aidly-incident-alerts'); ?></p>

                <h2><?php echo esc_html__('Want remote monitoring?', 'aidly-incident-alerts'); ?></h2>
                <p><a class="button button-secondary" href="<?php echo esc_url(AIDLY_INCIDENT_ALERTS_URL); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html__('Connect Aidly Incident Alerts Cloud', 'aidly-incident-alerts'); ?> &rarr;</a></p>

                <div class="aidly-incident-alerts-welcome-actions">
                    <?php submit_button(__('Done', 'aidly-incident-alerts'), 'primary', 'submit', false); ?>
                </div>
            </form>
        </div>
<?php
    }
}
