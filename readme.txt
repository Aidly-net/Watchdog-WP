=== Aidly Incident Alerts and Site Error Monitor ===
Contributors: Aidly
Tags: error log, slack notifications, debugging, monitoring, fatal error
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Capture WordPress incidents locally and receive minimal alerts by WordPress e-mail or Aidly Incident Alerts Cloud.

== Description ==

Aidly Incident Alerts monitors PHP fatal errors, uncaught exceptions, browser JavaScript errors, and WordPress state changes. It groups incidents locally and suggests potentially related changes from the preceding 15 minutes; a suggested change is not a confirmed cause.

Choose E-mail to send minimal incident alerts through WordPress mail, or Cloud to connect Aidly Incident Alerts for remote monitoring and notifications. For new or reopened incidents, Cloud mode uses the configured recipient for fallback WordPress mail when incident delivery fails. Incident details remain on your WordPress site.

= Features =

* Captures PHP fatal errors, uncaught exceptions, and frontend JavaScript errors from logged-in users locally. Visitors who are not logged in are not monitored, and reports from logged-in users are not proof that an error occurred.
* Limits frontend JavaScript error requests to 10 per IP per minute, 6 unique error fingerprints per IP per rolling hour, and 10 new incidents site-wide in any rolling hour. The site-wide cap does not require incidents to be spaced out; after the tenth is captured, new incidents are rejected until earlier captures age out of the hour. Repeated errors are deduplicated.
* Records plugin and theme installations and updates, plugin activations and deactivations, theme switches, and WordPress core updates.
* Groups repeated incidents and shows potentially related changes from the preceding 15 minutes.
* Provides administrator-only incident and event history tables and detailed views, including incident status and mute controls.
* Sends minimal notifications for new or reopened incident groups using either WordPress mail or Aidly Incident Alerts Cloud.
* Sends scheduled heartbeats in Cloud mode and provides an authenticated health endpoint for availability checks.
* Supports locally stored custom events and incidents through PHP helper functions.
* Shows a post-activation setup screen and offers optional pseudonymous version reporting.
* Retries failed deliveries using WP-Cron and removes local data on uninstall.

**Aidly Incident Alerts is an independent software project operated by Aidly.net.**

= Third-Party Service Disclosure =

Aidly Incident Alerts Cloud is optional. Select Cloud in **Aidly Incident Alerts > Notification** and use a verified API key for remote monitoring, site-change reporting, and Cloud alerts. Configure Slack, e-mail, or webhook destinations in the portal. E-mail mode sends incident alerts locally through WordPress mail. Optional pseudonymous version reports are sent only after consent, regardless of notification method.

* **Service Name:** Aidly Incident Alerts API
* **Service URL:** https://wd.aidly.net/
* **Terms of Service:** https://wd.aidly.net/terms
* **Privacy Policy:** https://wd.aidly.net/privacy

**Data sent to Aidly Incident Alerts:**

* **Cloud connection and heartbeat:** In Cloud mode, the site URL, API key for authentication, and plugin, PHP, and WordPress versions.
* **Site changes:** In Cloud mode, plugin, theme, and core state-change events, including relevant names and details, are sent separately from incident notifications.
* **Cloud incident notifications and status:** In Cloud mode, opaque identifiers, severity, revision, status, mute setting, last-seen time, an administrator incident link, and up to 20 approved recent plugin/theme changes (actions, names, timestamps, and available versions). The service uses these to deliver generic alerts and synchronize status and severity.
* **Optional pseudonymous usage reports:** Only after opt-in, a random installation ID, WordPress/plugin/PHP versions, and whether Cloud notifications are enabled. The ID allows reports from the same installation to be associated, so the reports are pseudonymous rather than fully anonymous. The plugin currently labels this setting "Pseudonymous usage statistics". Reports do not include the site URL, API key, incident details, error messages, or custom event data. Reporting consent can be changed on the Notification tab regardless of the notification method.

To opt out, open **Aidly Incident Alerts > Notification**, clear the pseudonymous usage checkbox, and save settings. The plugin stops reporting and schedules a request to delete this installation's usage record from the service. The service uses a hash of the installation ID to find the record; the ID makes this deletion possible without sending the site URL. Keep the plugin active so WP-Cron can send the request. If the service is unavailable, the request is retried and deletion may be delayed. This removes the usage record, not Cloud account, incident, or event records.

Incident messages, sources, URLs, stack traces, and custom events remain on the WordPress site. WordPress-detected incident e-mails contain only generic wording, severity, and a local administrator link. Cloud SSL and domain expiry fallback e-mails contain the expiration type, UTC expiry time, site URL, and Cloud incidents link. Custom events are not included in Cloud incident notifications. The plugin redacts values under sensitive field names and removes URL query strings from sanitized data, but this is not a guarantee that all sensitive information is removed from free text or local records.

= Storage and delivery =

Incidents are retained locally for 30 days after they were last seen; events and changes are retained for 30 days after they occurred. Cleanup runs through WP-Cron and may be delayed on low-traffic sites. SaaS event records are purged 12 months after occurrence and incident records 12 months after last seen; their WordPress links may be unavailable after the local record expires. Opt-in usage reports are refreshed every 30 days and purged 12 months after the last report.

In Cloud mode, incident updates are queued locally. When a new incident, reopening, or severity change is saved, the plugin immediately attempts delivery if the API key is verified and no shared backoff is active; this synchronous request has a 2-second timeout. For a new or reopened incident, if handoff fails, the plugin sends a minimal fallback alert using WordPress mail. If Cloud accepts that notification but later cannot process or deliver it, Cloud asks WordPress to send the fallback. Severity-only updates do not trigger alerts or fallback mail. Cloud also requests fallback for failed SSL certificate and domain expiry notifications, but not downtime alerts. Configure the recipient address and working WordPress mail; existing Cloud users must add a recipient if none is set. The callback requires a publicly reachable HTTPS WordPress REST endpoint with a trusted certificate. A stalled Cloud worker or an unreachable site can delay or prevent fallback, and `wp_mail()` acceptance does not guarantee delivery. Cloud retries can result in both a fallback and a Cloud alert.

For WordPress-detected incidents, fallback applies to notifications created after this plugin version is installed; older queued notifications do not have fallback records.

Retryable Cloud failures use the shared WP-Cron worker and 30-second to 1-hour exponential backoff; timing depends on site traffic and configuration. Incident updates stop after 10 failed delivery attempts and remain in the local outbox as exhausted; state-change events are dropped after 10 failed attempts total. Permanent delivery errors stop retrying immediately. E-mail mode uses `wp_mail()` after the local incident is saved; failures are logged and not retried. Fallback mail failures are logged; Cloud callbacks and pending outbox retries can try again. The Cloud offline queue for site-change events holds up to 50 events or 256 KB and may discard older events. In rare cases, a notification may be delivered more than once if delivery succeeds but confirmation is not recorded.

WordPress is authoritative for incident status. Status updates initiated from the service require a publicly reachable HTTPS WordPress REST endpoint with a trusted certificate. The incident administrator link must use the same origin as the registered site URL.

Uninstalling the plugin removes its local incident, event, and outbox tables, settings, queues, cached data, and scheduled events. It does not delete records already held by the service.

== Installation ==

1. Upload the `aidly-incident-alerts` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress and complete the welcome screen.
3. Configure **Aidly Incident Alerts > Notification**: enter a recipient e-mail address, and if using Cloud, select Cloud and enter an API key generated in the portal at https://wd.aidly.net/settings/api-keys.
4. Use **Send Test Data** to record a test event or incident, then inspect **Event History** or **Incident History**. Configure Cloud alert channels in the service when using Cloud mode.

== Frequently Asked Questions ==

= Where can I see incident details? =

Open **Aidly Incident Alerts > Incident History** in WordPress. Select an incident to see its details, recent changes, and status controls. Administrators can also open the WordPress link in a service alert.

= Are custom events sent to the service? =

No. Custom events recorded with `aidly_incident_alerts_capture_event()` stay local. WordPress-generated site changes are also stored locally and, in Cloud mode, are sent to the service through the separate site-change feed.

= Can I report my own incidents? =

Yes. Use `aidly_incident_alerts_capture_incident( $details, $severity, $source )` after the plugin has loaded. Use `aidly_incident_alerts_capture_event( $action, $details, $target )` to record a custom event. Both functions return whether the record was stored locally.

== Changelog ==

= 1.6.0 =

* Add WordPress mail fallback for failed Cloud incident notifications and failed Cloud SSL or domain expiry notifications.
* Improve Plugin Check compatibility.