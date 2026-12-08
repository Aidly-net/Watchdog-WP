(function () {
    'use strict';

    function initializeNotificationSettings() {
        var method = document.getElementById('aidly_incident_alerts_notification_method');
        if (!method) {
            return;
        }

        var emailField = document.getElementById('aidly_incident_alerts_notification_email');
        if (emailField) {
            emailField.required = true;
        }
        var cloudRows = document.querySelectorAll('.aidly-incident-alerts-cloud-only');

        function setRow(row, visible) {
            if (!row) {
                return;
            }
            row.hidden = !visible;
            row.style.display = visible ? '' : 'none';
            row.querySelectorAll('input, select, textarea').forEach(function (field) {
                field.disabled = !visible;
                if (field.type === 'email') {
                    field.required = visible;
                }
            });
        }

        function updateFields() {
            var useEmail = method.value === 'email';
            cloudRows.forEach(function (row) {
                setRow(row, !useEmail);
            });
        }

        method.addEventListener('change', updateFields);
        updateFields();
    }

    document.addEventListener('DOMContentLoaded', initializeNotificationSettings);
})();
