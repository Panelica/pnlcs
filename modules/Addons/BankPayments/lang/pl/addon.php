<?php

return [
    'title' => 'Płatności bankowe',
    'description' => 'Automatyczne rozliczanie wpłat bankowych na podstawie wiadomości e-mail oraz wyciągów CSV, MT940 i CAMT.053.',
    'menu' => 'Płatności bankowe',
    'menu_dashboard' => 'Pulpit',
    'menu_transactions' => 'Transakcje',
    'menu_mailboxes' => 'Skrzynki e-mail',
    'menu_matches' => 'Kolejka dopasowań',
    'menu_logs' => 'Logi synchronizacji',
    'activated' => 'Dodatek Płatności bankowe został aktywowany.',
    'deactivated' => 'Dodatek Płatności bankowe został dezaktywowany.',
    'migrations_missing' => 'Brak tabeli :table. Uruchom najpierw php artisan migrate.',
    'tables_failed' => 'Nie udało się utworzyć tabel dodatku: :error',
    'upgraded' => 'Zaktualizowano z wersji :version.',
];
