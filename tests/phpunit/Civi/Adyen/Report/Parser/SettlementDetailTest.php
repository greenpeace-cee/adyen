<?php

namespace Civi\Adyen\Report\Parser;

use Civi\Adyen\Test\AdyenTestCase;
use Civi\Api4\AdyenNotification;
use Civi\Api4\AdyenReportLine;

/**
 * Test parsing of SettlementDetail reports
 *
 * @group headless
 */
class SettlementDetailTest extends AdyenTestCase {

  const FIXTURE_PATH = __DIR__ . '/../../../../fixtures';

  private $report;

  public function setUp(): void {
    parent::setUp();
    $this->report = AdyenNotification::create()
      ->addValue('event_code_id', 1)
      ->addValue('event_date', '2020-01-23')
      ->addValue('psp_reference', 'settlement_detail_report_batch_89.csv')
      ->addValue('merchant_account', 'SampleMerchantAccount')
      ->addValue('notification', [])
      ->execute()
      ->first();
  }

  public function testParser(): void {
    $csv = file_get_contents(self::FIXTURE_PATH . '/settlement_detail_report_batch_89.csv');
    $settlementDetailParser = new SettlementDetail($csv);
    $settlementDetailParser->setNotificationId($this->report['id']);
    $this->assertEquals(5, $settlementDetailParser->count());
    $settlementDetailParser->store();

    $adyenReportLines = AdyenReportLine::get()
      ->addWhere('adyen_notification_id', '=', $this->report['id'])
      ->addWhere('status_id', '=', 1)
      ->addOrderBy('line_date', 'ASC')
      ->addOrderBy('line_number', 'ASC')
      ->execute();

    $this->assertEquals(5, $adyenReportLines->count());
    $this->assertEquals('2020-01-21 07:11:17', $adyenReportLines->itemAt(1)['line_date']);
    $this->assertEquals(3, $adyenReportLines->itemAt(1)['line_number']);
    $this->assertEquals('2020-01-21 08:11:17', $adyenReportLines->itemAt(2)['line_date']);
    $this->assertEquals(2, $adyenReportLines->itemAt(2)['line_number']);
  }


  /**
   * Columns are matched by name: reports may have extra columns, in any
   * order. Only the known columns are stored.
   */
  public function testColumnsByName(): void {
    $csv = file_get_contents(self::FIXTURE_PATH . '/settlement_detail_report_batch_89.csv');
    $lines = array_map(fn($line) => str_getcsv($line, ',', '"', '\\'), explode("\n", trim($csv)));
    $reordered = [];
    foreach ($lines as $i => $fields) {
      $fields = array_reverse($fields);
      $fields[] = $i === 0 ? 'Shopper Reference' : "shopper-$i";
      $reordered[] = implode(',', $fields);
    }

    $expected = new SettlementDetail($csv);
    $expected->setNotificationId($this->report['id']);
    $expected->store();
    $expectedContent = AdyenReportLine::get(FALSE)
      ->addWhere('adyen_notification_id', '=', $this->report['id'])
      ->addOrderBy('line_number')
      ->execute()
      ->column('content');
    AdyenReportLine::delete(FALSE)->addWhere('adyen_notification_id', '=', $this->report['id'])->execute();

    $parser = new SettlementDetail(implode("\n", $reordered));
    $parser->setNotificationId($this->report['id']);
    $parser->store();

    $content = AdyenReportLine::get(FALSE)
      ->addWhere('adyen_notification_id', '=', $this->report['id'])
      ->addOrderBy('line_number')
      ->execute()
      ->column('content');
    $this->assertCount(5, $content);
    $this->assertSame($expectedContent, $content);
  }

  public function testMissingColumns(): void {
    $csv = file_get_contents(self::FIXTURE_PATH . '/settlement_detail_report_batch_89.csv');
    $csv = str_replace(['Batch Number,', 'TimeZone,'], '', strtok($csv, "\n")) . "\n";
    $this->expectExceptionMessage('Missing columns in settlement detail report: TimeZone, Batch Number');
    new SettlementDetail($csv);
  }

}
