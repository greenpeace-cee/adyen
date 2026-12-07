<?php

namespace Civi\Adyen\Test;

/**
 * Stream wrapper that serves a fixed request body as php://input.
 *
 * While run() executes the callback, the php:// wrapper is replaced: opening
 * any php:// stream other than php://input fails.
 */
class PhpInputStream {

  /**
   * @var resource|null
   */
  public $context;

  private static string $body = '';

  private int $position = 0;

  /**
   * Run $callback with $body as the content of php://input.
   *
   * @return mixed
   *   The callback's return value
   */
  public static function run(string $body, callable $callback) {
    self::$body = $body;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', self::class);
    try {
      return $callback();
    }
    finally {
      stream_wrapper_restore('php');
    }
  }

  public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
    return $path === 'php://input';
  }

  public function stream_read(int $count) {
    $chunk = (string) substr(self::$body, $this->position, $count);
    $this->position += strlen($chunk);
    return $chunk;
  }

  public function stream_eof(): bool {
    return $this->position >= strlen(self::$body);
  }

  public function stream_stat(): array {
    return ['size' => strlen(self::$body)];
  }

}
