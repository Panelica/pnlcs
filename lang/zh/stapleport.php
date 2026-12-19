<?php

return [
    'origin' => '网关地址 (https://pay.example.org)',
    'pid' => '商户编号 (EPAY_PID)',
    'key' => '共享密钥 (EPAY_KEY)',
    'sandbox' => '沙盒模式（使用 USDSP，不核销账单）',
    'pay' => '在 BNB Smart Chain 上支付 :amount USDT',
    'test' => '使用 :amount USDSP 测试付款（不核销账单）',
    'unavailable' => 'Stapleport 需要 HTTPS 和无需换汇的美元待付账单。如不可用，请选择其他付款方式。',
    'hosted' => '请通过账单上的 Stapleport 收银台付款。',
    'refund' => '请手动退款并在 PNLCS 中登记退款。',
];
