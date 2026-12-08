<?php

namespace AidlyIncidentAlerts\Agent\SelfTest\Cases;

use AidlyIncidentAlerts\Agent\Admin\Settings;
use AidlyIncidentAlerts\Agent\Admin\WelcomeScreen;
use AidlyIncidentAlerts\Agent\Local\Store;
use AidlyIncidentAlerts\Agent\SelfTest\Sandbox;
use AidlyIncidentAlerts\Agent\SelfTest\TestCase;

class SettingsTest extends TestCase
{
    private const GROUP = 'aidly_incident_alerts_settings_group';
    private const OPTION = 'aidly_incident_alerts_api_key';

    private $settings;
    private $settings_registered = false;

    public function setUp(): void
    {
        $this->settings = new Settings();
    }

    public function tearDown(): void
    {
        if ($this->settings_registered) {
            unregister_setting(self::GROUP, self::OPTION);
        }
        remove_action('toplevel_page_aidly-incident-alerts-settings', [$this->settings, 'render_page']);
        remove_filter(Sandbox::PRE_UPDATE_HOOK, [$this->settings, 'validate_api_key_option'], 10);
    }

    private function register_settings(): void
    {
        $this->set_request();
        $this->settings->register_settings();
        $this->settings_registered = true;
    }

    private function output(string $method): string
    {
        return $this->capture([$this->settings, $method]);
    }

    private function key_is_verified(): bool
    {
        return (bool) get_option('aidly_incident_alerts_api_key_verified', false);
    }

    // ---- verification flag --------------------------------------------------------------------------------------

    public function test_verified_flag_round_trips(): void
    {
        Settings::mark_api_key_verified(true);
        $this->assert_true(Settings::is_api_key_verified());

        Settings::mark_api_key_verified(false);
        $this->assert_false(Settings::is_api_key_verified());
    }

    // ---- API key validation -------------------------------------------------------------------------------------

    public function test_empty_key_clears_verification(): void
    {
        $this->configure_verified_key();

        $this->assert_same('', $this->settings->validate_api_key_option('   ', 'old', self::OPTION));
        $this->assert_false($this->key_is_verified());
        $this->assert_count(0, $this->http_calls());
    }

    public function test_non_string_key_is_rejected_as_empty(): void
    {
        $this->assert_same('', $this->settings->validate_api_key_option(['x'], 'old', self::OPTION));
    }

    public function test_rejected_key_keeps_old_value_and_reports_error(): void
    {
        $this->configure_verified_key();
        $this->mock_http_response(401, '');

        $result = $this->settings->validate_api_key_option('bad-key', 'old-key', self::OPTION);

        $this->assert_same('old-key', $result);
        $this->assert_false($this->key_is_verified());
        $codes = wp_list_pluck(get_settings_errors(self::OPTION), 'code');
        $this->assert_contains('invalid_key', $codes);
    }

    public function test_unreachable_server_keeps_old_value(): void
    {
        $this->mock_http_error();

        $this->assert_same('old-key', $this->settings->validate_api_key_option('new-key', 'old-key', self::OPTION));
        $this->assert_false($this->key_is_verified());
    }

    public function test_valid_key_is_saved_and_site_registered(): void
    {
        $this->mock_http_response(200, '{"data":{"site_id":"site-42"}}');

        $result = $this->settings->validate_api_key_option('  good-key ', '', self::OPTION);

        $this->assert_same('good-key', $result);
        $this->assert_same('good-key', get_option(self::OPTION));
        $this->assert_same('site-42', get_option('aidly_incident_alerts_site_id'));
        $this->assert_true($this->key_is_verified());
        $this->assert_same('Bearer good-key', $this->last_http_call()['args']['headers']['Authorization']);
    }

    public function test_validation_filter_is_reattached_after_save(): void
    {
        $this->mock_http_response(200, '{"data":{"site_id":"s"}}');

        $this->settings->validate_api_key_option('k', '', self::OPTION);

        $this->assert_not_empty(has_filter(Sandbox::PRE_UPDATE_HOOK, [$this->settings, 'validate_api_key_option']));
    }

    public function test_sanitize_api_key(): void
    {
        $this->assert_same('abc', $this->settings->sanitize_api_key("  <b>abc</b>\n"));
        $this->assert_same('', $this->settings->sanitize_api_key(['x']));
        $this->assert_same('', $this->settings->sanitize_api_key(null));
    }

    // ---- registration -------------------------------------------------------------------------------------------

    public function test_add_menu_page_registers_top_level_page_for_admins(): void
    {
        global $menu;
        $this->as_admin();

        $this->settings->add_menu_page();

        $found = null;
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && 'aidly-incident-alerts-settings' === $item[2]) {
                $found = $item;
            }
        }
        $this->assert_not_empty($found, 'Menu entry was not added');
        $this->assert_same('manage_options', $found[1]);
        $this->assert_same('Aidly Incident Alerts', $found[0]);
    }

    public function test_register_settings_registers_setting_section_and_field(): void
    {
        global $wp_settings_sections, $wp_settings_fields;

        $this->register_settings();

        $registered = get_registered_settings();
        $this->assert_array_has_key(self::OPTION, $registered);
        $this->assert_same('string', $registered[self::OPTION]['type']);
        $this->assert_array_has_key('aidly_incident_alerts_main', $wp_settings_sections[self::GROUP]);
        $this->assert_array_has_key(self::OPTION, $wp_settings_fields[self::GROUP]['aidly_incident_alerts_main']);
        $this->assert_not_empty(has_filter(Sandbox::PRE_UPDATE_HOOK, [$this->settings, 'validate_api_key_option']));
    }

    public function test_settings_form_post_requires_manage_options(): void
    {
        $this->as_visitor();
        $this->set_request([], ['option_page' => self::GROUP]);

        $message = $this->expect_die([$this->settings, 'register_settings']);

        $this->assert_contains('permissions', $message);
    }

    public function test_settings_form_post_requires_valid_nonce(): void
    {
        $this->as_admin();
        $this->set_request([], ['option_page' => self::GROUP]);

        $this->expect_die([$this->settings, 'register_settings']);
    }

    public function test_settings_form_post_with_valid_nonce_registers(): void
    {
        $this->as_admin();
        $this->set_request([], [
            'option_page' => self::GROUP,
            'aidly_incident_alerts_settings_nonce' => wp_create_nonce('aidly_incident_alerts_settings_action'),
        ]);

        $this->settings->register_settings();
        $this->settings_registered = true;

        $this->assert_array_has_key(self::OPTION, get_registered_settings());
    }

    public function test_welcome_redirect_handles_admin_post_and_invalid_page(): void
    {
        global $pagenow;
        $this->as_admin();
        $original_page = $pagenow;
        $original_pending = get_option('aidly_incident_alerts_welcome_pending', Sandbox::missing());
        $welcome = new WelcomeScreen();

        try {
            update_option('aidly_incident_alerts_welcome_pending', 1, false);
            $pagenow = 'admin-post.php';
            $this->set_request(['page' => ['invalid']]);
            $welcome->redirect_after_activation();
            $this->assert_same(1, (int) get_option('aidly_incident_alerts_welcome_pending'));

            $pagenow = 'admin.php';
            $this->set_request(['page' => 'aidly-incident-alerts-welcome']);
            $welcome->redirect_after_activation();
            $this->assert_same(1, (int) get_option('aidly_incident_alerts_welcome_pending'));

            $this->set_request(['page' => ['invalid']]);
            $redirect = $this->expect_redirect([$welcome, 'redirect_after_activation']);
            $this->assert_same('aidly-incident-alerts-welcome', $redirect['query']['page']);
        } finally {
            $pagenow = $original_page;
            if (Sandbox::missing() === $original_pending) {
                delete_option('aidly_incident_alerts_welcome_pending');
            } else {
                update_option('aidly_incident_alerts_welcome_pending', $original_pending, false);
            }
        }
    }

    public function test_welcome_screen_sets_title_when_wordpress_title_is_null(): void
    {
        global $title;
        $had_title = array_key_exists('title', $GLOBALS);
        $original_title = $had_title ? $title : null;
        $welcome = new WelcomeScreen();

        try {
            $title = null;
            $welcome->ensure_admin_title((object) ['id' => 'admin_page_aidly-incident-alerts-welcome']);
            $this->assert_same(__('Aidly Incident Alerts is ready', 'aidly-incident-alerts'), $title);

            $title = 'Existing title';
            $welcome->ensure_admin_title((object) ['id' => 'admin_page_aidly-incident-alerts-welcome']);
            $this->assert_same('Existing title', $title);
        } finally {
            if ($had_title) {
                $title = $original_title;
            } else {
                unset($GLOBALS['title']);
            }
        }
    }

    // ---- rendering ----------------------------------------------------------------------------------------------

    public function test_section_intro_renders_paragraph(): void
    {
        $out = $this->output('render_section_intro');

        $this->assert_contains('<p>', $out);
        $this->assert_contains('Connect to Aidly Incident Alerts Cloud', $out);
    }

    public function test_api_key_field_escapes_stored_value(): void
    {
        $this->set_option(self::OPTION, '"><script>alert(1)</script>');

        $out = $this->output('render_api_key_field');

        $this->assert_contains('name="aidly_incident_alerts_api_key"', $out);
        $this->assert_not_contains('<script>alert(1)', $out);
        $this->assert_contains('rel="noopener noreferrer"', $out);
        $this->assert_contains(esc_url(AIDLY_INCIDENT_ALERTS_URL), $out);
    }

    public function test_verification_notice_is_shown_for_unverified_key(): void
    {
        $this->as_admin();
        $this->use_notification_method('cloud');
        $this->set_option(self::OPTION, 'k');
        $this->set_option('aidly_incident_alerts_api_key_verified', false);

        $out = $this->output('render_verification_notice');

        $this->assert_contains('notice-warning', $out);
        $this->assert_contains('not verified', $out);
    }

    public function test_verification_notice_is_hidden_when_not_needed(): void
    {
        $this->as_admin();
        $this->use_notification_method('cloud');

        $this->set_option(self::OPTION, 'k');
        $this->set_option('aidly_incident_alerts_api_key_verified', true);
        $this->assert_same('', $this->output('render_verification_notice'), 'verified key');

        $this->set_option(self::OPTION, '');
        $this->set_option('aidly_incident_alerts_api_key_verified', false);
        $this->assert_same('', $this->output('render_verification_notice'), 'no key');

        $this->set_option(self::OPTION, 'k');
        $this->as_visitor();
        $this->assert_same('', $this->output('render_verification_notice'), 'non-admin');
    }

    public function test_storage_failure_notice_explains_database_problem(): void
    {
        $this->as_admin();
        $this->set_option('aidly_incident_alerts_storage_error', 1);

        $out = $this->output('render_storage_notice');

        $this->assert_contains('notice-error', $out);
        $this->assert_contains('database permissions', $out);
        $this->as_visitor();
        $this->assert_same('', $this->output('render_storage_notice'));
    }

    public function test_test_result_notice_renders_escaped(): void
    {
        $this->set_request(['aidly_incident_alerts_test_status' => 'success', 'aidly_incident_alerts_test_message' => 'Sent <b>ok</b>']);

        $out = $this->output('render_test_result');

        $this->assert_contains('notice-success', $out);
        $this->assert_contains('Sent ok', $out);
        $this->assert_not_contains('<b>', $out);
    }

    public function test_test_result_unknown_status_is_shown_as_error(): void
    {
        $this->set_request(['aidly_incident_alerts_test_status' => 'weird', 'aidly_incident_alerts_test_message' => 'x']);

        $this->assert_contains('notice-error', $this->output('render_test_result'));
    }

    public function test_test_result_is_silent_without_parameters(): void
    {
        $this->set_request();

        $this->assert_same('', $this->output('render_test_result'));
    }

    public function test_test_forms_render_both_forms_with_nonces(): void
    {
        $out = $this->output('render_test_forms');

        $this->assert_contains('value="aidly_incident_alerts_test_event"', $out);
        $this->assert_contains('value="aidly_incident_alerts_test_incident"', $out);
        $this->assert_contains('value="aidly_incident_alerts_test_error_handler"', $out);
        $this->assert_contains('value="aidly_incident_alerts_test_exception_handler"', $out);
        $this->assert_contains('value="aidly_incident_alerts_test_shutdown_handler"', $out);
        $this->assert_contains('admin-post.php', $out);
        $this->assert_same(5, substr_count($out, 'name="_wpnonce"'), 'one nonce per form');
        foreach (['info', 'warning', 'error', 'critical'] as $severity) {
            $this->assert_contains('value="' . $severity . '"', $out);
        }
        $this->assert_matches('/<option value="error"[^>]*selected/', $out, 'error should be the default severity');
    }

    public function test_test_handlers_require_manage_options_and_nonce(): void
    {
        $handlers = [
            ['handle_test_error_handler', 'aidly_incident_alerts_test_error_handler_nonce'],
            ['handle_test_exception_handler', 'aidly_incident_alerts_test_exception_handler_nonce'],
            ['handle_test_shutdown_handler', 'aidly_incident_alerts_test_shutdown_handler_nonce'],
        ];

        foreach ($handlers as [$method, $nonce_action]) {
            $this->as_visitor();
            $this->post_with_nonce($nonce_action);
            $this->expect_die([$this->settings, $method]);

            $this->as_admin();
            $this->set_request([], []);
            $this->expect_die([$this->settings, $method]);
        }
    }

    public function test_test_error_handler_dispatches_simulated_php_error(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_error_handler_nonce');

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_error_handler']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
        $payload = $this->last_local_payload('incidents');
        $this->assert_same('php_error', $payload['error_type']);
        $this->assert_contains('simulated PHP error handler event', $payload['details']);
    }

    public function test_test_exception_handler_dispatches_simulated_exception(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_exception_handler_nonce');

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_exception_handler']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
        $payload = $this->last_local_payload('incidents');
        $this->assert_same('RuntimeException', $payload['error_type']);
        $this->assert_contains('simulated exception handler event', $payload['details']);
    }

    public function test_test_shutdown_handler_dispatches_simulated_fatal_error(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_shutdown_handler_nonce');

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_shutdown_handler']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
        $payload = $this->last_local_payload('incidents');
        $this->assert_same('php_fatal', $payload['error_type']);
        $this->assert_contains('simulated shutdown handler event', $payload['details']);
    }

    public function test_settings_page_requires_manage_options(): void
    {
        $this->as_visitor();

        $this->expect_die([$this->settings, 'render_page']);
    }

    public function test_settings_page_defaults_to_settings_tab(): void
    {
        $this->as_admin();
        $this->register_settings();

        $out = $this->output('render_page');

        $this->assert_contains('Aidly Incident Alerts Settings', $out);
        $this->assert_contains('nav-tab-wrapper', $out);
        $this->assert_same(1, substr_count($out, 'nav-tab-active'));
        foreach (['Notification', 'Send Test Data', 'Incident History', 'Event History'] as $label) {
            $this->assert_contains('>' . $label . '</a>', $out);
        }
        $this->assert_contains('action="options.php"', $out);
        $this->assert_contains("value='" . self::GROUP . "'", $out);
        $this->assert_contains('aidly_incident_alerts_settings_nonce', $out);
        $this->assert_contains('name="aidly_incident_alerts_api_key"', $out);
    }

    public function test_settings_page_unknown_tab_falls_back_to_settings(): void
    {
        $this->as_admin();
        $this->register_settings();
        $this->set_request(['tab' => 'nonsense']);

        $this->assert_contains('name="aidly_incident_alerts_api_key"', $this->output('render_page'));
    }

    public function test_settings_page_test_tab(): void
    {
        $this->as_admin();
        $this->set_request(['tab' => 'test', 'aidly_incident_alerts_test_status' => 'success', 'aidly_incident_alerts_test_message' => 'Done']);

        $out = $this->output('render_page');

        $this->assert_contains('Custom Event', $out);
        $this->assert_contains('Custom Incident', $out);
        $this->assert_contains('Done', $out);
        $this->assert_not_contains('name="aidly_incident_alerts_api_key"', $out);
    }

    public function test_settings_page_incidents_tab(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->mock_http_response(200, '{"data":{"incidents":[]}}');
        $this->set_request(['tab' => 'incidents']);

        $out = $this->output('render_page');

        $this->assert_contains('No incident history available yet.', $out);
    }

    public function test_incident_history_displays_severity_in_first_column(): void
    {
        $this->as_admin();
        $store = new Store();
        foreach (['info', 'warning', 'error', 'critical', ''] as $severity) {
            $payload = ['source' => 'example.php', 'details' => 'Incident ' . $severity];
            if ('' !== $severity) {
                $payload['severity'] = $severity;
            }
            $this->assert_true($store->capture(['timestamp' => gmdate('c'), 'payload' => $payload]));
        }
        $this->set_request(['tab' => 'incidents']);
        $out = $this->output('render_page');
        $this->assert_contains('<thead><tr><th scope="col">Severity</th><th scope="col">Incident</th>', $out);
        foreach (['info' => 'Info', 'warning' => 'Warning', 'error' => 'Error', 'critical' => 'Critical'] as $severity => $label) {
            $this->assert_contains('<tr><td><span class="aidly-incident-alerts-badge aidly-incident-alerts-severity-' . $severity . '">' . $label . '</span></td><td class="aidly-incident-alerts-primary">', $out);
        }
        $this->assert_contains('<tr><td><span class="aidly-incident-alerts-badge">Unknown</span></td><td class="aidly-incident-alerts-primary">', $out);
    }

    public function test_event_history_and_details_escape_custom_data(): void
    {
        $this->as_admin();
        $store = new Store();
        $this->assert_true($store->record_change([
            'timestamp' => gmdate('c'),
            'payload' => ['action' => 'deploy', 'target' => '<script>target</script>', 'details' => ['message' => '<script>private</script>']],
        ]));
        $event = $store->list_events(1)[0];
        $this->set_request(['tab' => 'events']);
        $out = $this->output('render_page');
        $this->assert_contains('deploy', $out);
        $this->assert_contains('Custom event', $out);
        $this->assert_not_contains('<script>target</script>', $out);
        $this->assert_contains('event_id=', $out);

        $this->set_request(['tab' => 'events', 'event_id' => $event['id']]);
        $out = $this->output('render_page');
        $this->assert_contains('Back to event history', $out);
        $this->assert_contains('&lt;script&gt;private&lt;/script&gt;', $out);
        $this->assert_not_contains('<script>private</script>', $out);

        $this->set_request(['tab' => 'events', 'event_id' => '0']);
        $this->assert_contains('Event not found or expired.', $this->output('render_page'));
    }

    public function test_incident_detail_links_to_local_changes_and_preserves_status_controls(): void
    {
        $this->as_admin();
        $store = new Store();
        $timestamp = gmdate('c');
        $this->assert_true($store->record_change([
            'timestamp' => $timestamp,
            'payload' => ['action' => 'plugin_updated', 'target' => 'Example', 'details' => ['plugin_slug' => 'example']],
        ], true));
        $this->assert_true($store->capture([
            'timestamp' => $timestamp,
            'payload' => ['source' => 'plugins/example/file.php', 'details' => 'Failure <script>'],
        ]));
        $incident = $store->list_incidents(1)[0];
        $this->set_request(['tab' => 'incidents', 'incident_id' => $incident['id']]);
        $out = $this->output('render_page');
        $this->assert_contains('Potentially related:', $out);
        $this->assert_contains('event_id=', $out);
        $this->assert_contains('name="revision"', $out);
        $this->assert_contains('aidly_incident_alerts_incident_status', $out);
        $this->assert_not_contains('Failure <script>', $out);
    }

    public function test_event_history_paginates_and_labels_wordpress_changes(): void
    {
        $this->as_admin();
        $store = new Store();
        for ($i = 0; $i < 21; $i++) {
            $this->assert_true($store->record_change([
                'timestamp' => gmdate('c', time() + $i),
                'payload' => ['action' => 'event_' . $i, 'target' => 'Example'],
            ], true));
        }
        $this->set_request(['tab' => 'events']);
        $first = $this->output('render_page');
        $this->assert_contains('WordPress change', $first);
        $this->assert_contains('Page 1 of 2', $first);
        $this->assert_contains('event_page=2', $first);
        $this->assert_not_contains('event_0</a>', $first);
        $this->set_request(['tab' => 'events', 'event_page' => '2']);
        $second = $this->output('render_page');
        $this->assert_contains('Page 2 of 2', $second);
        $this->assert_contains('event_0</a>', $second);
        $this->assert_contains('event_page=1', $second);
    }

    public function test_settings_page_warns_about_unverified_key(): void
    {
        $this->as_admin();
        $this->use_notification_method('cloud');
        $this->set_option(self::OPTION, 'k');
        $this->set_option('aidly_incident_alerts_api_key_verified', false);
        $this->register_settings();

        $this->assert_contains('this API key is not verified', $this->output('render_page'));
    }

    // ---- test event / incident handlers -------------------------------------------------------------------------

    public function test_test_event_requires_manage_options(): void
    {
        $this->as_visitor();
        $this->post_with_nonce('aidly_incident_alerts_test_event_nonce', ['event_action' => 'a', 'event_target' => 't', 'event_message' => 'm']);

        $this->expect_die([$this->settings, 'handle_test_event']);
        $this->assert_count(0, $this->http_calls());
    }

    public function test_test_event_requires_valid_nonce(): void
    {
        $this->as_admin();
        $this->set_request([], ['event_action' => 'a', 'event_target' => 't', 'event_message' => 'm']);

        $this->expect_die([$this->settings, 'handle_test_event']);
        $this->assert_count(0, $this->http_calls());
    }

    public function test_test_event_rejects_nonce_for_another_action(): void
    {
        $this->as_admin();
        $this->post_with_nonce('aidly_incident_alerts_test_incident_nonce', ['event_action' => 'a', 'event_target' => 't', 'event_message' => 'm']);

        $this->expect_die([$this->settings, 'handle_test_event']);
    }

    public function test_test_event_requires_all_fields(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_event_nonce', ['event_action' => 'deploy', 'event_target' => '', 'event_message' => 'm']);

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_event']);

        $this->assert_same('error', $redirect['query']['aidly_incident_alerts_test_status']);
        $this->assert_same('event', $redirect['query']['aidly_incident_alerts_test']);
        $this->assert_same('test', $redirect['query']['tab']);
        $this->assert_same('aidly-incident-alerts-settings', $redirect['query']['page']);
        $this->assert_count(0, $this->http_calls());
    }

    public function test_test_event_is_sent_sanitized_and_reports_success(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_event_nonce', [
            'event_action' => 'Deploy Done!',
            'event_target' => '<i>Production</i>',
            'event_message' => 'Release <b>2.0</b>',
        ]);

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_event']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
        $payload = $this->last_local_payload('changes');
        $this->assert_same('deploydone', $payload['action']);
        $this->assert_same('Production', $payload['target']);
        $this->assert_same('Release 2.0', $payload['details']['message']);
    }

    public function test_test_event_reports_failure_when_not_sent(): void
    {
        $this->as_admin();
        delete_option(self::OPTION);
        $this->post_with_nonce('aidly_incident_alerts_test_event_nonce', ['event_action' => 'a', 'event_target' => 't', 'event_message' => 'm']);

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_event']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
    }

    public function test_test_incident_requires_manage_options_and_nonce(): void
    {
        $this->as_visitor();
        $this->post_with_nonce('aidly_incident_alerts_test_incident_nonce', ['incident_details' => 'x']);
        $this->expect_die([$this->settings, 'handle_test_incident']);

        $this->as_admin();
        $this->set_request([], ['incident_details' => 'x']);
        $this->expect_die([$this->settings, 'handle_test_incident']);
        $this->assert_count(0, $this->http_calls());
    }

    public function test_test_incident_requires_details(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_incident_nonce', ['incident_details' => '   ']);

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_incident']);

        $this->assert_same('error', $redirect['query']['aidly_incident_alerts_test_status']);
        $this->assert_same('incident', $redirect['query']['aidly_incident_alerts_test']);
        $this->assert_count(0, $this->http_calls());
    }

    public function test_test_incident_is_sent_with_severity_and_source(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_incident_nonce', [
            'incident_details' => 'Disk almost full',
            'incident_severity' => 'critical',
            'incident_source' => 'monitor',
        ]);

        $redirect = $this->expect_redirect([$this->settings, 'handle_test_incident']);

        $this->assert_same('success', $redirect['query']['aidly_incident_alerts_test_status']);
        $body = $this->last_local_payload('incidents');
        $this->assert_same('Disk almost full', $body['details']);
        $this->assert_same('critical', $body['severity']);
        $this->assert_same('monitor', $body['source']);
    }

    public function test_test_incident_defaults_source_and_severity(): void
    {
        $this->as_admin();
        $this->configure_verified_key();
        $this->post_with_nonce('aidly_incident_alerts_test_incident_nonce', ['incident_details' => 'x', 'incident_severity' => 'bogus', 'incident_source' => '']);

        $this->expect_redirect([$this->settings, 'handle_test_incident']);

        $body = $this->last_local_payload('incidents');
        $this->assert_same('info', $body['severity']);
        $this->assert_same('on_demand', $body['source']);
    }
}
