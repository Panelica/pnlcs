<?php

return [
    'executor' => [
        'service_or_addon_missing' => '服务或附加项已不存在。',
        'module_not_supported' => '服务模块不支持附加项的技术执行。',
        'module_mismatch' => '该附加项是为 :expected 模块设置的，但此服务运行在 :actual 上。',
        'configuration_missing' => '此附加项缺少完整的执行配置。',
        'validation_failed' => '模块拒绝了附加项配置。',
        'operation_failed' => '模块无法完成附加项操作。',
        'manual_required' => '模块需要人工审核后才能更改附加项。',
        'invalid_service' => '附加项未分配到此服务。',
        'invalid_owner' => '附加项和服务不属于同一客户。',
        'not_active' => '服务或附加项未处于活动状态。',
        'service_ended' => '服务已结束，无需移除附加项。',
        'unsupported_operation' => '模块不支持此附加项操作。',
        'unsupported_parameter' => '模块不支持此附加项参数。',
        'invalid_unit' => '附加项单位与模块能力不匹配。',
        'invalid_value' => '此操作中的附加项值无效。',
        'value_below_minimum' => '附加项值低于模块最小值。',
        'value_above_maximum' => '附加项值高于模块最大值。',
        'secret_not_allowed' => '附加项配置包含机密值，无法保存。',
        'lease_expired' => '执行租约已过期；任务已重新排队。',
        'claim_superseded' => '此尝试已被更新的任务认领取代。',
    ],
];
