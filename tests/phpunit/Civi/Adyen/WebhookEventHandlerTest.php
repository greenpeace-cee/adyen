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

    $cn = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'total_amount', 'currency', 'receive_date', 'trxn_id', 'financial_type_id:name', 'payment_instrument_id:name', 'contact_id')
      ->addWhere('id', '=', $matches[1])
      ->execute()->single();
    $contactId = $cn['contact_id'];
    unset($cn['id'], $cn['contact_id']);
    $this->assertEquals([
      'contribution_status_id:name' => 'Completed',
      'total_amount' => 1.01,
      'currency' => 'EUR',
      'receive_date' => date('Y-m-d H:i:s', strtotime($eventData['eventDate'])),
      'trxn_id' => 'TQ9J3F3J7G9WHD82',
      'financial_type_id:name' => 'Donation',
      'payment_instrument_id:name' => 'Credit Card',
    ], $cn);
    $trxn = \Civi\Api4\FinancialTrxn::get(FALSE)
      ->addSelect('trxn_date', 'trxn_id', 'total_amount')
      ->addJoin('EntityFinancialTrxn AS eft', 'INNER', ['eft.financial_trxn_id', '=', 'id'], ['eft.entity_table', '=', "'civicrm_contribution'"])
      ->addWhere('eft.entity_id', '=', (int) $matches[1])
      ->addWhere('is_payment', '=', TRUE)
      ->execute()->single();
    $this->assertEquals(date('Y-m-d H:i:s', strtotime($eventData['eventDate'])), $trxn['trxn_date']);
    $this->assertEquals('TQ9J3F3J7G9WHD82', $trxn['trxn_id']);
    $this->assertEquals(1.01, $trxn['total_amount']);
    $email = \Civi\Api4\Email::get(FALSE)
      ->addSelect('email', 'location_type_id:name', 'contact_id.contact_type')
      ->addWhere('contact_id', '=', $contactId)
      ->execute()->single();
    $this->assertEquals('admin@example.com', $email['email']);
    $this->assertEquals('Billing', $email['location_type_id:name']);
    $this->assertEquals('Individual', $email['contact_id.contact_type']);
  }

  /**
   * A new contribution goes to an existing contact with the shopper's name
   * and email, otherwise to a new contact. The oldest of several matching
   * contacts wins.
   */
  public function testAuthorisedContactMatching(): void {
    $existing = \Civi\Api4\Contact::create(FALSE)
      ->setValues(['first_name' => 'Ivan', 'last_name' => 'Velasquez'])
      ->addChain('email', \Civi\Api4\Email::create(FALSE)->setValues(['contact_id' => '$id', 'email' => 'ivan@example.org']))
      ->execute()->single()['id'];
    foreach (['Velasquez', 'Other'] as $lastName) {
      \Civi\Api4\Contact::create(FALSE)
        ->setValues(['first_name' => 'Ivan', 'last_name' => $lastName])
        ->addChain('email', \Civi\Api4\Email::create(FALSE)->setValues(['contact_id' => '$id', 'email' => 'ivan@example.org']))
        ->execute();
    }
    $eventData = $this->loadFixture('webhook-authorised.json');
    $eventData['additionalData']['shopperName'] = 'Ivan Velasquez';

    $eventData['additionalData']['shopperEmail'] = 'ivan@example.org';
    $this->assertEquals($existing, $this->createContribution($eventData)['contact_id']);

    $eventData['merchantReference'] = 'civi-mock-ref-3';
    $eventData['pspReference'] = 'THIRDPSPREF';
    $eventData['additionalData']['shopperName'] = 'Ivan Petrov';
    $contact = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('last_name')
      ->addWhere('id', '=', $this->createContribution($eventData)['contact_id'])
      ->execute()->single();
    $this->assertEquals('Petrov', $contact['last_name']);
    $eventData['additionalData']['shopperName'] = 'Ivan Velasquez';

    $eventData['merchantReference'] = 'civi-mock-ref-2';
    $eventData['pspReference'] = 'SECONDPSPREF';
    $eventData['additionalData']['shopperEmail'] = 'other@example.org';
    $contact = \Civi\Api4\Contact::get(FALSE)
      ->addSelect('first_name', 'last_name', 'email_primary.email')
      ->addWhere('id', '=', $this->createContribution($eventData)['contact_id'])
      ->execute()->single();
    $this->assertNotEquals($existing, $contact['id']);
    $this->assertEquals(['Ivan', 'Velasquez', 'other@example.org'], [$contact['first_name'], $contact['last_name'], $contact['email_primary.email']]);
  }

  /**
   * Without a shopper email, the name alone doesn't identify a contact.
   */
  public function testAuthorisedWithoutEmailCreatesContact(): void {
    $existing = \Civi\Api4\Contact::create(FALSE)
      ->setValues(['first_name' => 'Ivan', 'last_name' => 'Velasquez'])
      ->execute()->single()['id'];
    $eventData = $this->loadFixture('webhook-authorised.json');
    $eventData['additionalData']['shopperName'] = 'Ivan Velasquez';
    unset($eventData['additionalData']['shopperEmail']);

    $contactId = $this->createContribution($eventData)['contact_id'];

    $this->assertNotEquals($existing, $contactId);
    $contact = \Civi\Api4\Contact::get(FALSE)->addWhere('id', '=', $contactId)->execute()->single();
    $this->assertEquals(['Ivan', 'Velasquez'], [$contact['first_name'], $contact['last_name']]);
  }

  public static function dataUnmatchedContributionBehaviour(): array {
    return [
      'create' => ['create'],
      'retry' => ['retry'],
    ];
  }

  /**
   * Adyen sends "success" as a string. A failed authorisation creates no
   * contribution and isn't retried, but still adds the pspReference to a
   * matching contribution.
   *
   * @dataProvider dataUnmatchedContributionBehaviour
   */
  public function testAuthorisedFailure(string $unmatchedContributionBehaviour): void {
    $config = ['unmatchedContributionBehaviour' => $unmatchedContributionBehaviour];
    $eventData = $this->loadFixture('webhook-authorised.json');
    $eventData['success'] = 'false';
    $result = (new WebhookEventHandler($eventData, $config))->run();
    $this->assertEquals('success', $result->status);
    $this->assertStringStartsWith('Ignoring Authorization not successful', $result->message);
    $this->assertEquals(0, \Civi\Api4\Contribution::get(FALSE)
      ->selectRowCount()
      ->addWhere('invoice_id', '=', 'civi-mock-ref-1')
      ->execute()
      ->count());

    $cnID = \Civi\Api4\Contribution::create(FALSE)
      ->setValues([
        'contact_id' => \Civi\Api4\Contact::create(FALSE)->execute()->single()['id'],
        'financial_type_id:name' => 'Donation',
        'total_amount' => 1.01,
        'contribution_status_id:name' => 'Failed',
        'invoice_id' => 'civi-mock-ref-1',
        'receive_date' => '2022-08-09 16:36:59',
      ])
      ->execute()->single()['id'];
    $result = (new WebhookEventHandler($eventData, $config))->run();
    $this->assertStringStartsWith("OK. Matched existing contribution $cnID", $result->message);
    $cn = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('trxn_id', 'contribution_status_id:name')
      ->addWhere('id', '=', $cnID)
      ->execute()->single();
    $this->assertEquals('TQ9J3F3J7G9WHD82', $cn['trxn_id']);
    $this->assertEquals('Failed', $cn['contribution_status_id:name']);
  }

  /**
   * An existing trxn_id and an earlier receive_date are kept.
   */
  public function testAuthorisedKeepsExistingDetails(): void {
    $cnID = \Civi\Api4\Contribution::create(FALSE)
      ->setValues([
        'contact_id' => \Civi\Api4\Contact::create(FALSE)->execute()->single()['id'],
        'financial_type_id:name' => 'Donation',
        'total_amount' => 1.01,
        'contribution_status_id:name' => 'Completed',
        'invoice_id' => 'civi-mock-ref-1',
        'trxn_id' => 'OTHER',
        'receive_date' => '2022-08-01 10:00:00',
      ])
      ->execute()->single()['id'];

    $result = (new WebhookEventHandler($this->loadFixture('webhook-authorised.json')))->run();

    $this->assertEquals("OK. Matched existing contribution $cnID, invoice_id civi-mock-ref-1, trxn_id OTHER.", $result->message);
    $cn = \Civi\Api4\Contribution::get(FALSE)
      ->addSelect('trxn_id', 'receive_date')
      ->addWhere('id', '=', $cnID)
      ->execute()->single();
    $this->assertEquals(['OTHER', '2022-08-01 10:00:00'], [$cn['trxn_id'], $cn['receive_date']]);
  }

  public function testInvalidUnmatchedContributionBehaviour(): void {
    $result = (new WebhookEventHandler($this->loadFixture('webhook-authorised.json'), ['unmatchedContributionBehaviour' => 'ignore']))->run();
    $this->assertEquals('error', $result->status);
    $this->assertEquals("Invalid value 'ignore' for unmatchedContributionBehaviour", $result->message);
  }

  /**
   * Runs the handler for an AUTHORISATION event that creates a contribution.
   */
  private function createContribution(array $eventData): array {
    $result = (new WebhookEventHandler($eventData))->run();
    $this->assertEquals('success', $result->status, $result->message);
    return \Civi\Api4\Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', $eventData['merchantReference'])
      ->execute()
      ->single();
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
        'financial_type_id:name'       => 'Donation',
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
      'financial_type_id'      => 'Donation',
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
