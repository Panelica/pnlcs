<?php

return [
    'origin' => 'Adres bramki (https://pay.example.org)',
    'pid' => 'Identyfikator sprzedawcy (EPAY_PID)',
    'key' => 'Wspólny tajny klucz (EPAY_KEY)',
    'sandbox' => 'Tryb testowy (USDSP, bez opłacania faktur)',
    'pay' => 'Zapłać :amount USDT w sieci BNB Smart Chain',
    'test' => 'Test z :amount USDSP (bez opłacania faktury)',
    'unavailable' => 'Stapleport wymaga HTTPS i nieopłaconej faktury w USD bez przeliczenia waluty. Jeśli usługa jest niedostępna, wybierz inną metodę płatności.',
    'hosted' => 'Użyj strony płatności Stapleport na fakturze.',
    'refund' => 'Zwróć płatność ręcznie i zarejestruj zwrot w PNLCS.',
];
