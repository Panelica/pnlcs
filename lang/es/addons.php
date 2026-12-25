<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'El servicio o complemento ya no existe.',
        'module_not_supported' => 'El módulo de servicio no admite la ejecución de complementos técnicos.',
        'module_mismatch' => 'El complemento está configurado para el módulo :expected, pero este servicio se ejecuta en :actual.',
        'configuration_missing' => 'Este complemento no tiene una configuración de cumplimiento completa.',
        'validation_failed' => 'El módulo rechazó la configuración complementaria.',
        'operation_failed' => 'El módulo no pudo completar la operación complementaria.',
        'manual_required' => 'El módulo requiere una revisión manual antes de poder cambiar el complemento.',
        'invalid_service' => 'El complemento no está asignado a este servicio.',
        'invalid_owner' => 'El complemento y el servicio no pertenecen al mismo cliente.',
        'not_active' => 'El servicio o complemento no está activo.',
        'service_ended' => 'El servicio ha finalizado; no es necesario eliminar ningún complemento.',
        'unsupported_operation' => 'El módulo no admite esta operación complementaria.',
        'unsupported_parameter' => 'El módulo no admite este parámetro complementario.',
        'invalid_unit' => 'La unidad adicional no coincide con la capacidad del módulo.',
        'invalid_value' => 'El valor adicional no es válido para esta operación.',
        'value_below_minimum' => 'El valor adicional está por debajo del mínimo del módulo.',
        'value_above_maximum' => 'El valor adicional está por encima del máximo del módulo.',
        'secret_not_allowed' => 'La configuración del complemento contiene un valor secreto y no se puede almacenar.',
        'lease_expired' => 'El contrato de arrendamiento de procesamiento expiró; la ejecución quedó en cola para otro intento.',
        'claim_superseded' => 'Este intento fue reemplazado por un reclamo de ejecución más reciente.',
    ],
];
