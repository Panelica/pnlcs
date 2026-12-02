<?php

return [
    'intro' => 'Il catalogo del negozio in JSON, per il tuo sito: i prodotti non nascosti né ritirati, i prezzi nella valuta predefinita, le opzioni e gli addon. Chiunque può leggerlo, come chiunque può vedere il negozio.',
    'parameters' => 'Parametri: group=<slug del gruppo>, product=<slug del prodotto>, lang=<codice della lingua> (descrizioni e link d\'ordine in quella lingua).',
    'published_groups' => 'Gruppi pubblicati',
    'no_groups' => 'Nessun gruppo pubblicato.',
    'groups' => 'Gruppi da pubblicare',
    'groups_hint' => 'Slug dei gruppi, separati da virgole. Vuoto: tutti i gruppi elencati nel negozio.',
    'allowed_origins' => 'Siti che possono leggerlo dal browser',
    'allowed_origins_hint' => 'Un indirizzo per riga, per esempio https://www.example.com, oppure * per tutti. Non serve se il tuo sito legge il feed dal server o quando viene generato.',
    'cache_minutes' => 'Cache (minuti)',
    'cache_minutes_hint' => 'Per quanto tempo una risposta viene tenuta prima di essere ricostruita. Le modifiche ai prezzi si vedono dopo questo tempo. 0 disattiva la cache.',
];
