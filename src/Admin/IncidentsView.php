<?php

namespace AidlyIncidentAlerts\Agent\Admin;

use AidlyIncidentAlerts\Agent\Local\Store;

class IncidentsView
{
    public function handle_status(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions to perform this action.', 'aidly-incident-alerts'));
        }
        check_admin_referer('aidly_incident_alerts_incident_status');
        $id = isset($_POST['incident_id']) ? sanitize_text_field(wp_unslash($_POST['incident_id'])) : '';
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
        $revision = isset($_POST['revision']) ? absint($_POST['revision']) : 0;
        $store = new Store();
        $result = $store->install()
            ? $store->update_status($id, $revision, $status, isset($_POST['mute_future']))
            : 'error';
        wp_safe_redirect(add_query_arg('status_result', $result, $this->incident_url($id)));
        exit;
    }

    public function render(): void
    {
        $store = new Store();
        echo '<section class="aidly-incident-alerts-history"><h2>' . esc_html__('Incident History', 'aidly-incident-alerts') . '</h2>';
        if (!$store->install()) {
            $this->error(__('Local incident storage is unavailable.', 'aidly-incident-alerts'));
            echo '</section>';
            return;
        }
        $id = isset($_GET['incident_id']) ? sanitize_text_field(wp_unslash($_GET['incident_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $result = isset($_GET['status_result']) ? sanitize_key(wp_unslash($_GET['status_result'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ('' !== $result) {
            $message = 'ok' === $result ? __('Status updated.', 'aidly-incident-alerts') : __('Status could not be updated; refresh and try again.', 'aidly-incident-alerts');
            echo '<div class="notice notice-' . ('ok' === $result ? 'success' : 'error') . ' inline"><p>' . esc_html($message) . '</p></div>';
        }
        if ('' === $id) {
            $this->render_incident_list($store);
        } else {
            $incident = $store->get_incident($id);
            if (false === $incident) {
                $this->error(__('Incident could not be loaded.', 'aidly-incident-alerts'));
            } elseif ($incident) {
                $this->render_incident($store, $incident);
            } else {
                $this->error(__('Incident not found or expired.', 'aidly-incident-alerts'));
            }
        }
        echo '</section>';
    }

    public function render_events(): void
    {
        $store = new Store();
        echo '<section class="aidly-incident-alerts-history"><h2>' . esc_html__('Event History', 'aidly-incident-alerts') . '</h2>';
        if (!$store->install()) {
            $this->error(__('Local event storage is unavailable.', 'aidly-incident-alerts'));
        } elseif (isset($_GET['event_id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $id = absint($_GET['event_id']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $event = $store->get_event($id);
            if (false === $event) {
                $this->error(__('Event could not be loaded.', 'aidly-incident-alerts'));
            } elseif (!$event) {
                $this->error(__('Event not found or expired.', 'aidly-incident-alerts'));
            } else {
                $this->render_event($event);
            }
        } else {
            $this->render_event_list($store);
        }
        echo '</section>';
    }

    private function render_incident_list(Store $store): void
    {
        $page = isset($_GET['incident_page']) ? max(1, absint($_GET['incident_page'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $incidents = $store->list_incidents($page);
        $count = $store->count_incidents();
        echo '<p class="aidly-incident-alerts-intro">' . esc_html__('Incidents are grouped and stored on this site for 30 days after they were last seen.', 'aidly-incident-alerts') . '</p>';
        if (null === $incidents || null === $count) {
            $this->error(__('Incidents could not be loaded.', 'aidly-incident-alerts'));
            return;
        }
        if (!$incidents && 1 === $page) {
            echo '<div class="aidly-incident-alerts-empty">' . esc_html__('No incident history available yet.', 'aidly-incident-alerts') . '</div>';
            return;
        }
        $severity_labels = [
            'info' => __('Info', 'aidly-incident-alerts'),
            'warning' => __('Warning', 'aidly-incident-alerts'),
            'error' => __('Error', 'aidly-incident-alerts'),
            'critical' => __('Critical', 'aidly-incident-alerts'),
        ];
        echo '<div class="aidly-incident-alerts-table-wrap"><table class="widefat striped aidly-incident-alerts-table"><thead><tr><th scope="col">' . esc_html__('Severity', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Incident', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Occurrences', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Last seen (UTC)', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Status', 'aidly-incident-alerts') . '</th></tr></thead><tbody>';
        foreach ($incidents as $incident) {
            $payload = json_decode($incident['payload'], true);
            $message = is_array($payload) && !empty($payload['details']) ? (string) $payload['details'] : __('Incident details unavailable', 'aidly-incident-alerts');
            $severity = is_array($payload) && isset($payload['severity']) && is_string($payload['severity']) ? $payload['severity'] : '';
            $known_severity = isset($severity_labels[$severity]);
            echo '<tr><td><span class="aidly-incident-alerts-badge' . ($known_severity ? ' aidly-incident-alerts-severity-' . esc_attr($severity) : '') . '">' . esc_html($known_severity ? $severity_labels[$severity] : __('Unknown', 'aidly-incident-alerts')) . '</span></td><td class="aidly-incident-alerts-primary"><a href="' . esc_url($this->incident_url($incident['id'])) . '">' . esc_html($message) . '</a>';
            if (is_array($payload) && !empty($payload['source'])) {
                echo '<span class="aidly-incident-alerts-secondary">' . esc_html((string) $payload['source']) . '</span>';
            }
            echo '</td><td>' . esc_html((string) $incident['occurrences']) . '</td><td>' . esc_html($incident['last_seen']) . '</td><td><span class="aidly-incident-alerts-badge aidly-incident-alerts-status-' . esc_attr(sanitize_key($incident['status'])) . '">' . esc_html($this->status_label($incident['status'])) . '</span></td></tr>';
        }
        echo '</tbody></table></div>';
        $this->pagination('incidents', 'incident_page', $page, $count);
    }

    private function render_event_list(Store $store): void
    {
        $page = isset($_GET['event_page']) ? max(1, absint($_GET['event_page'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $events = $store->list_events($page);
        $count = $store->count_events();
        echo '<p class="aidly-incident-alerts-intro">' . esc_html__('WordPress changes and custom events are stored on this site for 30 days.', 'aidly-incident-alerts') . '</p>';
        if (null === $events || null === $count) {
            $this->error(__('Events could not be loaded.', 'aidly-incident-alerts'));
            return;
        }
        if (!$events && 1 === $page) {
            echo '<div class="aidly-incident-alerts-empty">' . esc_html__('No event history available yet.', 'aidly-incident-alerts') . '</div>';
            return;
        }
        echo '<div class="aidly-incident-alerts-table-wrap"><table class="widefat striped aidly-incident-alerts-table"><thead><tr><th scope="col">' . esc_html__('Event', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Target', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Type', 'aidly-incident-alerts') . '</th><th scope="col">' . esc_html__('Occurred (UTC)', 'aidly-incident-alerts') . '</th></tr></thead><tbody>';
        foreach ($events as $event) {
            $payload = json_decode($event['payload'], true);
            $action = is_array($payload) && !empty($payload['action']) ? (string) $payload['action'] : __('Event details unavailable', 'aidly-incident-alerts');
            $target = is_array($payload) && isset($payload['target']) && is_scalar($payload['target']) ? (string) $payload['target'] : '';
            echo '<tr><td class="aidly-incident-alerts-primary"><a href="' . esc_url($this->event_url((int) $event['id'])) . '">' . esc_html($action) . '</a></td><td>' . esc_html($target) . '</td><td>' . esc_html($this->event_type($event)) . '</td><td>' . esc_html($event['occurred_at']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        $this->pagination('events', 'event_page', $page, $count);
    }

    private function render_event(array $event): void
    {
        $payload = json_decode($event['payload'], true);
        echo '<p><a class="aidly-incident-alerts-back" href="' . esc_url($this->event_url()) . '">&larr; ' . esc_html__('Back to event history', 'aidly-incident-alerts') . '</a></p>';
        if (!is_array($payload)) {
            $this->error(__('Event data is invalid.', 'aidly-incident-alerts'));
            return;
        }
        echo '<div class="aidly-incident-alerts-card"><h3>' . esc_html((string) ($payload['action'] ?? __('Event', 'aidly-incident-alerts'))) . '</h3>';
        $this->fields([
            __('Target', 'aidly-incident-alerts') => $payload['target'] ?? '',
            __('Type', 'aidly-incident-alerts') => $this->event_type($event),
            __('Occurred (UTC)', 'aidly-incident-alerts') => $event['occurred_at'],
            __('Old version', 'aidly-incident-alerts') => $payload['old_version'] ?? '',
            __('New version', 'aidly-incident-alerts') => $payload['new_version'] ?? '',
        ]);
        if (isset($payload['details'])) {
            echo '<h4>' . esc_html__('Details', 'aidly-incident-alerts') . '</h4>';
            $this->render_data($payload['details']);
        }
        echo '</div>';
    }

    private function render_incident(Store $store, array $incident): void
    {
        $payload = json_decode($incident['payload'], true);
        echo '<p><a class="aidly-incident-alerts-back" href="' . esc_url($this->incident_url()) . '">&larr; ' . esc_html__('Back to incident history', 'aidly-incident-alerts') . '</a></p>';
        if (!is_array($payload)) {
            $this->error(__('Incident data is invalid.', 'aidly-incident-alerts'));
            return;
        }
        echo '<div class="aidly-incident-alerts-detail-grid"><div><div class="aidly-incident-alerts-card"><span class="aidly-incident-alerts-badge aidly-incident-alerts-status-' . esc_attr(sanitize_key($incident['status'])) . '">' . esc_html($this->status_label($incident['status'])) . '</span>';
        echo '<h3 class="aidly-incident-alerts-incident-title">' . esc_html((string) ($payload['details'] ?? '')) . '</h3>';
        $this->fields([
            __('Source', 'aidly-incident-alerts') => $payload['source'] ?? '',
            __('Severity', 'aidly-incident-alerts') => $payload['severity'] ?? '',
            __('Error type', 'aidly-incident-alerts') => $payload['error_type'] ?? '',
            __('URL', 'aidly-incident-alerts') => $payload['url'] ?? '',
            __('PHP version', 'aidly-incident-alerts') => $payload['php_version'] ?? '',
            __('WordPress version', 'aidly-incident-alerts') => $payload['wp_version'] ?? '',
            __('Occurrences', 'aidly-incident-alerts') => $incident['occurrences'],
            __('First seen (UTC)', 'aidly-incident-alerts') => $incident['first_seen'],
            __('Last seen (UTC)', 'aidly-incident-alerts') => $incident['last_seen'],
        ]);
        if (!empty($payload['stack_trace']) && is_array($payload['stack_trace'])) {
            echo '<h4>' . esc_html__('Stack trace', 'aidly-incident-alerts') . '</h4><pre class="aidly-incident-alerts-code">' . esc_html(implode("\n", $payload['stack_trace'])) . '</pre>';
        }
        echo '</div>';
        $changes = $store->recent_changes(strtotime($incident['last_seen'] . ' UTC'));
        echo '<div class="aidly-incident-alerts-card"><h3>' . esc_html__('Recent changes (15 minutes)', 'aidly-incident-alerts') . '</h3>';
        if (null === $changes) {
            $this->error(__('Recent changes could not be loaded.', 'aidly-incident-alerts'));
        } elseif (!$changes) {
            echo '<p>' . esc_html__('No recent changes found.', 'aidly-incident-alerts') . '</p>';
        } else {
            $source = (string) ($payload['source'] ?? '');
            $preferred = null;
            foreach ($changes as $change) {
                foreach ((array) ($change['payload']['details']['plugin_slug'] ?? []) as $slug) {
                    if (is_string($slug) && '' !== $slug && false !== strpos($source, $slug)) {
                        $preferred = $change;
                        break 2;
                    }
                }
            }
            $preferred = $preferred ?: $changes[0];
            echo '<p>' . esc_html__('Potentially related:', 'aidly-incident-alerts') . ' <a href="' . esc_url($this->event_url($preferred['id'])) . '">' . esc_html((string) ($preferred['payload']['action'] ?? '')) . ' ' . esc_html((string) ($preferred['payload']['target'] ?? '')) . '</a></p><ul class="aidly-incident-alerts-change-list">';
            foreach ($changes as $change) {
                echo '<li><a href="' . esc_url($this->event_url($change['id'])) . '">' . esc_html((string) ($change['payload']['action'] ?? '')) . ' ' . esc_html((string) ($change['payload']['target'] ?? '')) . '</a><span>' . esc_html(gmdate('Y-m-d H:i:s', $change['timestamp'])) . ' UTC</span></li>';
            }
            echo '</ul>';
        }
        echo '</div></div><aside class="aidly-incident-alerts-card aidly-incident-alerts-status-card"><h3>' . esc_html__('Manage incident', 'aidly-incident-alerts') . '</h3>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="aidly_incident_alerts_incident_status"><input type="hidden" name="incident_id" value="' . esc_attr($incident['id']) . '"><input type="hidden" name="revision" value="' . esc_attr((string) $incident['revision']) . '">';
        wp_nonce_field('aidly_incident_alerts_incident_status');
        echo '<label for="aidly-incident-alerts-status">' . esc_html__('Status', 'aidly-incident-alerts') . '</label><select id="aidly-incident-alerts-status" name="status">';
        foreach (['new', 'investigating', 'resolved', 'reopened', 'muted'] as $status) {
            echo '<option value="' . esc_attr($status) . '"' . selected($incident['status'], $status, false) . '>' . esc_html($this->status_label($status)) . '</option>';
        }
        echo '</select><label class="aidly-incident-alerts-mute"><input type="checkbox" name="mute_future" value="1"' . checked((bool) $incident['mute_future'], true, false) . '> ' . esc_html__('Mute future occurrences', 'aidly-incident-alerts') . '</label>';
        submit_button(__('Update status', 'aidly-incident-alerts'));
        echo '</form></aside></div>';
    }

    private function fields(array $fields): void
    {
        echo '<dl class="aidly-incident-alerts-fields">';
        foreach ($fields as $label => $value) {
            if (is_scalar($value) && '' !== (string) $value) {
                echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html((string) $value) . '</dd></div>';
            }
        }
        echo '</dl>';
    }

    private function render_data($data): void
    {
        $value = is_scalar($data) ? (string) $data : wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (false === $value) {
            $this->error(__('Event details could not be displayed.', 'aidly-incident-alerts'));
            return;
        }
        echo '<pre class="aidly-incident-alerts-code">' . esc_html((string) $value) . '</pre>';
    }

    private function event_type(array $event): string
    {
        return (bool) $event['shareable'] ? __('WordPress change', 'aidly-incident-alerts') : __('Custom event', 'aidly-incident-alerts');
    }

    private function status_label(string $status): string
    {
        $labels = [
            'new' => __('New', 'aidly-incident-alerts'),
            'investigating' => __('Investigating', 'aidly-incident-alerts'),
            'resolved' => __('Resolved', 'aidly-incident-alerts'),
            'reopened' => __('Reopened', 'aidly-incident-alerts'),
            'muted' => __('Muted', 'aidly-incident-alerts'),
        ];
        return $labels[$status] ?? $status;
    }

    private function pagination(string $tab, string $param, int $page, int $count): void
    {
        $pages = max(1, (int) ceil($count / 20));
        if ($pages <= 1 && $page <= 1) {
            return;
        }
        $url = 'events' === $tab ? $this->event_url() : $this->incident_url();
        echo '<nav class="aidly-incident-alerts-pagination" aria-label="' . esc_attr__('History pagination', 'aidly-incident-alerts') . '">';
        if ($page > 1) {
            echo '<a class="button" href="' . esc_url(add_query_arg($param, $page - 1, $url)) . '">' . esc_html__('Previous', 'aidly-incident-alerts') . '</a>';
        }
        /* translators: 1: Current page number, 2: Total number of pages. */
        echo '<span>' . esc_html(sprintf(__('Page %1$d of %2$d', 'aidly-incident-alerts'), $page, $pages)) . '</span>';
        if ($page < $pages) {
            echo '<a class="button" href="' . esc_url(add_query_arg($param, $page + 1, $url)) . '">' . esc_html__('Next', 'aidly-incident-alerts') . '</a>';
        }
        echo '</nav>';
    }

    private function error(string $message): void
    {
        echo '<div class="notice notice-error inline"><p>' . esc_html($message) . '</p></div>';
    }

    private function incident_url(string $id = ''): string
    {
        $args = ['page' => 'aidly-incident-alerts-settings', 'tab' => 'incidents'];
        if ('' !== $id) {
            $args['incident_id'] = $id;
        }
        return add_query_arg($args, admin_url('admin.php'));
    }

    private function event_url(int $id = 0): string
    {
        $args = ['page' => 'aidly-incident-alerts-settings', 'tab' => 'events'];
        if ($id > 0) {
            $args['event_id'] = $id;
        }
        return add_query_arg($args, admin_url('admin.php'));
    }
}
