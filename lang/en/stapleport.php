<?php

return [
    'origin' => 'Gateway origin (https://pay.example.org)',
    'pid' => 'Merchant ID (EPAY_PID)',
    'key' => 'Shared secret (EPAY_KEY)',
    'sandbox' => 'Sandbox (USDSP, no invoice payments)',
    'pay' => 'Pay :amount USDT on BNB Smart Chain',
    'test' => 'Test checkout with :amount USDSP (no invoice payment)',
    'unavailable' => 'Stapleport requires HTTPS and an outstanding USD invoice without currency conversion. If unavailable, choose another payment method.',
    'hosted' => 'Use the Stapleport checkout on the invoice.',
    'refund' => 'Refund the payment manually and record the refund in PNLCS.',
];
