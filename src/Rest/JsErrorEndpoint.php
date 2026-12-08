<?php

namespace AidlyIncidentAlerts\Agent\Rest;

use WP_REST_Request;
use WP_REST_Response;
use AidlyIncidentAlerts\Agent\Http\Client;
use AidlyIncidentAlerts\Agent\IncidentPayload;
use AidlyIncidentAlerts\Agent\Local\Store;

class JsErrorEndpoint
{
    private const MAX_BODY_BYTES = 16384;
    private const RATE_LIMIT = 10;
    private const RATE_WINDOW = 60;
    private const RATE_HOUR_WINDOW = 3600;
    private const HOURLY_UNIQUE_RATE_LIMIT = 6;
    private const SITEWIDE_RATE_LIMIT = 10;
    private const SITEWIDE_RATE_KEY = 'aidly_incident_alerts_js_site_rate';
    private const ALLOWED_FIELDS = ['type', 'message', 'source', 'line', 'column', 'stack', 'url'];
    private const SEEN_KEY = 'aidly_incident_alerts_js_seen';
    private const DEDUPE_WINDOW = 3600;
    private const MAX_SEEN = 100;

    protected $http_client;
    protected $store;

    public function __construct(?Client $http_client = null, ?Store $store = null)
    {
        $this->http_client = $http_client ?: new Client();
        $this->store = $store ?: new Store();
    }

    public function register(): void
    {
        add_action('rest_api_init', function (): void {
            register_rest_route('aidly-incident-alerts/' . AIDLY_INCIDENT_ALERTS_API_VERSION, '/js-error', [
                'methods' => 'POST',
                'callback' => [$this, 'handle_request'],
                'permission_callback' => 'is_user_logged_in',
            ]);
        });
    }

    public function handle_request(WP_REST_Request $request): WP_REST_Response
    {
        if (strlen((string) $request->get_body()) > self::MAX_BODY_BYTES) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Payload too large.'], 413);
        }

        $client_address = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $rate_key = 'aidly_incident_alerts_js_rate_' . md5($client_address);
        $requests = get_transient($rate_key);
        $requests = is_array($requests) ? $requests : [];
        $now = time();
        $requests = array_values(array_filter($requests, static function ($timestamp) use ($now): bool {
            return is_int($timestamp) && ($now - $timestamp) >= 0 && ($now - $timestamp) < self::RATE_WINDOW;
        }));
        if (count($requests) >= self::RATE_LIMIT) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Rate limit exceeded.'], 429);
        }
        $requests[] = $now;
        set_transient($rate_key, $requests, self::RATE_WINDOW);

        $payload = $request->get_json_params();
        if (!is_array($payload)) {
            // sendBeacon posts strings as text/plain, so WP does not parse them as JSON.
            $payload = json_decode((string) $request->get_body(), true);
        }
        if (!is_array($payload)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Invalid JSON payload.'], 400);
        }

        $payload = array_intersect_key($payload, array_flip(self::ALLOWED_FIELDS));
        foreach (['type', 'message', 'source', 'url'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = is_scalar($payload[$field]) ? sanitize_textarea_field((string) $payload[$field]) : '';
            }
        }
        foreach (['line', 'column'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = absint($payload[$field]);
            }
        }

        $message = isset($payload['message']) ? (string) $payload['message'] : '';
        $source = isset($payload['source']) ? (string) $payload['source'] : '';
        $line = isset($payload['line']) ? (int) $payload['line'] : 0;
        $column = isset($payload['column']) ? (int) $payload['column'] : 0;

        // The same error repeating (loops, every page view) is reported once per hour.
        $fingerprint = md5($message . '|' . $source . '|' . $line . '|' . $column);
        $client_seen_key = 'aidly_incident_alerts_js_unique_rate_' . md5($client_address);
        $client_seen = get_transient($client_seen_key);
        $client_seen = is_array($client_seen) ? $client_seen : [];
        $client_seen = array_filter($client_seen, static function ($timestamp) use ($now): bool {
            return is_int($timestamp) && ($now - $timestamp) >= 0 && ($now - $timestamp) < self::RATE_HOUR_WINDOW;
        });
        if (!isset($client_seen[$fingerprint]) && count($client_seen) >= self::HOURLY_UNIQUE_RATE_LIMIT) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Rate limit exceeded.'], 429);
        }

        $seen = get_transient(self::SEEN_KEY);
        $seen = is_array($seen) ? $seen : [];
        $seen = array_filter($seen, static function ($timestamp) use ($now): bool {
            return is_int($timestamp) && ($now - $timestamp) < self::DEDUPE_WINDOW;
        });
        if (isset($seen[$fingerprint])) {
            if (!isset($client_seen[$fingerprint])) {
                $client_seen[$fingerprint] = $now;
                set_transient($client_seen_key, $client_seen, self::RATE_HOUR_WINDOW);
            }
            return new WP_REST_Response(['ok' => true, 'duplicate' => true], 200);
        }

        $site_requests = get_transient(self::SITEWIDE_RATE_KEY);
        $site_requests = is_array($site_requests) ? $site_requests : [];
        $site_requests = array_values(array_filter($site_requests, static function ($timestamp) use ($now): bool {
            return is_int($timestamp) && ($now - $timestamp) >= 0 && ($now - $timestamp) < self::RATE_HOUR_WINDOW;
        }));
        if (count($site_requests) >= self::SITEWIDE_RATE_LIMIT) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Rate limit exceeded.'], 429);
        }

        $stack = isset($payload['stack']) && is_scalar($payload['stack'])
            ? sanitize_textarea_field((string) $payload['stack'])
            : '';
        $stack_trace = '' !== $stack
            ? array_map('trim', explode("\n", $stack))
            : [];
        $location = '' !== $source ? $source . ($line > 0 ? ':' . $line : '') : 'javascript';

        $sent = $this->store->capture(IncidentPayload::build('warning', $location, $message, [
            'error_type' => isset($payload['type']) && '' !== $payload['type'] ? 'js_error:' . $payload['type'] : 'js_error',
            'stack_trace' => $stack_trace,
            'url' => isset($payload['url']) ? (string) $payload['url'] : '',
        ]));

        if (!$sent) {
            return new WP_REST_Response(['ok' => false, 'error' => 'Incident reporting is unavailable.'], 503);
        }
        $seen[$fingerprint] = $now;
        set_transient(self::SEEN_KEY, array_slice($seen, -self::MAX_SEEN, null, true), self::DEDUPE_WINDOW);
        if (!isset($client_seen[$fingerprint])) {
            $client_seen[$fingerprint] = $now;
            set_transient($client_seen_key, $client_seen, self::RATE_HOUR_WINDOW);
        }
        $site_requests[] = $now;
        set_transient(self::SITEWIDE_RATE_KEY, $site_requests, self::RATE_HOUR_WINDOW);
        return new WP_REST_Response(['ok' => true], 200);
    }
}
