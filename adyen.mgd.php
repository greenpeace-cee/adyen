<?php

return [
  [
    'name' => 'Adyen',
    'entity' => 'PaymentProcessorType',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Adyen',
        'title' => 'Adyen',
        'description' => 'Adyen Payment Processor',
        'class_name' => 'Payment_Adyen',
        'user_name_label' => 'Merchant Account',
        'password_label' => 'X-API-Key',
        'signature_label' => 'JSON config',
        'url_site_default' => 'http://unused.com',
        'url_site_test_default' => 'http://unused.com',
        'billing_mode' => 1,
        'payment_type' => 1,
        'is_recur' => TRUE,
      ],
      'match' => ['name'],
    ],
  ],
];
