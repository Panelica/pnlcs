<?php

return [
    'title' => 'Bankzahlungen',
    'description' => 'Automatische Abstimmung von Banküberweisungen anhand von E-Mail-Benachrichtigungen sowie CSV-, MT940- und CAMT.053-Auszügen.',
    'menu' => 'Bankzahlungen',
    'menu_dashboard' => 'Übersicht',
    'menu_transactions' => 'Transaktionen',
    'menu_mailboxes' => 'Postfächer',
    'menu_matches' => 'Zuordnungswarteschlange',
    'menu_logs' => 'Synchronisierungsprotokolle',
    'activated' => 'Bankzahlungen-Addon aktiviert.',
    'deactivated' => 'Bankzahlungen-Addon deaktiviert.',
    'migrations_missing' => 'Tabelle :table fehlt. Führen Sie zuerst php artisan migrate aus.',
    'tables_failed' => 'Die Addon-Tabellen konnten nicht erstellt werden: :error',
    'upgraded' => 'Von Version :version aktualisiert.',
];
