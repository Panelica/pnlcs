<?php

return [
    'origin' => 'Adresse des Gateways (https://pay.example.org)',
    'pid' => 'Händler-ID (EPAY_PID)',
    'key' => 'Gemeinsamer geheimer Schlüssel (EPAY_KEY)',
    'sandbox' => 'Testmodus (USDSP, keine Rechnungszahlung)',
    'pay' => ':amount USDT auf der BNB Smart Chain bezahlen',
    'test' => 'Test mit :amount USDSP (keine Rechnungszahlung)',
    'unavailable' => 'Stapleport erfordert HTTPS und eine offene USD-Rechnung ohne Währungsumrechnung. Falls nicht verfügbar, wählen Sie eine andere Zahlungsart.',
    'hosted' => 'Nutzen Sie die Stapleport-Zahlungsseite auf der Rechnung.',
    'refund' => 'Erstatten Sie die Zahlung manuell und vermerken Sie die Erstattung in PNLCS.',
];
