<?php
/*
 +--------------------------------------------------------------------+
 | Copyright CiviCRM LLC. All rights reserved.                        |
 |                                                                    |
 | This work is published under the GNU AGPLv3 license with some      |
 | permitted exceptions and without any warranty. For full license    |
 | and copyright information, see https://civicrm.org/licensing       |
 +--------------------------------------------------------------------+
 */

use CRM_Adyen_ExtensionUtil as E;
use Civi\Payment\Exception\PaymentProcessorException;

/**
 * Class CRM_Core_Payment_Adyen
 */
class CRM_Core_Payment_Adyen extends CRM_Core_Payment {

  /**
   * How many failures before we fail the ContributionRecur?
   */
  public const MAX_FAILURES = 3;

  /**
   * @var \Adyen\Client
   */
  public $client;

  /**
   */
  public $mocks = [];

  /**
   * Constructor
   *
   * @param string $mode
   *   (deprecated) The mode of operation: live or test.
   * @param array $paymentProcessor
   */
  public function __construct($mode, $paymentProcessor) {
    $this->_paymentProcessor = $paymentProcessor;

    if (defined('ADYEN_PHPUNIT_TEST') && isset($GLOBALS['mockAdyenClient'])) {
      // When under test, prefer the mock.
      $this->client = $GLOBALS['mockAdyenClient'];
    }
    else {
      // Normally we create a new adyen client.
      // You can configure only one of live/test so don't initialize AdyenClient if keys are blank
      //
      // @todo artfulrobot: So is the assumption that we don't have details
      // (password) in place for both live and test? WHY can you only configure
      // one of live/test?
      if (!empty($this->getXApiKey())) {
        $this->client = new \Adyen\Client();
        $this->setAPIParams();
      }
    }
  }

  /**
   * @return string
   */
  public function getXApiKey() {
    return trim($this->_paymentProcessor['password'] ?? '');
  }

  /**
   * @see https://docs.adyen.com/development-resources/live-endpoints#live-url-prefix
   *
   * @return string
   */
  public function getURLPrefix() {
    return $this->getExtraConfig()['urlPrefix'] ?? '';
  }

  public function getMerchantAccount() {
    return trim($this->_paymentProcessor['user_name'] ?? '');
  }

  public function getClientKey() {
    return $this->getExtraConfig()['clientKey'] ?? '';
  }

  /**
   * @return array
   */
  public function getHMACKeys() {
    return $this->getExtraConfig()['hmacKeys'] ?? [];
  }

  /**
   * @return array
   */
  public function getRetryPolicy(): array {
    $policy =  $this->getExtraConfig()['retryPolicy'] ?? ['skip'];
    return $policy;
  }

  public function getExtraConfig() {
    $parsed = json_decode($this->_paymentProcessor['signature'] ?? '', TRUE);
    return $parsed ?? [];
  }

  /**
   * Set API parameters for Adyen (such as identifier, api version, api key)
   */
  public function setAPIParams() {
    $this->client->setXApiKey($this->getXApiKey());
    $this->client->setApplicationName('CiviCRM Application');
    if (!empty($this->_paymentProcessor['is_test'])) {
      $this->client->setEnvironment(\Adyen\Environment::TEST);
    }
    else {
      $this->client->setEnvironment(\Adyen\Environment::LIVE, $this->getURLPrefix());
    }
  }

  /**
   * Attempt to take a payment for a subscription.
   *
   * @see https://docs.adyen.com/online-payments/tokenization/create-and-use-tokens?tab=codeBlockpay_subscriptions_yjkfY_PHP_4
   *
   * @return array with keys: success (bool), pspReference (string), resultCode (string)
   *
   * @throw \InvalidArgumentException if there is something wrong with the data our end.
   */
  public function attemptPayment(array $contribution): array {
    // Load the storedPaymentMethodId from the payment token for this recur.
    $recurAndToken = \Civi\Api4\ContributionRecur::get(FALSE)
    ->addSelect('processor_id', 'payment_token.token', 'payment_token.expiry_date')
    ->addJoin('PaymentToken AS payment_token', 'INNER', ['payment_token_id', '=', 'payment_token.id'])
    ->addWhere('id', '=', (int) ($contribution['contribution_recur_id'] ?? 0))
    ->execute()->first();

    if (empty($recurAndToken['processor_id'])) {
      throw new \InvalidArgumentException("[adyen] Cannot process contribution with ID $contribution[id] because there was no processor_id (shopperReference) on the ContributionRecur (ID $contribution[contribution_recur_id]).");
    }
    if (empty($recurAndToken['payment_token.token'])) {
      throw new \InvalidArgumentException("[adyen] Cannot process contribution with ID $contribution[id] because there was no PaymentToken associated with the ContributionRecur (ID $contribution[contribution_recur_id]).");
    }
    if (!empty($recurAndToken['payment_token.expiry_date']) && strtotime($recurAndToken['payment_token.expiry_date']) < time()) {
      // throw new \InvalidArgumentException("[adyen] Cannot process contribution with ID $contribution[id] because there the PaymentToken has expired.");
      Civi::log()->notice("[adyen] attemptPayment is about to submit a payment request against the payment token for ContributionRecur id {$contribution['contribution_recur_id']} (Contribution ID {$contribution['id']}) expired at {$recurAndToken['payment_token.expiry_date']}. This might still succeed due to Adyen’s 'Account updater' feature.");
    }

    $service = $this->adyenFactory(\Adyen\Service\Checkout\PaymentsApi::class, $this->client);
    $params = [
      'amount'        => [
        'currency' => $contribution['currency'],
        'value'    => (int) round($contribution['total_amount'] * 100),
      ],
      'reference'     => $contribution['invoice_id'],
      'paymentMethod' => [
        // this is optional - skipping it means we don't have to bother mapping
        // Civi payment instruments to adyen payment types
        // 'type'                  => 'scheme',
        'storedPaymentMethodId' => $recurAndToken['payment_token.token'],
      ],
      // The following key is included in the example in the Adyen docs, but
      // surely this makes no sense in an API driven workflow? Assuming it's
      // optional and left in the example by mistake.
      // 'returnUrl'             => 'https://your-company.com/checkout/',
      'shopperInteraction'       => 'ContAuth',
      'recurringProcessingModel' => 'Subscription',
      'merchantAccount'          => $this->getMerchantAccount(),
      'shopperReference'         => $recurAndToken['processor_id'],
      // The following is not listed in the docs.
      // 'clientKey'                => $this->getClientKey(),
    ];

    // A request that timed out may still have been processed. With the same
    // key, a retry gets the original result instead of charging again.
    $requestOptions = ['idempotencyKey' => $contribution['invoice_id']];
    $result = $service->payments(new \Adyen\Model\Checkout\PaymentRequest($params), $requestOptions)->toArray();
    if (in_array($result['resultCode'] ?? '', ['Received', 'Authorised'])) {
      // Looks good. The caller should store pspReference as a trxn id.
      $result['success'] = TRUE;
    }
    else {
      $result['success'] = FALSE;
    }
    return $result;
  }

  /**
   * Get stored payment details for $shopperReference
   *
   * @param string $shopperReference
   *
   * @return mixed
   * @throws \Adyen\AdyenException
   */
  public function getStoredPaymentMethod(string $shopperReference) {
    $checkout = new \Adyen\Service\Checkout\PaymentsApi($this->client);
    return $checkout->paymentMethods(new \Adyen\Model\Checkout\PaymentMethodsRequest([
      'merchantAccount' => $this->getMerchantAccount(),
      'shopperReference' => $shopperReference,
    ]))->toArray();
  }


  /**
   * Allow mocking services in tests.
   */
  public function adyenFactory($className, ...$constructorArgs) {
    if (isset($this->mocks[$className])) {
      $callable = $this->mocks[$className];
      return $callable($constructorArgs);
    }
    else {
      return new $className(...$constructorArgs);
    }
  }

  /**
   * This function checks to see if we have the right config values.
   *
   * @todo artfulrobot: the code in this function will ALWAYS return NULL
   *
   * @return null|string
   *   The error message if any.
   */
  public function checkConfig() {
    // $error = [];
    // if (!empty($error)) {
    //   return implode('<p>', $error);
    // }
    // else {
    //   return NULL;
    // }
  }

  /**
   * Override CRM_Core_Payment function
   *
   * @return string
   */
  public function getPaymentTypeName() {
    return 'credit_card';
  }

  /**
   * Override CRM_Core_Payment function
   *
   * @return string
   */
  public function getPaymentTypeLabel() {
    return E::ts('Adyen');
  }

  /**
   * Payments can't be taken through CiviCRM forms.
   *
   * @return bool
   */
  public function supportsBackOffice() {
    return FALSE;
  }

  /**
   * We can edit adyen recurring contributions
   * @return bool
   */
  public function supportsEditRecurringContribution() {
    return FALSE;
  }

  public function supportsRecurring() {
    return TRUE;
  }

  /**
   * Does this payment processor support refund?
   *
   * @return bool
   */
  public function supportsRefund() {
    return FALSE;
  }

  /**
   * Can we set a future recur start date?
   * @return bool
   */
  public function supportsFutureRecurStartDate() {
    return FALSE;
  }

  /**
   * Is an authorize-capture flow supported.
   *
   * @return bool
   */
  protected function supportsPreApproval() {
    return FALSE;
  }

  /**
   * Does this processor support cancelling recurring contributions through code.
   *
   * @return bool
   */
  protected function supportsCancelRecurring() {
    return FALSE;
  }

  /**
   * Does the processor support the user having a choice as to whether to cancel the recurring with the processor?
   *
   * If this returns TRUE then there will be an option to send a cancellation request in the cancellation form.
   *
   * This would normally be false for processors where CiviCRM maintains the schedule.
   *
   * @return bool
   */
  protected function supportsCancelRecurringNotifyOptional() {
    return TRUE;
  }

  /**
   * Override CRM_Core_Payment function
   *
   * @return array
   */
  public function getPaymentFormFields() {
    return [];
  }

  /**
   * Return an array of all the details about the fields potentially required for payment fields.
   *
   * Only those determined by getPaymentFormFields will actually be assigned to the form
   *
   * @return array
   *   field metadata
   */
  public function getPaymentFormFieldsMetadata() {
    return [];
  }

  /**
   * Get billing fields required for this processor.
   *
   * We apply the existing default of returning fields only for payment processor type 1. Processors can override to
   * alter.
   *
   * @param int $billingLocationID
   *
   * @return array
   */
  public function getBillingAddressFields($billingLocationID = NULL) {
    return [];
  }

  /**
   * Get form metadata for billing address fields.
   *
   * @param int $billingLocationID
   *
   * @return array
   *    Array of metadata for address fields.
   */
  public function getBillingAddressFieldsMetadata($billingLocationID = NULL) {
    return [];
  }






  /*
   * Sets a mock adyen client object for this object and all future created
   * instances. This should only be called by phpunit tests.
   *
   * Nb. cannot change other already-existing instances.
   */
  public function setMockAdyenClient($client) {
    if (!defined('ADYEN_PHPUNIT_TEST')) {
      throw new \RuntimeException("setMockAdyenClient was called while not in a ADYEN_PHPUNIT_TEST");
    }
    $GLOBALS['mockAdyenClient'] = $this->client = $client;
  }

  /**
   * Payments can't be taken through CiviCRM forms. Without this, core would
   * record them as completed without charging anything.
   *
   * @throws \Civi\Payment\Exception\PaymentProcessorException
   */
  public function doPayment(&$params, $component = 'contribute') {
    throw new PaymentProcessorException('Adyen payments can\'t be taken through CiviCRM forms.');
  }


  /**
   * Process incoming payment notification (IPN).
   *
   * @throws \CRM_Core_Exception
   * @throws \CiviCRM_API3_Exception
   */
  public function handlePaymentNotification() {
    // Set default http response to 200
    http_response_code(200);
    $request = file_get_contents('php://input');
    $handler = new CRM_Core_Payment_AdyenIPN($this);
    $handler->handleRequest([], $request);
    echo '[accepted]';
    CRM_Utils_System::civiExit();
  }

  /**
   * Called by mjwshared extension's queue processor api3 Job.process_paymentprocessor_webhooks
   *
   * The array parameter contains a row of PaymentprocessorWebhook data, which represents a single GC event
   *
   * Return TRUE for success, FALSE if there's a problem
   */
  public function processWebhookEvent(array $webhookEvent) :bool {
    $handler = new CRM_Core_Payment_AdyenIPN($this);
    return $handler->processQueuedWebhookEvent($webhookEvent);
  }

}
