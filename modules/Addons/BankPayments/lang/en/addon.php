<?php

return [
    'title' => 'Bank payments',
    'description' => 'Automatic bank transfer reconciliation from e-mail notifications and CSV, MT940 and CAMT.053 statements.',
    'menu' => 'Bank payments',
    'menu_dashboard' => 'Dashboard',
    'menu_transactions' => 'Transactions',
    'menu_mailboxes' => 'Mailboxes',
    'menu_matches' => 'Matching queue',
    'menu_logs' => 'Sync logs',
    'activated' => 'Bank payments addon activated.',
    'deactivated' => 'Bank payments addon deactivated.',
    'migrations_missing' => 'Table :table is missing. Run php artisan migrate first.',
    'tables_failed' => 'The addon tables could not be created: :error',
    'upgraded' => 'Upgraded from :version.',
];
