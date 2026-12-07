<?php

namespace Civi\Adyen;

use Civi\Adyen\Test\AdyenTestCase;

/**
 * Processing of webhook events (AUTHORISATION) by WebhookEventHandler.
 *
 * @group headless
 */
class WebhookEventHandlerTest extends AdyenTestCase {

  /**
   * Test that an event with an unknown eventCode is safely ignored.
   */
  public function testIgnoredEventType():void {
    $eventData = $this->loadFixture('webhook-ignored-type.json');
    $handler = new \Civi\Adyen\WebhookEventHandler($eventData);
    $result = $handler->run();
    $this->assertEquals('success', $result->status);
    $this->assertEquals('Event ignored (normal - we do not process "SOME_NON_REQUIRED_TYPE" events)', $result->message);
  }

  /**
   * Test that a successful new AUTHORISED webhook results in a new Completed contribution.
   */
  public function testAuthorisedSuccess():void {
    $eventData = $this->loadFixture('webhook-authorised.json');
    $handler = new \Civi\Adyen\WebhookEventHandler($eventData);
    $result = $handler->run();
    $this->assertInstanceOf(\stdClass::class, $result);
    $this->assertNull($result->exception);
    $this->assertEquals('success', $result->status);

    $this->assertEquals(1, preg_match('/^OK\. Created new contribution (\d+), invoice_id civi-mock-ref-1, trxn_id TQ9J3F3J7G9WHD82\./', $result->message, $matches));

    // Load the contribution to check it is Completed.
    $cn = \Civi\Api4\Contribution::get(FALSE)
    ->addSelect('id', 'contribution_status_id:name')
    ->addWhere('id', '=', $matches[1])
    ->execute()->single();
    $this->assertEquals('Completed', $cn['contribution_status_id:name']);
  }

  /**
   * Test that a successful AUTHORISED webhook firing against a contribution we already updates expiry and card details.
   *
   */
  public function testAuthorisedUpdate():void {

    $eventData = $this->loadFixture('webhook-authorised.json');

    // Create a contact, PaymentToken, a ContributionRecur and a completed Contribution, simulating entities created by existing outside processes.
    $contactID = \Civi\Api4\Contact::create(FALSE)
      ->setValues(['display_name' => 'Wilma'])->execute()->single()['id'];

    // Create a dummy payment token.
    $paymentTokenID = \Civi\Api4\PaymentToken::create(FALSE)
    ->setValues([
      'contact_id' => $contactID,
      'payment_processor_id' => $this->testProcessor['id'],
      'expiry_date' => date('Ymd', strtotime('now + 1 year')),
      'masked_account_number' => 'Visa: 4242',
      'token' => '1234567890',
    ])
    ->execute()->first()['id'];

    $crID = \Civi\Api4\ContributionRecur::create(FALSE)
      ->setValues([
        'contact_id'                   => $contactID,
        'amount'                       => '1.23',
        'currency'                     => 'EUR',
        'financial_type_id'            => 1,
        'frequency_unit'               => 'month',
        'frequency_interval'           => 1,
        'next_sched_contribution_date' => 'today',
        'start_date'                   => 'today',
        'processor_id'                 => 'TEST_SHOPPER_REF',
        'contribution_status_id:name'  => 'In Progress',
        // You cannot set payment_processor_id:name - it picks the live one even though this is_test. So specificy it by ID:
        'payment_processor_id'         => $this->testProcessor['id'],
        'is_test'                      => TRUE,
        'payment_instrument_id:name'   => 'Credit Card',
        'payment_token_id'             => $paymentTokenID,
      ])
      ->execute()->single()['id'];


    // Create initial contribution.
    $cnID = civicrm_api3('Contribution', 'create', [
      'contribution_recur_id'  => $crID,
      'total_amount'           => 1.23,
      'currency'               => 'EUR',
      'contribution_status_id' => 'Completed', // xxx deprecated?
      'invoice_id'             => $eventData['merchantReference'],
      'trxn_id'                => $eventData['pspReference'],
      'is_test'                => TRUE,
      'receive_date'           => 'today',
      'financial_type_id'      => 1,
      'contact_id'             => $contactID,
    ])['id'] ?? NULL;


    // Call webhook
    $handler = new \Civi\Adyen\WebhookEventHandler($eventData);
    $result = $handler->run();
    $this->assertInstanceOf(\stdClass::class, $result);
    $this->assertNull($result->exception);
    $this->assertEquals('success', $result->status);

    $this->assertStringStartsWith("OK. Matched existing contribution $cnID, invoice_id civi-mock-ref-1, trxn_id TQ9J3F3J7G9WHD82. Updated payment token details", $result->message);

    // Load the payment token to check it has been updated.
    $token = \Civi\Api4\PaymentToken::get(FALSE)
    ->addWhere('id', '=', $paymentTokenID)
    ->execute()->single();
    $this->assertEquals('Visa: 1142', $token['masked_account_number']);
    $this->assertEquals('2030-03-31 23:59:00', $token['expiry_date']);

    // load contribution to verify receive_date has been updated
    $contribution = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('receive_date')
      ->addWhere('id', '=', $cnID)
      ->execute()
      ->first();
    $this->assertEquals(\CRM_Utils_Date::processDate($eventData['eventDate']), \CRM_Utils_Date::processDate($contribution['receive_date']));

    // Repeat the webhook call - no updates should occur.
    $handler = new \Civi\Adyen\WebhookEventHandler($eventData);
    $result = $handler->run();
    $this->assertInstanceOf(\stdClass::class, $result);
    $this->assertEquals('success', $result->status);
    $this->assertNull($result->exception);

    $this->assertEquals("OK. Matched existing contribution $cnID, invoice_id civi-mock-ref-1, trxn_id TQ9J3F3J7G9WHD82.", $result->message);
  }

  /**
   * Test that an AUTHORISED webhook with unmatchedContributionBehaviour=retry does not create new contributions
   */
  public function testAuthorisedRetry(): void {
    $eventData = $this->loadFixture('webhook-authorised.json');
    $handler = new \Civi\Adyen\WebhookEventHandler($eventData, ['unmatchedContributionBehaviour' => 'retry']);
    $result = $handler->run();
    $this->assertInstanceOf(\stdClass::class, $result);
    $this->assertEquals('new', $result->status);
    $this->assertNull($result->exception);

    $cn = \Civi\Api4\Contribution::get(FALSE)
      ->selectRowCount()
      ->addWhere('invoice_id', '=', 'civi-mock-ref-1')
      ->execute();
    $this->assertEquals(0, $cn->count(), 'Should not create contribution');
  }

}
