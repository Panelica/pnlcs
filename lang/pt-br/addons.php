<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'O serviço ou complemento não existe mais.',
        'module_not_supported' => 'O módulo de serviço não oferece suporte à execução de complementos técnicos.',
        'module_mismatch' => 'O complemento está configurado para o módulo :expected, mas este serviço é executado em :actual.',
        'configuration_missing' => 'Este complemento não possui configuração de atendimento completa.',
        'validation_failed' => 'O módulo rejeitou a configuração do complemento.',
        'operation_failed' => 'O módulo não pôde concluir a operação complementar.',
        'manual_required' => 'O módulo requer revisão manual antes que o complemento possa ser alterado.',
        'invalid_service' => 'O complemento não está atribuído a este serviço.',
        'invalid_owner' => 'O complemento e o serviço não pertencem ao mesmo cliente.',
        'not_active' => 'O serviço ou complemento não está ativo.',
        'service_ended' => 'O serviço terminou; nenhuma remoção de complemento é necessária.',
        'unsupported_operation' => 'O módulo não suporta esta operação complementar.',
        'unsupported_parameter' => 'O módulo não suporta este parâmetro complementar.',
        'invalid_unit' => 'A unidade adicional não corresponde à capacidade do módulo.',
        'invalid_value' => 'O valor do complemento não é válido para esta operação.',
        'value_below_minimum' => 'O valor do add-on está abaixo do mínimo do módulo.',
        'value_above_maximum' => 'O valor do add-on está acima do máximo do módulo.',
        'secret_not_allowed' => 'A configuração do complemento contém um valor secreto e não pode ser armazenada.',
        'lease_expired' => 'O aluguel de processamento expirou; a execução foi colocada na fila para outra tentativa.',
        'claim_superseded' => 'Esta tentativa foi substituída por uma reivindicação de execução mais recente.',
    ],
];
