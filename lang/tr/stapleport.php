<?php

return [
    'origin' => 'Ağ geçidi adresi (https://pay.example.org)',
    'pid' => 'Satıcı kimliği (EPAY_PID)',
    'key' => 'Paylaşılan gizli anahtar (EPAY_KEY)',
    'sandbox' => 'Test modu (USDSP, fatura ödenmez)',
    'pay' => 'BNB Smart Chain üzerinden :amount USDT öde',
    'test' => ':amount USDSP ile dene (fatura ödenmez)',
    'unavailable' => 'Stapleport, HTTPS bağlantısı ve kur dönüşümü yapılmamış ödenmemiş bir USD faturası gerektirir. Kullanılamıyorsa başka bir ödeme yöntemi seçin.',
    'hosted' => 'Faturadaki Stapleport ödeme sayfasını kullanın.',
    'refund' => 'Ödemeyi elle iade edin ve iadeyi PNLCS sistemine kaydedin.',
];
