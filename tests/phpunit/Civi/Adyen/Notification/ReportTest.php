<?php

namespace Civi\Adyen\Notification;

use Civi\Adyen\Test\AdyenTestCase;
use Civi\Api4\AdyenNotification;
use Civi\Api4\AdyenReportLine;
use Civi\Api4\Contribution;

/**
 * REPORT_AVAILABLE notifications sent to civicrm/adyen/notification, and
 * their processing by AdyenNotification.processPending.
 *
 * @group headless
 */
class ReportTest extends AdyenTestCase {
  use \Civi\Test\GuzzleTestTrait;

  private const REPORT_URL = 'https://ca-test.adyen.com/reports/download/MerchantAccount/TestMerchantAccount/';

  private int $contactId;

  public function setUp(): void {
    parent::setUp();
    \Civi::settings()->set('adyen_merchant_config', [
      self::TEST_MERCHANT_ACCOUNT => [
        'reportUserName' => 'report@Company.TestMerchantAccount',
        'reportUserPassword' => 'secret',
        'hmacKeys' => [self::OTHER_HMAC_KEY, self::HMAC_KEY],
      ],
    ]);
    $this->contactId = \Civi\Api4\Contact::create(FALSE)
      ->addValue('first_name', 'Ivan')
      ->execute()->single()['id'];
  }

  private function reportItem(string $reportName, string $eventDate = '2020-01-23T16:36:59+01:00'): array {
    return $this->sign([
      'amount' => ['currency' => 'EUR', 'value' => 0],
      'eventCode' => 'REPORT_AVAILABLE',
      'eventDate' => $eventDate,
      'merchantAccountCode' => self::TEST_MERCHANT_ACCOUNT,
      'merchantReference' => '',
      'pspReference' => $reportName,
      'reason' => self::REPORT_URL . $reportName,
      'success' => 'true',
    ]);
  }

  /**
   * POSTs a notification to civicrm/adyen/notification.
   */
  private function postNotification(array ...$items): array {
    return $this->runPage($this->notificationBody(...$items), function () {
      (new \CRM_Adyen_Page_Notification())->run();
    });
  }

  private function getNotifications(): array {
    return (array) AdyenNotification::get(FALSE)
      ->addSelect('*', 'event_code_id:name', 'status_id:name')
      ->addOrderBy('id')
      ->execute();
  }

  /**
   * A settlement detail report as CSV.
   */
  private function settlementReport(array ...$lines): string {
    $columns = [
      'Company Account' => 'Company',
      'Merchant Account' => self::TEST_MERCHANT_ACCOUNT,
      'Psp Reference' => '881579590624038B',
      'Merchant Reference' => '',
      'Payment Method' => 'visa',
      'Creation Date' => '2020-01-21 08:11:17',
      'TimeZone' => 'UTC',
      'Type' => 'Settled',
      'Modification Reference' => '881579590624038B',
      'Gross Currency' => 'EUR',
      'Gross Debit (GC)' => '',
      'Gross Credit (GC)' => '',
      'Exchange Rate' => '1',
      'Net Currency' => 'EUR',
      'Net Debit (NC)' => '',
      'Net Credit (NC)' => '',
      'Commission (NC)' => '',
      'Markup (NC)' => '',
      'Scheme Fees (NC)' => '',
      'Interchange (NC)' => '',
      'Payment Method Variant' => 'visa',
      'Modification Merchant Reference' => '',
      'Batch Number' => '1',
      'Reserved4' => '',
      'Reserved5' => '',
      'Reserved6' => '',
      'Reserved7' => '',
      'Reserved8' => '',
      'Reserved9' => '',
      'Reserved10' => '',
    ];
    $csv = implode(',', array_keys($columns)) . "\n";
    foreach ($lines as $line) {
      $csv .= implode(',', array_replace($columns, $line)) . "\n";
    }
    return $csv;
  }

  /**
   * Serves $reports as the responses to report downloads, and records the
   * requests for getRequestUrls() and getRequestHeaders().
   */
  private function mockReportDownloads(string ...$reports): void {
    $this->createMockHandler($reports);
    $this->container = [];
    $handler = \GuzzleHttp\HandlerStack::create($this->getMockHandler());
    $handler->push(\GuzzleHttp\Middleware::history($this->container));
    Report::setHttpHandler($handler);
  }

  /**
   * Redirects to plain HTTP aren't followed.
   */
  public function testRejectsHttpRedirect(): void {
    $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv'));
    $this->container = [];
    $handler = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
      new \GuzzleHttp\Psr7\Response(302, ['Location' => 'http://ca-test.adyen.com/settlement_detail_report_batch_12.csv']),
      new \GuzzleHttp\Psr7\Response(200, [], $this->settlementReport()),
    ]));
    $handler->push(\GuzzleHttp\Middleware::history($this->container));
    Report::setHttpHandler($handler);

    $message = NULL;
    try {
      AdyenNotification::processPending(FALSE)->execute();
    }
    catch (\Exception $e) {
      $message = $e->getMessage();
    }

    $this->assertStringContainsString('does not use one of the allowed redirect protocols', (string) $message);
    $this->assertCount(1, $this->getRequestUrls());
    $this->assertEquals('pending', $this->getNotifications()[0]['status_id:name']);
  }

  private function createContribution(array $values): int {
    return Contribution::create(FALSE)
      ->setValues($values + [
        'contact_id' => $this->contactId,
        'financial_type_id:name' => 'Donation',
        'contribution_status_id:name' => 'Completed',
      ])
      ->execute()->single()['id'];
  }

  private function getContribution(int $id): array {
    return Contribution::get(FALSE)
      ->addSelect('total_amount', 'fee_amount', 'contribution_status_id:name', 'cancel_date', 'cancel_reason', 'contribution_information.refund_amount', 'contribution_information.cancellation_costs')
      ->addWhere('id', '=', $id)
      ->execute()->single();
  }

  /**
   * Signed report notifications are stored as pending. Settlement detail
   * reports get their batch number as processing order. Other event codes
   * are ignored.
   */
  public function testStoresReportNotifications(): void {
    $settlement = $this->reportItem('settlement_detail_report_batch_12.csv');
    $other = $this->reportItem('payments_accounting_report_2020_01_23.csv', '2020-01-24T01:00:00+01:00');
    $authorisation = $this->sign(['eventCode' => 'AUTHORISATION', 'pspReference' => 'PSPREF', 'merchantAccountCode' => self::TEST_MERCHANT_ACCOUNT]);

    [$status, $output] = $this->postNotification($settlement, $other, $authorisation);

    $this->assertEquals(200, $status);
    $this->assertEquals('[accepted]', $output);
    $notifications = $this->getNotifications();
    $this->assertCount(2, $notifications);
    foreach ([[$settlement, 12, '2020-01-23 16:36:59'], [$other, NULL, '2020-01-24 01:00:00']] as $i => [$item, $processingOrder, $eventDate]) {
      $this->assertEquals('report_available', $notifications[$i]['event_code_id:name']);
      $this->assertEquals('pending', $notifications[$i]['status_id:name']);
      $this->assertEquals($eventDate, $notifications[$i]['event_date']);
      $this->assertEquals($item['pspReference'], $notifications[$i]['psp_reference']);
      $this->assertEquals(self::TEST_MERCHANT_ACCOUNT, $notifications[$i]['merchant_account']);
      $this->assertEquals($processingOrder, $notifications[$i]['processing_order']);
      $this->assertEquals($item, $notifications[$i]['notification']);
    }
  }

  /**
   * A configured key that isn't hex is skipped; the other keys still work.
   */
  public function testSkipsInvalidHmacKeys(): void {
    \Civi::settings()->set('adyen_merchant_config', [
      self::TEST_MERCHANT_ACCOUNT => ['hmacKeys' => ['not a hex key', self::HMAC_KEY]],
    ]);

    [$status] = $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv'));

    $this->assertEquals(200, $status);
    $this->assertCount(1, $this->getNotifications());
  }

  public static function dataInvalidReportNotifications(): array {
    return [
      'tampered' => ['tampered', 'Invalid notification: HMAC verification failed'],
      'unsigned' => ['unsigned', 'Invalid notification: no HMAC signature provided'],
      'unknown merchant account' => ['unknown merchant account', "No configuration found for merchant account 'OtherMerchantAccount'"],
      'no notification items' => ['no items', 'Invalid notification payload: notificationItems is empty'],
    ];
  }

  /**
   * An invalid notification stops the request before anything is stored.
   *
   * @dataProvider dataInvalidReportNotifications
   */
  public function testRejectsInvalidReportNotifications(string $case, string $error): void {
    $valid = $this->reportItem('settlement_detail_report_batch_12.csv');
    $invalid = $this->reportItem('settlement_detail_report_batch_13.csv');
    switch ($case) {
      case 'tampered':
        $invalid['merchantReference'] = 'changed';
        break;

      case 'unsigned':
        unset($invalid['additionalData']);
        break;

      case 'unknown merchant account':
        $invalid['merchantAccountCode'] = 'OtherMerchantAccount';
        break;
    }
    $body = $case === 'no items' ? json_encode(['live' => 'false']) : $this->notificationBody($valid, $invalid);

    $message = NULL;
    try {
      $this->runPage($body, function () {
        (new \CRM_Adyen_Page_Notification())->run();
      });
    }
    catch (\Exception $e) {
      $message = $e->getMessage();
    }
    $this->assertEquals($error, $message);
    $this->assertCount(0, $this->getNotifications());
  }

  /**
   * A settlement detail report is downloaded, stored line by line, and the
   * lines update the matching contributions. Lines without a matching
   * contribution stay pending and are processed in a later run.
   */
  public function testProcessesSettlementReport(): void {
    $byInvoiceId = $this->createContribution(['total_amount' => 45, 'invoice_id' => 'INV-A']);
    $byTrxnId = $this->createContribution(['total_amount' => 20, 'trxn_id' => 'REF-B']);
    $report = $this->settlementReport(
      [
        'Merchant Reference' => 'INV-A',
        'Gross Credit (GC)' => '50.00',
        'Net Credit (NC)' => '48.65',
        'Commission (NC)' => '1.00',
        'Markup (NC)' => '0.10',
        'Scheme Fees (NC)' => '0.05',
        'Interchange (NC)' => '0.20',
      ],
      [
        'Merchant Reference' => 'REF-B',
        'Type' => 'Refunded',
        'Creation Date' => '2020-01-21 09:00:00',
        'Gross Debit (GC)' => '20.00',
        'Net Debit (NC)' => '20.50',
        'Commission (NC)' => '0.50',
      ],
      ['Type' => 'Fee', 'Creation Date' => '2020-01-21 10:00:00', 'Net Debit (NC)' => '0.12'],
      ['Merchant Reference' => 'INV-C', 'Creation Date' => '2020-01-21 11:00:00', 'Gross Credit (GC)' => '10.00', 'Commission (NC)' => '0.30'],
    );
    $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv'));
    $this->mockReportDownloads($report, $report);

    // The deprecated API3 alias still works.
    set_error_handler(fn() => TRUE, E_USER_DEPRECATED);
    try {
      $result = civicrm_api3('AdyenNotification', 'process_pending', []);
    }
    finally {
      restore_error_handler();
    }

    $this->assertEquals([self::REPORT_URL . 'settlement_detail_report_batch_12.csv'], $this->getRequestUrls());
    $headers = $this->getRequestHeaders()[0];
    $this->assertEquals(['Basic ' . base64_encode('report@Company.TestMerchantAccount:secret')], $headers['Authorization']);
    $this->assertEquals(['text/csv'], $headers['Accept']);
    $this->assertMatchesRegularExpression('#^CiviCRM/\S+ \(adyen/\S+\)$#', $headers['User-Agent'][0]);
    $this->assertCount(1, $result['values']);
    $this->assertEquals('pending', $this->getNotifications()[0]['status_id:name']);
    $lines = (array) AdyenReportLine::get(FALSE)
      ->addSelect('line_number', 'line_date', 'status_id:name', 'content')
      ->addOrderBy('line_number')
      ->execute();
    $this->assertEquals([1, 2, 3, 4], array_column($lines, 'line_number'));
    $this->assertEquals(['2020-01-21 08:11:17', '2020-01-21 09:00:00', '2020-01-21 10:00:00', '2020-01-21 11:00:00'], array_column($lines, 'line_date'));
    $this->assertEquals(['completed', 'completed', 'completed', 'pending'], array_column($lines, 'status_id:name'));
    $this->assertEquals('INV-A', $lines[0]['content']['Merchant Reference']);

    $this->assertEquals([
      'total_amount' => 50.0,
      'fee_amount' => 1.35,
      'contribution_status_id:name' => 'Completed',
      'cancel_date' => NULL,
      'cancel_reason' => NULL,
      'contribution_information.refund_amount' => NULL,
      'contribution_information.cancellation_costs' => NULL,
    ], array_diff_key($this->getContribution($byInvoiceId), ['id' => 1]));
    $this->assertEquals([
      'total_amount' => 20.0,
      'fee_amount' => 0.5,
      'contribution_status_id:name' => 'Refunded',
      'cancel_date' => '2020-01-23 16:36:59',
      'cancel_reason' => NULL,
      'contribution_information.refund_amount' => 20.0,
      'contribution_information.cancellation_costs' => 0.5,
    ], array_diff_key($this->getContribution($byTrxnId), ['id' => 1]));

    // The next run downloads the report again and processes the pending line.
    $late = $this->createContribution(['total_amount' => 10, 'invoice_id' => 'INV-C']);
    AdyenNotification::processPending(FALSE)->execute();

    $this->assertCount(2, $this->getRequestUrls());
    $this->assertEquals('completed', $this->getNotifications()[0]['status_id:name']);
    $this->assertEquals(4, AdyenReportLine::get(FALSE)->selectRowCount()->addWhere('status_id:name', '=', 'completed')->execute()->count());
    $this->assertEquals(0.3, $this->getContribution($late)['fee_amount']);
    $this->assertEquals(1.35, $this->getContribution($byInvoiceId)['fee_amount']);
  }

  /**
   * A line whose status change core doesn't allow stays pending and doesn't
   * stop the other lines.
   */
  public function testRejectedStatusChange(): void {
    $failed = $this->createContribution(['total_amount' => 10, 'invoice_id' => 'INV-FAILED', 'contribution_status_id:name' => 'Failed']);
    $completed = $this->createContribution(['total_amount' => 20, 'invoice_id' => 'INV-OK', 'contribution_status_id:name' => 'Pending']);
    $report = $this->settlementReport(
      ['Merchant Reference' => 'INV-FAILED', 'Gross Credit (GC)' => '10.00', 'Commission (NC)' => '0.30'],
      ['Merchant Reference' => 'INV-OK', 'Creation Date' => '2020-01-21 09:00:00', 'Gross Credit (GC)' => '20.00', 'Commission (NC)' => '0.40'],
    );
    $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv'));
    $this->mockReportDownloads($report);

    AdyenNotification::processPending(FALSE)->execute();

    $this->assertEquals('pending', $this->getNotifications()[0]['status_id:name']);
    $lines = (array) AdyenReportLine::get(FALSE)
      ->addSelect('line_number', 'status_id:name')
      ->addOrderBy('line_number')
      ->execute();
    $this->assertEquals(['pending', 'completed'], array_column($lines, 'status_id:name'));
    $this->assertEquals('Failed', $this->getContribution($failed)['contribution_status_id:name']);
    $this->assertEmpty($this->getContribution($failed)['fee_amount']);
    $this->assertEquals('Completed', $this->getContribution($completed)['contribution_status_id:name']);
    $this->assertEquals(0.4, $this->getContribution($completed)['fee_amount']);
  }

  /**
   * Fees are reported in the net (settlement) currency and stored in the
   * gross currency.
   */
  public function testFeeExchangeRate(): void {
    $id = $this->createContribution(['total_amount' => 10, 'currency' => 'USD', 'invoice_id' => 'INV-USD']);
    $report = $this->settlementReport([
      'Merchant Reference' => 'INV-USD',
      'Gross Currency' => 'USD',
      'Gross Credit (GC)' => '10.00',
      'Exchange Rate' => '1.25',
      'Commission (NC)' => '1.00',
    ]);
    $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv'));
    $this->mockReportDownloads($report);

    AdyenNotification::processPending(FALSE)->execute();

    $this->assertEquals(0.8, $this->getContribution($id)['fee_amount']);
  }

  /**
   * Reports other than settlement detail reports, and repeated notifications
   * for a report, are ignored without downloading anything.
   */
  public function testIgnoresOtherAndDuplicateReports(): void {
    $this->postNotification(
      $this->reportItem('payments_accounting_report_2020_01_23.csv'),
      $this->reportItem('settlement_detail_report_batch_12.csv'),
    );
    $this->postNotification($this->reportItem('settlement_detail_report_batch_12.csv', '2020-01-24T16:36:59+01:00'));
    $this->mockReportDownloads($this->settlementReport());

    $result = AdyenNotification::processPending(FALSE)->execute();

    $this->assertCount(3, $result);
    $this->assertEquals(['ignored', 'completed', 'ignored'], array_column($this->getNotifications(), 'status_id:name'));
    $this->assertCount(1, $this->getRequestUrls());
  }

  /**
   * Settlement detail reports are processed in batch order.
   */
  public function testProcessingOrder(): void {
    $this->postNotification(
      $this->reportItem('settlement_detail_report_batch_10.csv', '2020-01-23T16:36:59+01:00'),
      $this->reportItem('settlement_detail_report_batch_9.csv', '2020-01-24T16:36:59+01:00'),
    );
    $this->mockReportDownloads($this->settlementReport(), $this->settlementReport());

    $result = AdyenNotification::processPending(FALSE)->execute();

    $this->assertEquals(['settlement_detail_report_batch_9.csv', 'settlement_detail_report_batch_10.csv'], $result->column('psp_reference'));
    $this->assertEquals([self::REPORT_URL . 'settlement_detail_report_batch_9.csv', self::REPORT_URL . 'settlement_detail_report_batch_10.csv'], $this->getRequestUrls());
  }

  public static function dataInvalidReportUrls(): array {
    return [
      'HTTP' => ['http://ca-test.adyen.com/reports/download/settlement_detail_report_batch_12.csv'],
      'other host' => ['https://example.org/settlement_detail_report_batch_12.csv'],
      'host ending in adyen.com' => ['https://notadyen.com/settlement_detail_report_batch_12.csv'],
      'adyen.com as subdomain' => ['https://ca-test.adyen.com.example.org/settlement_detail_report_batch_12.csv'],
      'adyen.com in credentials' => ['https://ca-test.adyen.com@example.org/settlement_detail_report_batch_12.csv'],
    ];
  }

  /**
   * Reports are only downloaded over HTTPS from Adyen. The HMAC signature
   * doesn't cover the URL, so changing it doesn't invalidate a notification.
   *
   * @dataProvider dataInvalidReportUrls
   */
  public function testRejectsInvalidReportUrl(string $url): void {
    $item = $this->reportItem('settlement_detail_report_batch_12.csv');
    $item['reason'] = $url;
    $this->postNotification($item);
    $this->mockReportDownloads();

    $message = NULL;
    try {
      AdyenNotification::processPending(FALSE)->execute();
    }
    catch (\Exception $e) {
      $message = $e->getMessage();
    }
    $this->assertEquals('Report URL must be an HTTPS URL on adyen.com', $message);
    $this->assertEquals('pending', $this->getNotifications()[0]['status_id:name']);
    $this->assertCount(0, $this->getRequestUrls());
  }

}
