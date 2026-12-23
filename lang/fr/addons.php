<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'Le service ou le module complémentaire n\'existe plus.',
        'module_not_supported' => 'Le module de service ne prend pas en charge l\'exécution de modules complémentaires techniques.',
        'module_mismatch' => 'Le module complémentaire est configuré pour le module :expected, mais ce service s\'exécute sur :actual.',
        'configuration_missing' => 'Ce module complémentaire n\'a pas de configuration d\'exécution complète.',
        'validation_failed' => 'Le module a rejeté la configuration du module complémentaire.',
        'operation_failed' => 'Le module n\'a pas pu terminer l\'opération complémentaire.',
        'manual_required' => 'Le module nécessite une révision manuelle avant que le module complémentaire puisse être modifié.',
        'invalid_service' => 'Le module complémentaire n\'est pas affecté à ce service.',
        'invalid_owner' => 'Le module complémentaire et le service n\'appartiennent pas au même client.',
        'not_active' => 'Le service ou le module complémentaire n\'est pas actif.',
        'service_ended' => 'Le service est terminé ; aucune suppression de module complémentaire n\'est nécessaire.',
        'unsupported_operation' => 'Le module ne prend pas en charge cette opération complémentaire.',
        'unsupported_parameter' => 'Le module ne prend pas en charge ce paramètre complémentaire.',
        'invalid_unit' => 'L\'unité complémentaire ne correspond pas à la capacité du module.',
        'invalid_value' => 'La valeur ajoutée n\'est pas valide pour cette opération.',
        'value_below_minimum' => 'La valeur ajoutée est inférieure au minimum du module.',
        'value_above_maximum' => 'La valeur ajoutée est supérieure au maximum du module.',
        'secret_not_allowed' => 'La configuration du module complémentaire contient une valeur secrète et ne peut pas être stockée.',
        'lease_expired' => 'Le bail de traitement a expiré ; l\'exécution a été mise en attente pour une autre tentative.',
        'claim_superseded' => 'Cette tentative a été remplacée par une nouvelle demande d\'exécution.',
    ],
];
