<?php
namespace Civi\Api4\Action\ContributionRecur;

use Civi\Adyen\Test\AdyenTestCase;
use Civi\Adyen\Test\FakeAdyenHttpClient;
use Civi\Api4\Contact;
use Civi\Api4\ContributionRecur;
use Civi\Api4\Contribution;
use Civi\Core\HookInterface;

/**
 * Tests the ContributionRecur.processAdyen API4 action.
 *
 * @group headless
 */
class ProcessAdyenTest extends AdyenTestCase implements HookInterface {

  protected int $contactID;

  /**
   * Holds the payment token ID
   */
  protected int $paymentTokenID;

  /**
   * Holds the primary test ContributionRecur ID
   */
  protected int $crID;

  /**
   * Holds the first test Contribution ID
   */
  protected int $cn1ID;


  /**
   * Holds an override date; if set then our listener on_civi_recur_nextschedcontributiondatealter
   * will set the event's new date to this value.
   */
  protected ?string $overrideNextSchedDate;

  protected bool $hookWasCalled = FALSE;

  protected ?\Civi\Core\Event\GenericHookEvent $nextSchedDateEvent = NULL;

  /**
   * Creates an Adyen payment processor,
   * a contact, a ContributionRecur with a completed Contribution, simulating entities
   * created by existing outside processes.
   *
   * The contribution is a month ago, and the recur is due today.
   */
  public function setUp():void {
    parent::setUp();

    $this->setProcessorConfig($this->testProcessor['id'], ['retryPolicy' => ['+1 day', '+1 week', 'skip']]);

    // Create a contact, PaymentToken, a ContributionRecur and a completed Contribution, simulating entities created by existing outside processes.
    $this->contactID = Contact::create(FALSE)
      ->setValues(['display_name' => 'Wilma'])->execute()->single()['id'];

    // Create a dummy payment token.
    $this->paymentTokenID = \Civi\Api4\PaymentToken::create(FALSE)
      ->setValues([
        'contact_id' => $this->contactID,
        'payment_processor_id' => $this->testProcessor['id'],
        'expiry_date' => date('Ymd', strtotime('now + 1 year')),
        'masked_account_number' => 'visa ... 4242',
        'token' => '1234567890',
      ])
      ->execute()->first()['id'];

    // The contribution we assume is Completed a month ago, and the
    // CR is now due today.
    $dateOfFirstContribution = date('Y-m-d H:i:s', strtotime('today - 1 month'));

    // @todo cycle_day ?
    $this->crID = ContributionRecur::create(FALSE)
      ->setValues([
        'contact_id'                   => $this->contactID,
        'amount'                       => '1.23',
        'currency'                     => 'EUR',
        'financial_type_id:name'       => 'Donation',
        'frequency_unit'               => 'month',
        'frequency_interval'           => 1,
        'next_sched_contribution_date' => 'today',
        'start_date'                   => $dateOfFirstContribution,
        'processor_id'                 => 'TEST_SHOPPER_REF',
        'contribution_status_id:name'  => 'In Progress',
        // You cannot set payment_processor_id:name - it picks the live one even though this is_test. So specificy it by ID:
        'payment_processor_id'         => $this->testProcessor['id'],
        'is_test'                      => TRUE,
        'payment_instrument_id:name'   => 'Credit Card',
        'payment_token_id'             => $this->paymentTokenID,
      ])
      ->execute()->single()['id'];

    // Create initial contribution.
    $this->cn1ID = civicrm_api3('Contribution', 'create', [
      'contribution_recur_id'  => $this->crID,
      'total_amount'           => 1.23,
      'currency'               => 'EUR',
      'contribution_status_id' => 'Completed',
      'trxn_id'                => 'CiviCRM-test-20220809023627',
      'is_test'                => TRUE,
      'receive_date'           => $dateOfFirstContribution,
      'financial_type_id'      => 'Donation',
      'contact_id'             => $this->contactID,
    ])['id'];

  }

  /**
   * This tests the generatePendingContributions method, which is called
   * internally by the ContributionRecur.ProcessAdyen API action.
   *
   * Testing it directly like this enables us to make more fine grained assertions.
   *
   * @dataProvider dataForGeneratePendingContributions
   *
   * @var string $expectedNextSchedContributionDate
   *    'unchanged' means same as $next_sched_contribution_date
   *    '=2022-01-02' The = prefix means that we will set our overrideNextSchedDate to this date, and then expect it.
   *    '2022-01-02' Expect this date, without using our hook override.
   */
  public function testGeneratePendingContributions(
    string $next_sched_contribution_date,
    string $crStatus,
    array $expected,
    string $expectedNextSchedContributionDate = 'unchanged',
    string $repeat = 'nothing'): void {

    // Adjust fixture
    $next_sched_contribution_date = date('Y-m-d 00:00:00', strtotime($next_sched_contribution_date));
    ContributionRecur::update(FALSE)
      ->addValue('contribution_status_id:name', $crStatus)
      ->addValue('next_sched_contribution_date', $next_sched_contribution_date)
      ->addWhere('id', '=', $this->crID)
      ->execute();

    if ((substr($expectedNextSchedContributionDate, 0, 1) === '=')) {
      $expectedNextSchedContributionDate = substr($expectedNextSchedContributionDate, 1);
      $this->overrideNextSchedDate = $expectedNextSchedContributionDate;
    }
    else {
      $this->overrideNextSchedDate = NULL;
    }

    $this->hookWasCalled = FALSE;
    $apiObject = new ProcessAdyen('ContributionRecur', 'processAdyen');
    $apiObject->setCheckPermissions(FALSE);
    $newPending = $apiObject->generatePendingContributions();
    $this->assertIsArray($newPending);

    if ($expected) {
      $this->assertTrue($this->hookWasCalled, 'Hook should have been called.');
      // We expect a contribution to have been created.
      $this->assertArrayHasKey($this->crID, $newPending, "Expected that a Contribution was created for the ContributionRecur but " . count($newPending) . " contributions created.");
      $newContributionID = $newPending[$this->crID];
      $this->assertNotEquals($this->cn1ID, $newContributionID, "Should be new contribution");

      $order = civicrm_api3('Order', 'get', ['id' => $newContributionID, 'sequential' => 1])['values'][0] ?? FALSE;
      $this->assertIsArray($order, 'Failed to load Order for the new contribution');
      $expectations = $expected + [
        'contact_id'            => $this->contactID,
        'total_amount'          => '1.23',
        'contribution_status'   => 'Pending',
        'is_test'               => 1,
        'contribution_recur_id' => $this->crID,
        'financial_type'        => 'Donation',
        'invoice_id'            => "CiviCRM-cn{$newContributionID}-cr{$this->crID}",
      ];
      foreach ($expectations as $key => $value) {
        $this->assertArrayHasKey($key, $order);
        $this->assertEquals($value, $order[$key], "$key differs in contribution");
      }

      // Repeat the call
      $apiObject = new ProcessAdyen('ContributionRecur', 'processAdyen');
      $apiObject->setCheckPermissions(FALSE);
      $newPending = $apiObject->generatePendingContributions();
      $this->assertIsArray($newPending);
      if ($repeat === 'nothing') {
        $this->assertEquals(0, count($newPending), "Expected nothing to happen if we repeated, but something happened!");
      }
      elseif ($repeat === 'no_op_warning') {
        $this->assertArrayHasKey($this->crID, $newPending,
          "Expected that only Contribution ID of 0 was returned for the ContributionRecur key $this->crID but "
          . count($newPending) . " other contributions were returned.");
        $this->assertEquals(0, $newPending[$this->crID], "Expected a zero Contribution ID is returned (meaning no contribution created because there is already a pending one).");
      }
      else {
        throw new \InvalidArgumentException("'$repeat' is not one of nothing|no_op_warning; this is a bug in the test case code.");
      }
    }
    else {
      $this->assertEquals(0, count($newPending), 'We did not expect any contributions to be created');
    }

    if ($expectedNextSchedContributionDate === 'unchanged') {
      $expectedNextSchedContributionDate = $next_sched_contribution_date;
    }
    $next_sched_contribution_date = ContributionRecur::get(FALSE)
      ->addWhere('id', '=', $this->crID)
      ->addSelect('next_sched_contribution_date')
      ->execute()->single()['next_sched_contribution_date'];
    $this->assertEquals(substr($expectedNextSchedContributionDate, 0, 10), substr($next_sched_contribution_date, 0, 10), "Next scheduled date was not as expected.");
  }

  /**
   * Provides a way to test the hook.
   */
  public function on_civi_recur_nextschedcontributiondatealter(\Civi\Core\Event\GenericHookEvent $event) {
    $this->hookWasCalled = TRUE;
    $this->nextSchedDateEvent = $event;
    if (!empty($this->overrideNextSchedDate)) {
      $event->newDate = $this->overrideNextSchedDate;
    }
  }

  public static function dataForGeneratePendingContributions(): array {
    $today = date('Y-m-d 00:00:00');
    $yesterday = date('Y-m-d 00:00:00', strtotime('yesterday'));

    $thisMonth = date('Y-m-01');
    $lastMonth = date('Y-m-01 00:00:00', strtotime("$thisMonth - 1 month"));

    // string $next_sched_contribution_date,
    // string $crStatus,
    // array $contribution expectations
    // string $expectedNextSchedContributionDate = 'unchanged',
    // string $repeat = 'nothing'): void {
    return [
      'A due, In progress CR, should result in a contribution today.' => [
        $today, 'In Progress', ['receive_date' => $today],
        date('Y-m-d 00:00:00', strtotime('today + 1 month')),
      ],
      'Overridden next_sched_contribution_date calculation' => [
        $today, 'In Progress', ['receive_date' => $today],
        '=' . date('Y-m-d 00:00:00', strtotime('today + 6 weeks')),
      ],
      'An In progress CR due tomorrow, should not result in a new contribution.' => [
        'tomorrow', 'In Progress', [],
      ],
      'An Overdue CR due yesterday, should result in a contribution yesterday' => [
        $yesterday, 'In Progress', ['receive_date' => $yesterday],
        date('Y-m-d 00:00:00', strtotime('yesterday + 1 month')),
      ],
      'An Cancelled CR should not result in a new contribution' => [
        $today, 'Cancelled', [],
      ],
      'An In progress CR with two payments overdue should result in a contribution for a month ago, and the next payment should be a month hence.' => [
        // artfulrobot says: The thought here is that (a) this should not occur anyway, and (b) that
        // if someone is to be charged for a month, then they should not be charged twice. This is because
        // as a *donation* it seems unfair from the donor's point of view - better to skip a month for some
        // reason than to be charged twice. Were this for some product or service, it might be more appropriate
        // to make 2 charges; or one for double the amount etc.
        $lastMonth, 'In Progress', ['receive_date' => $lastMonth],
        date('Y-m-d 00:00:00', strtotime("$lastMonth + 2 months")),
        'no_op_warning',
      ],
    ];

  }

  /**
   * Simple test: a payment is due, and successfully submitted. Repeating the call should do nothing.
   *   */
  public function testPaymentDueAndSuccessful():void {

    $this->mockAdyenCheckoutPayments([
      'additionalData' => [
        'paymentMethod' => 'visa',
        'cardSummary' => '1234',
      ],
    ]);

    // Call SUT
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    // Check that a contribution was created correctly
    $this->assertArrayHasKey('newPending', $result);
    $this->assertArrayHasKey($this->crID, $result['newPending'], "Expect that there is a new contribution created for the CR but none was.");
    $contrib = Contribution::get(FALSE)
      ->addJoin('EntityFinancialTrxn AS entity_financial_trxn', 'LEFT', ['entity_financial_trxn.entity_table', '=', "'civicrm_contribution'"], ['entity_financial_trxn.entity_id', '=', 'id'])
      ->addJoin('FinancialTrxn AS financial_trxn', 'LEFT', ['financial_trxn.id', '=', 'entity_financial_trxn.financial_trxn_id'])
      ->addWhere('id', '=', $result['newPending'][$this->crID])
      ->addWhere('is_test', 'IN', [0, 1])
      ->addSelect('receive_date', 'contribution_status_id:name', 'total_amount', 'trxn_id', 'contribution_recur_id', 'invoice_id', 'invoice_number', 'financial_trxn.pan_truncation', 'financial_trxn.card_type_id:name')
      ->execute()->single();
    $this->assertEquals($this->crID, $contrib['contribution_recur_id']);
    $this->assertEquals('Completed', $contrib['contribution_status_id:name']);
    $this->assertEquals(date('Y-m-d 00:00:00'), $contrib['receive_date']);
    $this->assertEquals(1.23, $contrib['total_amount']);
    // Our Invoice ID is Adyen's merchantReference
    $this->assertEquals("CiviCRM-cn{$contrib['id']}-cr{$this->crID}", $contrib['invoice_id']);
    // Adyen's pspReference from the payment is saved as our trxn_id
    $this->assertEquals('DummyPspRef1', $contrib['trxn_id']);
    $this->assertEquals('1234', $contrib['financial_trxn.pan_truncation']);
    $this->assertEquals('Visa', $contrib['financial_trxn.card_type_id:name']);

    // Check that the recur was updated correctly.
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'amount', 'failure_retry_date', 'failure_count', 'cancel_date')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals([
      'id' => $this->crID,
      'contribution_status_id:name' => 'In Progress',
      'amount' => 1.23,
      'failure_retry_date' => NULL,
      'failure_count' => 0,
      'cancel_date' => NULL,
    ], $recur);

    // Call SUT again, nothing should be generated.
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();
    $this->assertEquals(['newPending' => [], 'contributionsProcessed' => []], $result);
  }

  /**
   * Simple test: a payment is due, but it fails
   *
   */
  public function testPaymentDueButFails():void {

    $this->mockAdyenCheckoutPayments([
      'resultCode' => 'Refused',
      'pspReference' => NULL,
      'refusalReasonCode' => 2,
    ]);

    // Call SUT
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    // Check that a contribution was created correctly
    $this->assertFailedContribution($result, 'AD02');

    // Check that the recur was updated correctly.
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'amount', 'failure_retry_date', 'failure_count', 'cancel_date')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals([
      'id' => $this->crID,
      'contribution_status_id:name' => 'Failing',
      'amount' => 1.23,
      'failure_retry_date' => date('Y-m-d 00:00:00', strtotime('today +1 day')),
      'failure_count' => 1,
      'cancel_date' => NULL,
    ], $recur);

    // Call SUT again, nothing should be generated.
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();
    $this->assertEquals(['newPending' => [], 'contributionsProcessed' => []], $result);
  }

  /**
   * Test that when a 2nd payment fails, the next retry is in 1 week's
   * time in accordance with the config (in setup())
   *
   */
  public function testPaymentDueButFails2():void {

    // Adjust the fixture to show one failure, retry due.
    $recur = \Civi\Api4\ContributionRecur::update(FALSE)
      ->addValue('failure_retry_date', date('Y-m-d 00:00:00'))
      ->addValue('failure_count', 1)
      ->addWhere('id', '=', $this->crID)
      ->execute();

    $this->mockAdyenCheckoutPayments(['resultCode' => 'Refused', 'pspReference' => NULL]);

    // Call SUT
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    // Check that a contribution was created correctly
    $this->assertFailedContribution($result);

    // Check that the recur was updated correctly.
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'amount', 'failure_retry_date', 'failure_count', 'cancel_date')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals([
      'id' => $this->crID,
      'contribution_status_id:name' => 'Failing',
      'amount' => 1.23,
      'failure_retry_date' => date('Y-m-d 00:00:00', strtotime('today +1 week')),
      'failure_count' => 2,
      'cancel_date' => NULL,
    ], $recur);

    // Call SUT again, nothing should be generated.
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();
    $this->assertEquals(['newPending' => [], 'contributionsProcessed' => []], $result);
  }

  /**
   * Test that when a 3rd payment fails, there is no retry, but the CR is still not failed
   * time in accordance with the config (in setup())
   */
  public function testPaymentDueButFailsSkipped():void {

    // Adjust the fixture to show two failures, retry due.
    $recur = \Civi\Api4\ContributionRecur::update(FALSE)
      ->addValue('failure_retry_date', date('Y-m-d 00:00:00'))
      ->addValue('failure_count', 2)
      ->addWhere('id', '=', $this->crID)
      ->execute();

    $this->mockAdyenCheckoutPayments(['resultCode' => 'Refused', 'pspReference' => NULL]);

    // Call SUT
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    // Check that a contribution was created correctly
    $this->assertFailedContribution($result);

    // Check that the recur was updated correctly.
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'amount', 'failure_retry_date', 'failure_count', 'cancel_date')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals([
      'id' => $this->crID,
      'contribution_status_id:name' => 'In Progress',
      'amount' => 1.23,
      'failure_retry_date' => NULL,
      'failure_count' => 3,
      'cancel_date' => NULL,
    ], $recur);

    // Call SUT again, nothing should be generated.
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();
    $this->assertEquals(['newPending' => [], 'contributionsProcessed' => []], $result);
  }

  /**
   * Test the 'fail' retry policy.
   */
  public function testPaymentDueButFailsFailed():void {

    // Adjust the config to not allow retries, and immediately fail the CR.
    $this->setProcessorConfig($this->testProcessor['id'], ['retryPolicy' => ['fail']]);

    $this->mockAdyenCheckoutPayments(['resultCode' => 'Refused', 'pspReference' => NULL]);

    // Call SUT
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    // Check that a contribution was created correctly
    $this->assertFailedContribution($result);

    // Check that the recur was updated correctly.
    $recur = \Civi\Api4\ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'failure_retry_date', 'failure_count', 'cancel_date')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertLessThanOrEqual(2, time() - strtotime($recur['cancel_date']), "Cancel date should have been set to now (allowing 2s)");
    unset($recur['cancel_date']);

    $this->assertEquals([
      'id' => $this->crID,
      'contribution_status_id:name' => 'Failed',
      'failure_retry_date' => NULL,
      'failure_count' => 1,
    ], $recur);

    // Call SUT again, nothing should be generated.
    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();
    $this->assertEquals(['newPending' => [], 'contributionsProcessed' => []], $result);
  }

  public static function dataPaymentDetailNotFound(): array {
    return [
      'PaymentDetail not found' => ['803'],
      'No active payment details found for shopper reference' => ['803_3'],
    ];
  }

  /**
   * "PaymentDetail not found" for PayPal means the donor revoked the token:
   * the contribution fails like a refused payment.
   *
   * @dataProvider dataPaymentDetailNotFound
   */
  public function testPayPalPaymentDetailNotFound(string $errorCode): void {
    $this->setPaymentInstrument('PayPal');
    $this->mockAdyenCheckoutPayments($this->adyenException($errorCode));

    $result = ContributionRecur::processAdyen(FALSE)->execute()->getArrayCopy();

    $this->assertFailedContribution($result, 'AD50');
    $recur = ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'failure_count')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals('Failing', $recur['contribution_status_id:name']);
    $this->assertEquals(1, $recur['failure_count']);
  }

  public static function dataAdyenErrors(): array {
    return [
      'Credit Card token not found' => ['Credit Card', '803'],
      'Other PayPal API error' => ['PayPal', '905'],
    ];
  }

  /**
   * Other API errors stop the run and leave the contribution pending.
   *
   * @dataProvider dataAdyenErrors
   */
  public function testAdyenErrors(string $paymentInstrument, string $errorCode): void {
    $this->setPaymentInstrument($paymentInstrument);
    $this->mockAdyenCheckoutPayments($this->adyenException($errorCode));

    $exception = NULL;
    try {
      ContributionRecur::processAdyen(FALSE)->execute();
    }
    catch (\Adyen\AdyenException $e) {
      $exception = $e;
    }

    $this->assertNotNull($exception);
    $contribution = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name')
      ->addWhere('contribution_recur_id', '=', $this->crID)
      ->addWhere('id', '!=', $this->cn1ID)
      ->addWhere('is_test', '=', TRUE)
      ->execute()->single();
    $this->assertEquals('Pending', $contribution['contribution_status_id:name']);
    $recur = ContributionRecur::get(FALSE)
      ->addSelect('contribution_status_id:name', 'failure_count')
      ->addWhere('id', '=', $this->crID)
      ->execute()->single();
    $this->assertEquals(['In Progress', 0], [$recur['contribution_status_id:name'], $recur['failure_count']]);
  }

  /**
   * Sets the recur's payment instrument, after adding PayPal as an instrument.
   */
  private function setPaymentInstrument(string $name): void {
    \Civi\Api4\OptionValue::create(FALSE)
      ->addValue('option_group_id:name', 'payment_instrument')
      ->addValue('name', 'PayPal')
      ->addValue('label', 'PayPal')
      ->execute();
    ContributionRecur::update(FALSE)
      ->addValue('payment_instrument_id:name', $name)
      ->addWhere('id', '=', $this->crID)
      ->execute();
  }

  private function adyenException(string $errorCode): \Adyen\AdyenException {
    return new \Adyen\AdyenException('PaymentDetail not found', 422, NULL, 422, 'validation', NULL, $errorCode);
  }

  /**
   * 19.99 * 100 is 1998.9999999999998 in floating point.
   */
  public function testAttemptPaymentRoundsAmount(): void {
    $adyen = $this->fakeAdyenApi()->addResponse(['resultCode' => 'Authorised']);
    $this->getAdyenProcessor()->attemptPayment([
      'id' => $this->cn1ID,
      'contribution_recur_id' => $this->crID,
      'total_amount' => 19.99,
      'currency' => 'EUR',
      'invoice_id' => 'test',
    ]);
    $this->assertSame(1999, $adyen->requests[0]['body']['amount']['value']);
  }

  /**
   * Listeners get the recur's schedule and can change the next date.
   */
  public function testNextScheduledDateEvent(): void {
    ContributionRecur::update(FALSE)
      ->addWhere('id', '=', $this->crID)
      ->addValue('cycle_day', 7)
      ->execute();
    $this->overrideNextSchedDate = NULL;
    $this->mockAdyenCheckoutPayments([]);

    ContributionRecur::processAdyen(FALSE)->execute();

    $today = date('Y-m-d 00:00:00');
    $event = $this->nextSchedDateEvent;
    $this->assertNotNull($event);
    $this->assertEquals([
      $today,
      date('Y-m-d H:i:s', strtotime("$today + 1 month")),
      1,
      'month',
      7,
      $this->crID,
    ], [
      $event->originalDate,
      $event->newDate,
      $event->frequency_interval,
      $event->frequency_unit,
      $event->cycle_day,
      $event->contribution_recur_id,
    ]);
  }

  public static function dataPaymentRequest(): array {
    return [
      'test mode' => [TRUE, 'https://checkout-test.adyen.com/v71/payments', 'test_api_key', self::TEST_MERCHANT_ACCOUNT],
      'live mode' => [FALSE, 'https://1797a841fbb37ca7-AdyenDemo-checkout-live.adyenpayments.com/checkout/v71/payments', 'live_api_key', self::LIVE_MERCHANT_ACCOUNT],
    ];
  }

  /**
   * The payment request sent to Adyen for a due recur.
   *
   * @dataProvider dataPaymentRequest
   */
  public function testPaymentRequest(bool $isTest, string $url, string $apiKey, string $merchantAccount): void {
    $processorId = $isTest ? $this->testProcessor['id'] : $this->liveProcessor['id'];
    ContributionRecur::update(FALSE)
      ->addWhere('id', '=', $this->crID)
      ->addValue('payment_processor_id', $processorId)
      ->addValue('is_test', $isTest)
      ->execute();
    $adyen = $this->fakeAdyenApi($processorId)->addResponse(['resultCode' => 'Authorised', 'pspReference' => 'PSPREF']);

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $cnID = $result['newPending'][$this->crID];
    $this->assertEquals([TRUE], array_values($result['contributionsProcessed']));
    $this->assertCount(1, $adyen->requests);
    $request = $adyen->requests[0];
    $this->assertEquals([
      'method' => 'post',
      'url' => $url,
      'body' => [
        'amount' => ['currency' => 'EUR', 'value' => 123],
        'reference' => "CiviCRM-cn{$cnID}-cr{$this->crID}",
        'paymentMethod' => ['storedPaymentMethodId' => '1234567890'],
        'shopperInteraction' => 'ContAuth',
        'recurringProcessingModel' => 'Subscription',
        'merchantAccount' => $merchantAccount,
        'shopperReference' => 'TEST_SHOPPER_REF',
      ],
      'apiKey' => $apiKey,
      'options' => ['idempotencyKey' => "CiviCRM-cn{$cnID}-cr{$this->crID}"],
    ], $request);
  }

  /**
   * After a timeout the outcome is unknown: the run stops and the
   * contribution stays pending. The next run sends the same idempotency key,
   * so Adyen returns the original result instead of charging again.
   */
  public function testRetryAfterTimeout(): void {
    $adyen = $this->fakeAdyenApi()
      ->addResponse(new \Adyen\ConnectionException('Could not connect to Adyen'))
      ->addResponse(['resultCode' => 'Authorised', 'pspReference' => 'PSPREF']);

    $exception = NULL;
    try {
      ContributionRecur::processAdyen(FALSE)->execute();
    }
    catch (\Adyen\ConnectionException $e) {
      $exception = $e;
    }
    $this->assertNotNull($exception);
    $pending = Contribution::get(FALSE)
      ->addSelect('contribution_status_id:name', 'invoice_id')
      ->addWhere('contribution_recur_id', '=', $this->crID)
      ->addWhere('id', '!=', $this->cn1ID)
      ->addWhere('is_test', '=', TRUE)
      ->execute()->single();
    $this->assertEquals('Pending', $pending['contribution_status_id:name']);

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $this->assertEquals([$pending['id'] => TRUE], $result['contributionsProcessed']);
    $this->assertCount(2, $adyen->requests);
    $this->assertEquals(['idempotencyKey' => $pending['invoice_id']], $adyen->requests[0]['options']);
    $this->assertEquals($adyen->requests[0], $adyen->requests[1]);
  }

  public static function dataTemplateContribution(): array {
    return [
      'no contribution yet' => ['none'],
      'last contribution failed' => ['Failed'],
    ];
  }

  /**
   * Without a usable contribution to copy, a template contribution is created
   * from the recur.
   *
   * @dataProvider dataTemplateContribution
   */
  public function testCreatesTemplateContribution(string $lastContribution): void {
    $campaignId = \Civi\Api4\Campaign::create(FALSE)->addValue('title', 'Campaign')->execute()->single()['id'];
    ContributionRecur::update(FALSE)
      ->addWhere('id', '=', $this->crID)
      ->addValue('payment_processor_id', $this->liveProcessor['id'])
      ->addValue('is_test', FALSE)
      ->addValue('campaign_id', $campaignId)
      ->addValue('amount', 5.5)
      ->execute();
    Contribution::delete(FALSE)->addWhere('id', '=', $this->cn1ID)->execute();
    if ($lastContribution !== 'none') {
      Contribution::create(FALSE)
        ->setValues([
          'contact_id' => $this->contactID,
          'contribution_recur_id' => $this->crID,
          'financial_type_id:name' => 'Donation',
          'total_amount' => 1.23,
          'contribution_status_id:name' => $lastContribution,
          'receive_date' => date('Y-m-d', strtotime('yesterday')),
        ])
        ->execute();
      ContributionRecur::update(FALSE)
        ->addWhere('id', '=', $this->crID)
        ->addValue('contribution_status_id:name', 'In Progress')
        ->addValue('next_sched_contribution_date', 'today')
        ->execute();
    }
    $this->fakeAdyenApi($this->liveProcessor['id'])->addResponse(['resultCode' => 'Authorised', 'pspReference' => 'PSPREF']);

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $template = Contribution::get(FALSE)
      ->addSelect('contact_id', 'financial_type_id:name', 'payment_instrument_id:name', 'total_amount', 'currency', 'campaign_id', 'contribution_status_id:name')
      ->addWhere('contribution_recur_id', '=', $this->crID)
      ->addWhere('is_template', '=', TRUE)
      ->addWhere('is_test', 'IN', [0, 1])
      ->execute()->single();
    unset($template['id']);
    $this->assertEquals([
      'contact_id' => $this->contactID,
      'financial_type_id:name' => 'Donation',
      'payment_instrument_id:name' => 'Credit Card',
      'total_amount' => 5.5,
      'currency' => 'EUR',
      'campaign_id' => $campaignId,
      'contribution_status_id:name' => 'Template',
    ], $template);
    $contribution = Contribution::get(FALSE)
      ->addSelect('total_amount', 'contribution_status_id:name', 'campaign_id')
      ->addWhere('id', '=', $result['newPending'][$this->crID])
      ->addWhere('is_test', 'IN', [0, 1])
      ->execute()->single();
    $this->assertEquals([5.5, 'Completed', $campaignId], [$contribution['total_amount'], $contribution['contribution_status_id:name'], $contribution['campaign_id']]);
  }

  /**
   * invoicePrefix and failedContributionStatus from the processor's config.
   */
  public function testInvoicePrefixAndFailedContributionStatus(): void {
    $this->setProcessorConfig($this->testProcessor['id'], ['invoicePrefix' => 'GP', 'failedContributionStatus' => 'Cancelled']);
    $this->mockAdyenCheckoutPayments(['resultCode' => 'Refused', 'pspReference' => NULL, 'refusalReasonCode' => 12]);

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $contribution = Contribution::get(FALSE)
      ->addSelect('invoice_id', 'contribution_status_id:name', 'cancel_reason')
      ->addWhere('id', '=', $result['newPending'][$this->crID])
      ->addWhere('is_test', 'IN', [0, 1])
      ->execute()->single();
    $this->assertEquals("GP-cn{$contribution['id']}-cr{$this->crID}", $contribution['invoice_id']);
    $this->assertEquals('Cancelled', $contribution['contribution_status_id:name']);
    $this->assertEquals('AD12', $contribution['cancel_reason']);
  }

  public static function dataCardDetails(): array {
    return [
      'Mastercard' => [['paymentMethod' => 'mc', 'cardSummary' => '4444'], '4444', 'MasterCard'],
      'IBAN' => [['paymentMethod' => 'sepadirectdebit', 'iban' => 'AT611904300234573201'], '3201', NULL],
      'none' => [[], NULL, NULL],
    ];
  }

  /**
   * Card type and the last digits of the card or IBAN go on the payment.
   *
   * @dataProvider dataCardDetails
   */
  public function testCardDetails(array $additionalData, ?string $panTruncation, ?string $cardType): void {
    $this->mockAdyenCheckoutPayments(['additionalData' => $additionalData]);

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $trxn = \Civi\Api4\FinancialTrxn::get(FALSE)
      ->addSelect('pan_truncation', 'card_type_id:name', 'payment_instrument_id:name', 'payment_processor_id', 'trxn_id')
      ->addJoin('EntityFinancialTrxn AS eft', 'INNER', ['eft.financial_trxn_id', '=', 'id'], ['eft.entity_table', '=', "'civicrm_contribution'"])
      ->addWhere('eft.entity_id', '=', $result['newPending'][$this->crID])
      ->addWhere('is_payment', '=', TRUE)
      ->execute()->single();
    $this->assertEquals($panTruncation, $trxn['pan_truncation']);
    $this->assertEquals($cardType, $trxn['card_type_id:name']);
    $this->assertEquals('Credit Card', $trxn['payment_instrument_id:name']);
    $this->assertEquals($this->testProcessor['id'], $trxn['payment_processor_id']);
    $this->assertEquals('DummyPspRef1', $trxn['trxn_id']);
  }

  public static function dataSkippedRecurs(): array {
    return [
      'inactive processor' => ['inactive processor', FALSE],
      'deleted contact' => ['deleted contact', TRUE],
      'cancelled recur' => ['cancelled recur', FALSE],
      'other processor' => ['other processor', FALSE],
    ];
  }

  /**
   * Which due recurs get a pending contribution, and which pending
   * contributions are charged.
   *
   * @dataProvider dataSkippedRecurs
   */
  public function testSkippedRecurs(string $case, bool $createsPending): void {
    switch ($case) {
      case 'inactive processor':
        \Civi\Api4\PaymentProcessor::update(FALSE)
          ->addWhere('id', '=', $this->testProcessor['id'])
          ->addValue('is_active', FALSE)
          ->execute();
        break;

      case 'deleted contact':
        Contact::delete(FALSE)->addWhere('id', '=', $this->contactID)->execute();
        break;

      case 'cancelled recur':
        ContributionRecur::update(FALSE)
          ->addWhere('id', '=', $this->crID)
          ->addValue('contribution_status_id:name', 'Cancelled')
          ->execute();
        break;

      case 'other processor':
        $dummy = \Civi\Api4\PaymentProcessor::create(FALSE)
          ->setValues([
            'payment_processor_type_id:name' => 'Dummy',
            'name' => 'Dummy',
            'class_name' => 'Payment_Dummy',
            'billing_mode' => 1,
            'is_test' => TRUE,
            'domain_id' => 1,
          ])
          ->execute()->single();
        ContributionRecur::update(FALSE)
          ->addWhere('id', '=', $this->crID)
          ->addValue('payment_processor_id', $dummy['id'])
          ->execute();
        break;
    }
    // No Adyen request is expected: the fake fails on any request.
    $this->fakeAdyenApi();

    $result = ContributionRecur::processAdyen(FALSE)->execute();

    $this->assertEquals([], $result['contributionsProcessed']);
    $this->assertEquals($createsPending, isset($result['newPending'][$this->crID]));
  }

  /**
   * A recur without payment token stops the whole run.
   */
  public function testRecurWithoutPaymentToken(): void {
    ContributionRecur::update(FALSE)
      ->addWhere('id', '=', $this->crID)
      ->addValue('payment_token_id', NULL)
      ->execute();
    $this->fakeAdyenApi();
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('[adyen] Cannot process contribution with ID');
    ContributionRecur::processAdyen(FALSE)->execute();
  }

  protected function assertFailedContribution(array $result, $cancelReason = NULL) {
    $this->assertArrayHasKey('newPending', $result);
    $this->assertArrayHasKey($this->crID, $result['newPending'], "Expect that there is a new contribution created for the CR but none was.");
    $contrib = Contribution::get(FALSE)
      ->addWhere('id', '=', $result['newPending'][$this->crID])
      ->addWhere('is_test', 'IN', [0, 1])
      ->addSelect('receive_date', 'contribution_status_id:name', 'total_amount', 'trxn_id', 'contribution_recur_id', 'invoice_id', 'invoice_number', 'cancel_reason', 'cancel_date')
      ->execute()->single();
    $this->assertEquals($this->crID, $contrib['contribution_recur_id']);
    $this->assertEquals('Failed', $contrib['contribution_status_id:name']);
    $this->assertEquals(date('Y-m-d 00:00:00'), $contrib['receive_date']);
    $this->assertEquals(1.23, $contrib['total_amount']);
    // Our Invoice ID is Adyen's merchantReference
    $this->assertEquals("CiviCRM-cn{$contrib['id']}-cr{$this->crID}", $contrib['invoice_id']);
    // Adyen's pspReference is normally saved as our trxn_id, but not when it fails.
    $this->assertEmpty($contrib['trxn_id']);
    $this->assertNotEmpty($contrib['cancel_date']);
    if (!empty($cancelReason)) {
      $this->assertEquals($cancelReason, $contrib['cancel_reason']);
    }

  }

  /**
   * @param array|\Throwable $result
   *   Overrides for the response to the payment request, or an exception to throw
   */
  protected function mockAdyenCheckoutPayments($result): FakeAdyenHttpClient {
    if (!$result instanceof \Throwable) {
      $result += [
        'resultCode' => 'Authorised',
        'pspReference' => 'DummyPspRef1',
      ];
    }
    return $this->fakeAdyenApi()->addResponse($result);
  }

  private function getAdyenProcessor(): \CRM_Core_Payment_Adyen {
    return \Civi\Payment\System::singleton()->getById($this->testProcessor['id']);
  }

}
