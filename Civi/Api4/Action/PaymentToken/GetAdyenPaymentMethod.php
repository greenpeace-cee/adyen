<?php
namespace Civi\Api4\Action\PaymentToken;

use Civi\Api4\Generic\Result;
use CRM_Core_Payment_Adyen;

class GetAdyenPaymentMethod extends \Civi\Api4\Generic\AbstractAction
{

  /**
   * Adyen Payment Processor
   *
   * @var int
   * @required
   * @fkEntity PaymentProcessor
   */
  protected $paymentProcessorId;

  /**
   * Adyen shopper reference
   *
   * @var string
   * @required
   */
  protected $shopperReference;

  /**
   * Do stuff
   */
  public function _run(Result $result) {
    $paymentProcessor = \Civi\Payment\System::singleton()->getById($this->paymentProcessorId);
    if (!$paymentProcessor instanceof CRM_Core_Payment_Adyen) {
      throw new \CRM_Core_Exception('Supplied Payment Processor must be of type CRM_Core_Payment_Adyen');
    }
    $paymentMethods = $paymentProcessor->getStoredPaymentMethod($this->shopperReference);
    foreach ($paymentMethods['storedPaymentMethods'] ?? [] as $key => $paymentMethod) {
      $result[$key] = $paymentMethod;
    }
  }

}
