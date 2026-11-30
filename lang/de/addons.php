<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'Der Dienst oder das Add-on existiert nicht mehr.',
        'module_not_supported' => 'Das Dienstmodul unterstützt die technische Add-on-Ausführung nicht.',
        'module_mismatch' => 'Das Add-on ist für das Modul :expected eingerichtet, dieser Dienst läuft aber auf :actual.',
        'configuration_missing' => 'Für dieses Add-on fehlt eine vollständige Ausführungskonfiguration.',
        'validation_failed' => 'Das Modul hat die Add-on-Konfiguration abgelehnt.',
        'operation_failed' => 'Das Modul konnte die Add-on-Operation nicht ausführen.',
        'manual_required' => 'Das Modul erfordert eine manuelle Prüfung, bevor das Add-on geändert wird.',
        'invalid_service' => 'Das Add-on ist diesem Dienst nicht zugeordnet.',
        'invalid_owner' => 'Add-on und Dienst gehören nicht zum selben Kunden.',
        'not_active' => 'Dienst oder Add-on ist nicht aktiv.',
        'service_ended' => 'Der Dienst ist beendet; eine Add-on-Entfernung ist nicht nötig.',
        'unsupported_operation' => 'Das Modul unterstützt diese Add-on-Operation nicht.',
        'unsupported_parameter' => 'Das Modul unterstützt diesen Add-on-Parameter nicht.',
        'invalid_unit' => 'Die Add-on-Einheit passt nicht zu den Modulfähigkeiten.',
        'invalid_value' => 'Der Add-on-Wert ist für diese Operation ungültig.',
        'value_below_minimum' => 'Der Add-on-Wert liegt unter dem Modulminimum.',
        'value_above_maximum' => 'Der Add-on-Wert liegt über dem Modulmaximum.',
        'secret_not_allowed' => 'Die Add-on-Konfiguration enthält einen geheimen Wert und kann nicht gespeichert werden.',
        'lease_expired' => 'Die Ausführungslease ist abgelaufen; der Auftrag wurde erneut eingereiht.',
        'claim_superseded' => 'Dieser Versuch wurde durch eine neuere Auftragsübernahme ersetzt.',
    ],
];
