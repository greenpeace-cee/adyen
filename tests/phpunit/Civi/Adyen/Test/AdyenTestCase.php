<?php

namespace Civi\Adyen\Test;

use Civi\Test\CiviEnvBuilder;
use Civi\Test\HeadlessInterface;
use Civi\Test\TransactionalInterface;

/**
 * Base class for headless adyen tests.
 *
 * Creates an Adyen payment processor in test and live mode. Requests to the
 * Adyen API go to a FakeAdyenHttpClient (see fakeAdyenApi()).
 *
 * @group headless
 */
abstract class AdyenTestCase extends \PHPUnit\Framework\TestCase implements HeadlessInterface, TransactionalInterface {

  /**
   * HMAC keys of the test-mode processor. Adyen lists more than one key while
   * a key is being rotated.
   */
  public const HMAC_KEY = '44782DEF547AAA06C910C43932B1EB0C71FC68D9D0C057550C48EC2ACF6BA056';
  public const OTHER_HMAC_KEY = '00112233445566778899AABBCCDDEEFF00112233445566778899AABBCCDDEEFF';

  public const TEST_MERCHANT_ACCOUNT = 'TestMerchantAccount';
  public const LIVE_MERCHANT_ACCOUNT = 'LiveMerchantAccount';

  protected array $testProcessor;

  protected array $liveProcessor;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->install('mjwshared')
      ->installMe(__DIR__)
      ->callback(fn() => \CRM_Core_BAO_ConfigSetting::enableComponent('CiviCampaign'), 'CiviCampaign')
      ->callback([self::class, 'createContributionInformationFields'], 'contribution_information')
      ->apply();
  }

  /**
   * Settlement reports update these custom fields, which the extension
   * expects to exist but doesn't create.
   */
  public static function createContributionInformationFields(): void {
    civicrm_api3('CustomGroup', 'create', [
      'title' => 'Contribution Information',
      'name' => 'contribution_information',
      'extends' => 'Contribution',
    ]);
    foreach (['cancellation_costs' => 'Cancellation Costs', 'refund_amount' => 'Refund Amount'] as $name => $label) {
      civicrm_api3('CustomField', 'create', [
        'custom_group_id' => 'contribution_information',
        'label' => $label,
        'name' => $name,
        'data_type' => 'Money',
        'html_type' => 'Text',
      ]);
    }
  }

  public function setUp(): void {
    parent::setUp();
    \Civi\Payment\System::singleton()->flushProcessors();
    \Civi\Adyen\Notification\Report::$userAgent = NULL;

    $processors = \Civi\Api4\PaymentProcessor::save(FALSE)
      ->setDefaults([
        'payment_processor_type_id:name' => 'Adyen',
        'name' => 'Adyen',
        'class_name' => 'Payment_Adyen',
        'billing_mode' => 1,
        'is_active' => 1,
        'is_recur' => 1,
        'payment_type' => 1,
        'payment_instrument_id:name' => 'Credit Card',
        'domain_id' => 1,
      ])
      ->setRecords([
        [
          'is_test' => 1,
          'user_name' => self::TEST_MERCHANT_ACCOUNT,
          'password' => 'test_api_key',
          'signature' => json_encode([
            'clientKey' => 'test_CLIENTKEY',
            'hmacKeys' => [self::OTHER_HMAC_KEY, self::HMAC_KEY],
          ]),
        ],
        [
          'is_test' => 0,
          'user_name' => self::LIVE_MERCHANT_ACCOUNT,
          'password' => 'live_api_key',
          'signature' => json_encode([
            'clientKey' => 'live_CLIENTKEY',
            'urlPrefix' => '1797a841fbb37ca7-AdyenDemo',
            'hmacKeys' => [self::OTHER_HMAC_KEY],
          ]),
        ],
      ])
      ->execute()
      ->indexBy('is_test');
    $this->testProcessor = $this->getProcessor($processors[1]['id']);
    $this->liveProcessor = $this->getProcessor($processors[0]['id']);
  }

  protected function getProcessor(int $id): array {
    return \Civi\Api4\PaymentProcessor::get(FALSE)
      ->addWhere('id', '=', $id)
      ->addWhere('is_test', 'IN', [0, 1])
      ->execute()
      ->single();
  }

  /**
   * Merges $config into the JSON configuration of a processor.
   */
  protected function setProcessorConfig(int $processorId, array $config): void {
    $processor = $this->getProcessor($processorId);
    \Civi\Api4\PaymentProcessor::update(FALSE)
      ->addWhere('id', '=', $processorId)
      ->addValue('signature', json_encode($config + json_decode($processor['signature'], TRUE)))
      ->execute();
    \Civi\Payment\System::singleton()->flushProcessors();
  }

  /**
   * Routes the Adyen API requests of a processor to a fake HTTP client.
   */
  protected function fakeAdyenApi(?int $processorId = NULL): FakeAdyenHttpClient {
    /** @var \CRM_Core_Payment_Adyen $processor */
    $processor = \Civi\Payment\System::singleton()->getById($processorId ?? $this->testProcessor['id']);
    $fake = new FakeAdyenHttpClient();
    $processor->client->setHttpClient($fake);
    return $fake;
  }

  /**
   * Adds the HMAC signature Adyen calculates for a notification item.
   */
  protected function sign(array $item, string $hmacKey = self::HMAC_KEY): array {
    $data = implode(':', [
      $item['pspReference'] ?? '',
      $item['originalReference'] ?? '',
      $item['merchantAccountCode'] ?? '',
      $item['merchantReference'] ?? '',
      $item['amount']['value'] ?? '',
      $item['amount']['currency'] ?? '',
      $item['eventCode'] ?? '',
      $item['success'] ?? '',
    ]);
    $item['additionalData']['hmacSignature'] = base64_encode(hash_hmac('sha256', $data, pack('H*', $hmacKey), TRUE));
    return $item;
  }

  /**
   * The request body of an Adyen notification with the given items.
   */
  protected function notificationBody(array ...$items): string {
    return json_encode([
      'live' => 'false',
      'notificationItems' => array_map(fn($item) => ['NotificationRequestItem' => $item], $items),
    ]);
  }

  protected function loadFixture(string $filename): array {
    $data = json_decode(file_get_contents(__DIR__ . '/../../../fixtures/' . $filename), TRUE);
    if (!$data) {
      throw new \InvalidArgumentException("Failed to load fixture '$filename'");
    }
    return $data;
  }

  /**
   * Runs a page callback with $body as the request body.
   *
   * PHPUnit writes to stderr (phpunit.xml), so pages can still set the
   * response code and headers.
   *
   * @return array
   *   The HTTP response code and the output
   */
  protected function runPage(string $body, callable $callback): array {
    $this->assertFalse(headers_sent($file, $line), "Output started at $file:$line, so pages can't set headers");
    http_response_code(200);
    ob_start();
    try {
      PhpInputStream::run($body, $callback);
      $this->fail('The page should end with civiExit()');
    }
    catch (\CRM_Core_Exception_PrematureExitException $e) {
      // expected
    }
    finally {
      $output = ob_get_clean();
      $status = http_response_code();
      http_response_code(200);
    }
    return [$status, $output];
  }

}
