<?php

return [
  [
    'name' => 'adyen_notification_event_code',
    'entity' => 'OptionGroup',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'adyen_notification_event_code',
        'title' => 'Adyen Notification Event Code',
        'data_type' => 'Integer',
        'is_active' => TRUE,
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'adyen_notification_status',
    'entity' => 'OptionGroup',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'adyen_notification_status',
        'title' => 'Adyen Notification Status',
        'data_type' => 'Integer',
        'is_active' => TRUE,
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'adyen_notification_event_code_report_available',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'adyen_notification_event_code',
        'value' => 1,
        'name' => 'report_available',
        'label' => 'Report Available',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
  [
    'name' => 'adyen_notification_status_pending',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'adyen_notification_status',
        'value' => 1,
        'name' => 'pending',
        'label' => 'Pending',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
  [
    'name' => 'adyen_notification_status_in_progress',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'adyen_notification_status',
        'value' => 2,
        'name' => 'in_progress',
        'label' => 'In Progress',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
  [
    'name' => 'adyen_notification_status_completed',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'adyen_notification_status',
        'value' => 3,
        'name' => 'completed',
        'label' => 'Completed',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
  [
    'name' => 'adyen_notification_status_ignored',
    'entity' => 'OptionValue',
    'cleanup' => 'never',
    'params' => [
      'version' => 4,
      'values' => [
        'option_group_id.name' => 'adyen_notification_status',
        'value' => 4,
        'name' => 'ignored',
        'label' => 'Ignored',
        'is_active' => TRUE,
      ],
      'match' => ['option_group_id', 'name'],
    ],
  ],
];
