<?php

namespace Civi\Adyen\Test;

/**
 * Replaces the HTTP client of the Adyen library: records requests and returns
 * queued responses.
 *
 * Implements the interface methods of all library versions, so tests don't
 * depend on how the library builds its requests.
 */
class FakeAdyenHttpClient implements \Adyen\HttpClient\ClientInterface {

  /**
   * @var array
   *   Requests as ['method' => ..., 'url' => ..., 'body' => ..., 'apiKey' => ...], plus 'options' when the
   *   library passed request options (e.g. an idempotency key)
   */
  public array $requests = [];

  private array $responses = [];

  /**
   * Queues a response: a decoded JSON body, or an exception to throw.
   *
   * @param array|\Throwable $response
   */
  public function addResponse($response): self {
    $this->responses[] = $response;
    return $this;
  }

  public function requestJson(\Adyen\Service $service, $requestUrl, $params, $requestOptions = NULL) {
    return $this->respond($service, 'post', $requestUrl, $params, $requestOptions);
  }

  public function requestPost(\Adyen\Service $service, $requestUrl, $params) {
    return $this->respond($service, 'post', $requestUrl, $params);
  }

  public function requestHttp(\Adyen\Service $service, $requestUrl, $params, $method, $requestOptions = NULL) {
    return $this->respond($service, $method, $requestUrl, $params, $requestOptions);
  }

  private function respond(\Adyen\Service $service, string $method, string $url, $params, ?array $options = NULL) {
    $request = [
      'method' => $method,
      'url' => $url,
      'body' => $params,
      'apiKey' => $service->getClient()->getConfig()->getXApiKey(),
    ];
    if ($options) {
      $request['options'] = $options;
    }
    $this->requests[] = $request;
    if (!$this->responses) {
      throw new \RuntimeException("Unexpected Adyen request: $method $url");
    }
    $response = array_shift($this->responses);
    if ($response instanceof \Throwable) {
      throw $response;
    }
    return $response;
  }

}
