<?php

namespace Civi\Adyen;

/**
 * Checks the HMAC signature of Adyen notification items.
 */
class NotificationSignature {

  /**
   * Whether one of $hmacKeys signed $item. More than one key is configured
   * while a key is rotated. Keys that aren't hex are skipped: the library
   * would throw an exception with the key in its message.
   *
   * @param array $item
   * @param mixed $hmacKeys
   *   Array of keys from the configuration.
   */
  public static function isValid(array $item, $hmacKeys): bool {
    if (!is_array($hmacKeys)) {
      \Civi::log()->warning('[adyen] Ignoring HMAC keys: not a list');
      return FALSE;
    }
    $signature = new \Adyen\Util\HmacSignature();
    foreach ($hmacKeys as $index => $hmacKey) {
      if (!is_string($hmacKey) || !ctype_xdigit($hmacKey)) {
        \Civi::log()->warning("[adyen] Ignoring HMAC key #{$index}: not a hexadecimal string");
        continue;
      }
      if ($signature->isValidNotificationHMAC($hmacKey, $item)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
