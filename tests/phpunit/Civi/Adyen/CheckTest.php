<?php

namespace Civi\Adyen;

use Civi\Adyen\Test\AdyenTestCase;

/**
 * Status checks (hook_civicrm_check).
 *
 * @group headless
 */
class CheckTest extends AdyenTestCase {

  public function testCheck(): void {
    $messages = [];
    adyen_civicrm_check($messages);
    $names = array_map(fn($message) => $message->getName(), $messages);
    $this->assertEquals(['checkExtensionFirewalladyen_recommended'], $names);
  }

}
