<?php

namespace Civi\Adyen;

use Civi\Adyen\Test\AdyenTestCase;

/**
 * The payment processor as seen by core's payment forms.
 *
 * @group headless
 */
class PaymentProcessorTest extends AdyenTestCase {

  /**
   * Payments can't be taken through CiviCRM forms.
   */
  public function testDoPaymentFails(): void {
    $processor = \Civi\Payment\System::singleton()->getById($this->testProcessor['id']);
    $params = ['amount' => 10, 'currency' => 'EUR', 'contributionID' => 1];
    $this->expectException(\Civi\Payment\Exception\PaymentProcessorException::class);
    $processor->doPayment($params);
  }

  public function testNotAvailableInBackOffice(): void {
    $processor = \Civi\Payment\System::singleton()->getById($this->testProcessor['id']);
    $this->assertFalse($processor->supports('BackOffice'));
  }

}
