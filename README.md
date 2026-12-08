# Aidly Incident Alerts

Aidly Incident Alerts is a lightweight WordPress monitoring agent for independent
developers and site owners. It captures PHP fatal errors, unhandled
exceptions, browser JavaScript errors, and important WordPress state changes,
groups and correlates incidents locally, and sends minimal alerts either by
WordPress e-mail or through Aidly Incident Alerts Cloud. Correlation suggests
potentially related changes from the preceding 15 minutes; it does not
establish a cause.

Aidly Incident Alerts is an independent software project operated by Aidly.net.

## Features

- Captures PHP fatal errors and uncaught exceptions.
- Reports frontend JavaScript errors for logged-in users through an authenticated WordPress REST endpoint. Visitors who are not logged in are not monitored; any logged-in user can submit a report, so reports are not proof that an error occurred.
- Limits JavaScript error requests to 10 per IP per minute, 6 unique error fingerprints per IP per rolling hour, and 10 new incidents site-wide in any rolling hour. The site-wide cap does not require incidents to be spaced out; after the tenth is captured, new incidents are rejected until earlier captures age out of the hour. Repeated errors are deduplicated.
- Tracks plugin, theme, and WordPress update-related state changes.
- Removes sensitive field values and URL query strings before transmission.
- Queues events locally when the service cannot be reached.
- Limits the offline queue to 50 events or 256 KB, discarding the oldest events first.
- Caps outgoing state events at 32 KB; incidents are grouped locally.
- Limits incident source, URL and metadata to 2,002 JSON bytes each, and stack traces to 8,192 JSON bytes. Long traces retain the first 10 and last 5 frames.
- Browser reports that exceed the 16 KiB endpoint limit are trimmed before sending, preserving the first 10 and last 5 stack entries when available.
- In Cloud mode, attempts incident delivery immediately after saving with a 2-second HTTP timeout when no shared backoff is active; retryable failures use the shared WP-Cron worker.
- Sends minimal alerts for new or reopened incidents through `wp_mail()` in E-mail mode, or uses Aidly Incident Alerts Cloud with a WordPress mail fallback when notification delivery fails.
- Uses shared exponential backoff (30 s up to 1 h) for failed Cloud deliveries; events are dropped after 10 failed attempts total, while exhausted incident updates remain in the local outbox.
- Provides administrator-only incident and event history with detailed views, incident status and mute controls, and test forms.
- Retains incidents for 30 days after last seen and changes for 30 days; removes local data on uninstall.

## Requirements

- WordPress 6.5 or newer
- PHP 7.4 or newer
- An API key from the Aidly Incident Alerts portal when using Cloud mode

E-mail mode works locally with WordPress's configured mail delivery. Cloud
notifications and remote monitoring require an API key for Aidly Incident Alerts.

## Installation

1. Download or clone this repository.
2. Copy this repository to `wp-content/plugins/aidly-incident-alerts/`.
3. Activate **Aidly Incident Alerts** from the WordPress Plugins screen.
4. Open **Aidly Incident Alerts** in the WordPress admin menu.
5. In **Notification**, enter a recipient address. To use Cloud, select Cloud and enter an API key from <https://wd.aidly.net/>.
6. Save the settings and use the test forms to verify local capture.

The public service pages are available at:

- Website: <https://wd.aidly.net/>
- Terms: <https://wd.aidly.net/terms>
- Privacy: <https://wd.aidly.net/privacy>

## Data and privacy

Incident messages, sources, URLs, traces and custom event details stay in
WordPress. In E-mail mode, new or reopened incidents send a generic message,
severity, and a local administrator link through WordPress mail. In
Cloud mode, the Cloud service receives opaque IDs, revisions, status,
severity, the local link, and up to 20 approved plugin/theme changes for
notification and synchronization. Site-change events and heartbeats are sent
only in Cloud mode. Plugin and theme names and versions may reveal
installed software. Optional pseudonymous version reports are sent only after
consent and are independent of the notification method. A random installation
ID lets the service associate reports from the same installation, so they are
not fully anonymous. The plugin currently labels this setting "Pseudonymous usage
statistics". To opt out, open **Aidly Incident Alerts > Notification**, clear the
pseudonymous usage checkbox, and save settings. Reporting stops, and the plugin
schedules a request to delete this installation's usage record. The service
uses a hash of the installation ID to find the record without receiving the
site URL. Keep the plugin active so WP-Cron can send the request; failures are
retried and deletion may be delayed. This does not delete Cloud account,
incident, or event records.
Retryable incident failures stop after 10 unsuccessful delivery attempts and
remain in the local outbox. Permanent delivery errors stop retrying immediately.

WordPress remains authoritative for status. Portal actions require the site's
public HTTPS REST endpoint and a trusted certificate. Cloud incident captures
attempt delivery immediately when the API key is verified and no shared
backoff is active. Failed Cloud
updates use the shared WP-Cron worker and exponential backoff, which can be
delayed by site traffic. Retryable incident updates stop after 10 failed
delivery attempts and remain in the local outbox; permanent delivery errors
stop retrying immediately.
E-mail mode mail failures are logged and are not automatically retried. SaaS
event records are retained for 12 months after occurrence and incident records
for 12 months after last seen; a local incident link can become unavailable
after the WordPress record expires. The administrator link must have the same
origin as the registered site URL. Legacy incident endpoints are disabled.

Cloud mode uses the configured recipient for fallback WordPress mail when a
new or reopened incident handoff fails or Cloud reports a processing or
notification failure. Severity-only updates do not trigger alerts or fallback
mail.
Cloud also requests fallback for failed SSL certificate and domain-expiry
notifications, but not downtime alerts.
Existing Cloud users must configure the recipient if it is empty. Cloud
callbacks require a reachable public HTTPS WordPress REST endpoint with a
trusted certificate; a stalled Cloud worker or unreachable site can prevent
or delay fallback. Working WordPress mail is required, and `wp_mail()`
acceptance does not guarantee delivery. Fallback failures are logged and can
be retried by subsequent Cloud callbacks or pending outbox attempts. Cloud
retries may also deliver a separate alert.
For WordPress-detected incidents, fallback applies to new or reopened
notifications created after this plugin version is installed, not older queued
notifications.

See the [Privacy Policy](https://wd.aidly.net/privacy) for more information.

## Custom events and alerts

The plugin exposes two helper functions for integrations that need to report
application-specific activity.

### Send a custom event

Use `aidly_incident_alerts_capture_event()` for a state change or other noteworthy event:

```php
aidly_incident_alerts_capture_event(
    'subscription_started',
    [
        'plan' => 'starter',
        'source' => 'checkout',
    ],
    'customer-account'
);
```

The function signature is:

```php
aidly_incident_alerts_capture_event(
    string $action,
    array $details = [],
    ?string $target = null
): bool;
```

- `$action`: A non-empty event identifier.
- `$details`: An associative array stored locally. Nested arrays and scalar
  values are supported; sensitive field names are redacted. The `truncated`
  key is reserved.
- `$target`: A required non-empty system, feature, or component.

### Send a custom alert

Use `aidly_incident_alerts_capture_incident()` when you want to send a custom alert or
incident:

```php
aidly_incident_alerts_capture_incident(
    'Payment provider is unavailable.',
    'critical',
    'my-plugin||my-script',
);
```

The function signature is:

```php
aidly_incident_alerts_capture_incident(
    string $details,
    string $severity = 'error',
    ?string $source = null
): bool;
```

- `$details`: The alert message.
- `$severity`: `info`, `warning`, `error`, or `critical`.
- `$source`: An optional plugin, component, or integration identifier.

Both functions return `true` when the event is stored locally, including when
no API key is configured; `false` indicates invalid input or storage failure.
They are available after the plugin has loaded, so call them from
WordPress hooks or later application code rather than before plugin loading.

## License

Aidly Incident Alerts is licensed under the
[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html).