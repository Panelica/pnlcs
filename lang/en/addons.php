<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'The service or add-on no longer exists.',
        'module_not_supported' => 'The service module does not support technical add-on execution.',
        'module_mismatch' => 'The add-on is set up for the :expected module, but this service runs on :actual.',
        'configuration_missing' => 'This add-on has no complete fulfillment configuration.',
        'validation_failed' => 'The module rejected the add-on configuration.',
        'operation_failed' => 'The module could not complete the add-on operation.',
        'manual_required' => 'The module requires manual review before the add-on can be changed.',
        'invalid_service' => 'The add-on is not assigned to this service.',
        'invalid_owner' => 'The add-on and service do not belong to the same client.',
        'not_active' => 'The service or add-on is not active.',
        'service_ended' => 'The service has ended; no add-on removal is needed.',
        'unsupported_operation' => 'The module does not support this add-on operation.',
        'unsupported_parameter' => 'The module does not support this add-on parameter.',
        'invalid_unit' => 'The add-on unit does not match the module capability.',
        'invalid_value' => 'The add-on value is not valid for this operation.',
        'value_below_minimum' => 'The add-on value is below the module minimum.',
        'value_above_maximum' => 'The add-on value is above the module maximum.',
        'secret_not_allowed' => 'Add-on configuration contains a secret value and cannot be stored.',
        'lease_expired' => 'Processing lease expired; the execution was queued for another attempt.',
        'claim_superseded' => 'This attempt was superseded by a newer execution claim.',
    ],
];
