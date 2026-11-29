<?php

return [
    /*
     * The add-on executor is deliberately dark until the integration stage is
     * explicitly enabled. Turning it off must not affect product add-on sales,
     * invoicing or billing.
     */
    'fulfillment' => [
        'enabled' => env('ADDONS_FULFILLMENT_ENABLED', false),

        // A processing execution older than this is reclaimed by the scheduler.
        'processing_timeout_minutes' => (int) env('ADDONS_FULFILLMENT_PROCESSING_TIMEOUT', 15),

        /*
         * The AddonTest service module is only registered in local/testing
         * environments, and only when this switch is on. It has no manifest
         * and must never be discoverable in production.
         */
        'test_module_enabled' => env('ADDONS_TEST_MODULE_ENABLED', false),
    ],
];
