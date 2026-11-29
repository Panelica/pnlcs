<?php

return [
    'title' => '银行付款',
    'description' => '根据电子邮件通知以及 CSV、MT940 和 CAMT.053 对账单自动核对银行转账。',
    'menu' => '银行付款',
    'menu_dashboard' => '概览',
    'menu_transactions' => '交易',
    'menu_mailboxes' => '邮箱',
    'menu_matches' => '匹配队列',
    'menu_logs' => '同步日志',
    'activated' => '银行付款插件已启用。',
    'deactivated' => '银行付款插件已停用。',
    'migrations_missing' => '缺少表 :table。请先运行 php artisan migrate。',
    'tables_failed' => '无法创建插件表：:error',
    'upgraded' => '已从版本 :version 更新。',
];
