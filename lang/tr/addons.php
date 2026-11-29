<?php

return [
    'executor' => [
        'service_or_addon_missing' => 'Hizmet veya eklenti artık mevcut değil.',
        'module_not_supported' => 'Hizmet modülü teknik eklenti uygulamasını desteklemiyor.',
        'module_mismatch' => 'Eklenti :expected modülü için ayarlanmış, ama bu hizmet :actual üzerinde çalışıyor.',
        'configuration_missing' => 'Bu eklenti için tam bir uygulama yapılandırması yok.',
        'validation_failed' => 'Modül eklenti yapılandırmasını reddetti.',
        'operation_failed' => 'Modül eklenti işlemini tamamlayamadı.',
        'manual_required' => 'Modül, eklenti değiştirilmeden önce manuel inceleme istiyor.',
        'invalid_service' => 'Eklenti bu hizmete atanmamış.',
        'invalid_owner' => 'Eklenti ve hizmet aynı müşteriye ait değil.',
        'not_active' => 'Hizmet veya eklenti etkin değil.',
        'service_ended' => 'Hizmet sona erdi; eklentiyi kaldırmak gerekmiyor.',
        'unsupported_operation' => 'Modül bu eklenti işlemini desteklemiyor.',
        'unsupported_parameter' => 'Modül bu eklenti parametresini desteklemiyor.',
        'invalid_unit' => 'Eklenti birimi modül yetenekleriyle eşleşmiyor.',
        'invalid_value' => 'Eklenti değeri bu işlem için geçersiz.',
        'value_below_minimum' => 'Eklenti değeri modül minimumunun altında.',
        'value_above_maximum' => 'Eklenti değeri modül maksimumunun üzerinde.',
        'secret_not_allowed' => 'Eklenti yapılandırması gizli bir değer içeriyor ve kaydedilemez.',
        'lease_expired' => 'Yürütme kirasi doldu; görev yeniden kuyruğa alındı.',
        'claim_superseded' => 'Bu deneme daha yeni bir görev sahiplenmesiyle değiştirildi.',
    ],
];
