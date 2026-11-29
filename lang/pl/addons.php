<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'Usługa lub dodatek już nie istnieją.',
        'module_not_supported' => 'Moduł usługi nie obsługuje technicznej realizacji dodatków.',
        'module_mismatch' => 'Dodatek jest skonfigurowany dla modułu :expected, a ta usługa działa na :actual.',
        'configuration_missing' => 'Ten dodatek nie ma kompletnej konfiguracji realizacji.',
        'validation_failed' => 'Moduł odrzucił konfigurację dodatku.',
        'operation_failed' => 'Moduł nie mógł wykonać operacji dodatku.',
        'manual_required' => 'Moduł wymaga ręcznej weryfikacji przed zmianą dodatku.',
        'invalid_service' => 'Dodatek nie jest przypisany do tej usługi.',
        'invalid_owner' => 'Dodatek i usługa nie należą do tego samego klienta.',
        'not_active' => 'Usługa lub dodatek nie są aktywne.',
        'service_ended' => 'Usługa została zakończona; usuwanie dodatku nie jest potrzebne.',
        'unsupported_operation' => 'Moduł nie obsługuje tej operacji dodatku.',
        'unsupported_parameter' => 'Moduł nie obsługuje tego parametru dodatku.',
        'invalid_unit' => 'Jednostka dodatku nie zgadza się z możliwościami modułu.',
        'invalid_value' => 'Wartość dodatku jest nieprawidłowa dla tej operacji.',
        'value_below_minimum' => 'Wartość dodatku jest poniżej minimum modułu.',
        'value_above_maximum' => 'Wartość dodatku jest powyżej maksimum modułu.',
        'secret_not_allowed' => 'Konfiguracja dodatku zawiera sekret i nie może zostać zapisana.',
        'lease_expired' => 'Lease realizacji wygasł; zlecenie wróciło do kolejki.',
        'claim_superseded' => 'Ta próba została zastąpiona przez nowsze przejęcie zlecenia.',
    ],
];
