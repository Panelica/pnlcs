<?php

return [
    'intro' => 'Katalog sklepu w formacie JSON dla Twojej strony: produkty, które nie są ukryte ani wycofane, ich ceny w walucie domyślnej, opcje i dodatki. Każdy może go odczytać, tak jak każdy może zobaczyć sklep.',
    'parameters' => 'Parametry: group=<slug grupy>, product=<slug produktu>, lang=<kod języka> (opisy i linki do zamówienia w tym języku).',
    'published_groups' => 'Opublikowane grupy',
    'no_groups' => 'Żadna grupa nie jest opublikowana.',
    'groups' => 'Grupy do opublikowania',
    'groups_hint' => 'Slugi grup oddzielone przecinkami. Puste: wszystkie grupy widoczne w sklepie.',
    'allowed_origins' => 'Strony, które mogą go odczytać z przeglądarki',
    'allowed_origins_hint' => 'Jeden adres w wierszu, na przykład https://www.example.com, lub * dla wszystkich. Niepotrzebne, gdy strona odczytuje feed na serwerze lub podczas budowania.',
    'cache_minutes' => 'Pamięć podręczna (minuty)',
    'cache_minutes_hint' => 'Jak długo odpowiedź jest przechowywana, zanim zostanie zbudowana ponownie. Zmiany cen pojawiają się po tym czasie. 0 wyłącza pamięć podręczną.',
];
