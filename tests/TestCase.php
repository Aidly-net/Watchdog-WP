<?php

namespace AidlyIncidentAlerts\Agent\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use WPState;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WPState::reset();
        $_POST = [];
    }

    protected function configureVerifiedKey(string $key = 'secret-key'): void
    {
        WPState::$options['aidly_incident_alerts_api_key'] = $key;
        WPState::$options['aidly_incident_alerts_api_key_verified'] = true;
        WPState::$options['aidly_incident_alerts_site_id'] = 'site_1';
        WPState::$options['aidly_incident_alerts_notification_method'] = 'cloud';
    }
}
