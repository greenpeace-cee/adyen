<?php

use CRM_Adyen_ExtensionUtil as E;

return [
  [
    'name' => 'Job_ProcessSettlementDetailReports',
    'entity' => 'Job',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'Adyen: Process Settlement Detail Reports',
        'description' => E::ts('Download and process the settlement detail reports Adyen notified CiviCRM about'),
        'api_entity' => 'AdyenNotification',
        'api_action' => 'processPending',
        'parameters' => "version=4\ncheckPermissions=0",
      ],
      'match' => [
        'name',
      ],
    ],
  ],
];
