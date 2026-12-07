<?php

use Civi\Api4\AdyenNotification;

/**
 * AdyenNotification.process_pending API specification (optional)
 * This is used for documentation and validation.
 *
 * @param array $spec description of fields supported by this API call
 *
 * @see https://docs.civicrm.org/dev/en/latest/framework/api-architecture/
 */
function _civicrm_api3_adyen_notification_process_pending_spec(&$spec) {

}

/**
 * AdyenNotification.process_pending API
 *
 * Wrapper for the AdyenNotification.processPending v4 API.
 *
 * @deprecated
 *   Use the API4 action AdyenNotification.processPending. The scheduled job
 *   calls it directly.
 *
 * @param array $params
 *
 * @return array
 *   API result descriptor
 *
 * @see civicrm_api3_create_success
 *
 * @throws \CRM_Core_Exception
 */
function civicrm_api3_adyen_notification_process_pending($params) {
  CRM_Core_Error::deprecatedWarning('AdyenNotification.process_pending is deprecated, use the API4 action AdyenNotification.processPending');
  return civicrm_api3_create_success((array) AdyenNotification::processPending(FALSE)->execute(), $params, 'AdyenNotification', 'process_pending');
}
