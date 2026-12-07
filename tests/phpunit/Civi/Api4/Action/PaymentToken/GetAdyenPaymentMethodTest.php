<?php

namespace Civi\Api4\Action\PaymentToken;

use Civi\Adyen\Test\AdyenTestCase;

/**
 * Tests the PaymentToken.getAdyenPaymentMethod API4 action.
 *
 * @group headless
 */
class GetAdyenPaymentMethodTest extends AdyenTestCase {

  public static function dataStoredPaymentMethods(): array {
    return [
      'card and SEPA' => [
        [
          [
            'brand' => 'visa',
            'expiryMonth' => '03',
            'expiryYear' => '2030',
            'holderName' => 'Ivan Velasquez',
            'id' => 'TOKEN1',
            'lastFour' => '1142',
            'name' => 'VISA',
            'supportedShopperInteractions' => ['Ecommerce', 'ContAuth'],
            'type' => 'scheme',
          ],
          [
            'iban' => 'AT611904300234573201',
            'id' => 'TOKEN2',
            'name' => 'SEPA Direct Debit',
            'ownerName' => 'Ivan Velasquez',
            'supportedShopperInteractions' => ['ContAuth'],
            'type' => 'sepadirectdebit',
          ],
        ],
      ],
      'none' => [NULL],
    ];
  }

  /**
   * Returns the shopper's stored payment methods as they come from Adyen.
   * Called with all parameters as strings.
   *
   * @dataProvider dataStoredPaymentMethods
   */
  public function testGetAdyenPaymentMethod(?array $storedPaymentMethods): void {
    $response = ['paymentMethods' => [['name' => 'Cards', 'type' => 'scheme']]];
    if ($storedPaymentMethods !== NULL) {
      $response['storedPaymentMethods'] = $storedPaymentMethods;
    }
    $adyen = $this->fakeAdyenApi()->addResponse($response);

    $result = civicrm_api4('PaymentToken', 'getAdyenPaymentMethod', [
      'paymentProcessorId' => (string) $this->testProcessor['id'],
      'shopperReference' => 'TEST_SHOPPER_REF',
    ]);

    $this->assertEquals($storedPaymentMethods ?? [], $result->getArrayCopy());
    $request = $adyen->requests[0];
    unset($request['body']['applicationInfo']);
    $this->assertEquals([
      'method' => 'post',
      'url' => 'https://checkout-test.adyen.com/checkout/v68/paymentMethods',
      'body' => ['merchantAccount' => self::TEST_MERCHANT_ACCOUNT, 'shopperReference' => 'TEST_SHOPPER_REF'],
      'apiKey' => 'test_api_key',
    ], $request);
  }

  public function testRequiresAdyenProcessor(): void {
    $dummy = \Civi\Api4\PaymentProcessor::create(FALSE)
      ->setValues([
        'payment_processor_type_id:name' => 'Dummy',
        'name' => 'Dummy',
        'class_name' => 'Payment_Dummy',
        'billing_mode' => 1,
        'domain_id' => 1,
      ])
      ->execute()->single();
    $this->expectExceptionMessage('Supplied Payment Processor must be of type CRM_Core_Payment_Adyen');
    civicrm_api4('PaymentToken', 'getAdyenPaymentMethod', [
      'paymentProcessorId' => $dummy['id'],
      'shopperReference' => 'TEST_SHOPPER_REF',
    ]);
  }

}
