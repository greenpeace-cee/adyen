<?php

namespace Civi\Adyen;

use Civi\Adyen\Test\AdyenTestCase;
use Civi\Api4\Contribution;
use Civi\Api4\PaymentprocessorWebhook;

/**
 * Payment notifications (webhooks) sent by Adyen to civicrm/payment/ipn/<id>,
 * and the processing of the queued events.
 *
 * @group headless
 */
class PaymentNotificationTest extends AdyenTestCase {

  private function authorisation(array $values = []): array {
    $item = array_replace_recursive($this->loadFixture('webhook-authorised.json'), [
      'merchantAccountCode' => self::TEST_MERCHANT_ACCOUNT,
    ], $values);
    unset($item['additionalData']['hmacSignature']);
    return $item;
  }

  /**
   * POSTs $body to the IPN URL of the test-mode processor.
   */
  private function postNotification(string $body): array {
    return $this->runPage($body, function () {
      \CRM_Core_Payment::handlePaymentMethod('PaymentNotification', ['processor_id' => $this->testProcessor['id']]);
    });
  }

  private function getQueuedEvents(): array {
    return (array) PaymentprocessorWebhook::get(FALSE)
      ->addWhere('payment_processor_id', '=', $this->testProcessor['id'])
      ->addOrderBy('id')
      ->execute();
  }

  /**
   * Signed events for the processor's merchant account are queued. Any of the
   * configured HMAC keys can sign them.
   */
  public function testQueuesSignedEvents(): void {
    $first = $this->sign($this->authorisation());
    $second = $this->sign($this->authorisation([
      'pspReference' => 'SECONDPSPREF',
      'merchantReference' => 'civi-mock-ref-2',
      'eventCode' => 'CAPTURE',
    ]), self::OTHER_HMAC_KEY);
    $otherAccount = $this->sign($this->authorisation([
      'pspReference' => 'OTHERPSPREF',
      'merchantAccountCode' => self::LIVE_MERCHANT_ACCOUNT,
    ]));

    [$status, $output] = $this->postNotification($this->notificationBody($first, $second, $otherAccount));

    $this->assertEquals(200, $status);
    $this->assertEquals('[accepted]', $output);
    $events = $this->getQueuedEvents();
    $this->assertCount(2, $events);
    foreach ([$first, $second] as $i => $item) {
      $this->assertEquals('new', $events[$i]['status']);
      $this->assertEquals($item['eventDate'], $events[$i]['event_id']);
      $this->assertEquals($item['eventCode'], $events[$i]['trigger']);
      $this->assertEquals($item['pspReference'], $events[$i]['identifier']);
      $this->assertEquals($item, json_decode($events[$i]['data'], TRUE));
      $this->assertNotEmpty($events[$i]['created_date']);
      $this->assertEmpty($events[$i]['processed_date']);
    }
  }

  /**
   * A configured key that isn't hex is skipped; the other keys still work.
   */
  public function testSkipsInvalidHmacKeys(): void {
    $this->setProcessorConfig($this->testProcessor['id'], ['hmacKeys' => ['not a hex key', self::HMAC_KEY]]);

    [$status, $output] = $this->postNotification($this->notificationBody($this->sign($this->authorisation())));

    $this->assertEquals(200, $status, $output);
    $this->assertCount(1, $this->getQueuedEvents());
  }

  /**
   * HMAC keys that aren't a list reject the notification like a wrong key.
   */
  public function testRejectsHmacKeysThatAreNotAList(): void {
    $this->setProcessorConfig($this->testProcessor['id'], ['hmacKeys' => self::HMAC_KEY]);

    [$status, $output] = $this->postNotification($this->notificationBody($this->sign($this->authorisation())));

    $this->assertEquals(500, $status);
    $this->assertEquals(['error' => 'Invalid notification: HMAC verification failed'], json_decode($output, TRUE));
  }

  public static function dataInvalidNotifications(): array {
    return [
      'no notification items' => ['no items', 'Invalid notification payload: notificationItems is empty'],
      'empty notification item' => ['empty item', 'Invalid notification payload: is empty'],
      'no signature' => ['unsigned', 'Invalid notification: no HMAC signature provided'],
      'unknown key' => ['unknown key', 'Invalid notification: HMAC verification failed'],
      'tampered amount' => ['tampered', 'Invalid notification: HMAC verification failed'],
    ];
  }

  /**
   * An invalid notification is rejected as a whole: nothing is queued, and
   * Adyen gets an error response, so it retries the notification later.
   *
   * @dataProvider dataInvalidNotifications
   */
  public function testRejectsInvalidNotifications(string $case, string $error): void {
    $valid = $this->sign($this->authorisation());
    $invalid = $this->authorisation(['pspReference' => 'INVALIDPSPREF']);
    switch ($case) {
      case 'no items':
        $body = json_encode(['live' => 'false']);
        break;

      case 'empty item':
        $body = $this->notificationBody($valid, []);
        break;

      case 'unsigned':
        $body = $this->notificationBody($valid, $invalid);
        break;

      case 'unknown key':
        $body = $this->notificationBody($valid, $this->sign($invalid, str_repeat('AB', 32)));
        break;

      case 'tampered':
        $tampered = $this->sign($invalid);
        $tampered['amount']['value']++;
        $body = $this->notificationBody($valid, $tampered);
        break;
    }

    [$status, $output] = $this->postNotification($body);

    $this->assertEquals(500, $status);
    $this->assertEquals(['error' => $error], json_decode($output, TRUE));
    $this->assertCount(0, $this->getQueuedEvents());
  }

  /**
   * mjwshared's scheduled job processes the queued events through the
   * processor and stores the outcome on the event.
   */
  public function testScheduledJobProcessesQueuedEvents(): void {
    $authorisation = $this->sign($this->authorisation());
    $ignored = $this->sign($this->authorisation(['pspReference' => 'CAPTUREPSPREF', 'eventCode' => 'CAPTURE']));
    $this->postNotification($this->notificationBody($authorisation, $ignored));

    $result = civicrm_api3('Job', 'process_paymentprocessor_webhooks', []);

    $this->assertEquals(2, $result['values']['processed']);
    [$authorisationEvent, $ignoredEvent] = $this->getQueuedEvents();
    $contribution = Contribution::get(FALSE)
      ->addWhere('invoice_id', '=', 'civi-mock-ref-1')
      ->execute()
      ->single();
    $this->assertEquals('success', $authorisationEvent['status']);
    $this->assertEquals("OK. Created new contribution {$contribution['id']}, invoice_id civi-mock-ref-1, trxn_id TQ9J3F3J7G9WHD82.", $authorisationEvent['message']);
    $this->assertNotEmpty($authorisationEvent['processed_date']);
    $this->assertEquals('success', $ignoredEvent['status']);
    $this->assertEquals('Event ignored (normal - we do not process "CAPTURE" events)', $ignoredEvent['message']);
    $this->assertNotEmpty($ignoredEvent['processed_date']);
  }

  /**
   * Events that can't be processed yet stay in the queue, failed events get
   * status "error".
   */
  public function testScheduledJobRetriesAndErrors(): void {
    $this->setProcessorConfig($this->testProcessor['id'], ['unmatchedContributionBehaviour' => 'retry']);
    $retry = $this->sign($this->authorisation());
    $error = $this->sign($this->authorisation(['pspReference' => 'NOREFPSPREF', 'merchantReference' => '']));
    $this->postNotification($this->notificationBody($retry, $error));

    civicrm_api3('Job', 'process_paymentprocessor_webhooks', []);

    [$retryEvent, $errorEvent] = $this->getQueuedEvents();
    $this->assertEquals('new', $retryEvent['status']);
    $this->assertEquals('Cannot find contribution with invoice_id=civi-mock-ref-1', $retryEvent['message']);
    $this->assertEmpty($retryEvent['processed_date']);
    $this->assertEquals('error', $errorEvent['status']);
    $this->assertEquals('No merchantReference found in webhook event payload', $errorEvent['message']);
    $this->assertNotEmpty($errorEvent['processed_date']);
  }

}
