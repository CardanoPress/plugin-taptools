<?php

/**
 * @package ThemePlate
 * @since   0.1.0
 */

namespace PBWebDev\CardanoPress\TapTools;

use CardanoPress\Dependencies\GuzzleHttp\Client as BaseClient;
use CardanoPress\Dependencies\GuzzleHttp\Exception\ConnectException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\GuzzleException;
use CardanoPress\Dependencies\GuzzleHttp\Exception\RequestException;
use CardanoPress\Dependencies\GuzzleHttp\HandlerStack;
use CardanoPress\Dependencies\GuzzleHttp\Middleware;
use CardanoPress\Dependencies\Psr\Http\Message\RequestInterface;
use CardanoPress\Dependencies\Psr\Http\Message\ResponseInterface;
use CardanoPress\Traits\Loggable;
use Closure;
use DateTime;
use Exception;
use JsonException;
use Throwable;

class Client
{
    use Loggable;

    private BaseClient $client;

    public const RETRY_CODES = [429, 503];
    public const MAX_RETRIES = 3;
    private const MAX_DELAY = 3000;
    public const ENDPOINT = 'https://openapi.taptools.io/api/v1/';

    /**
     * Create a new Client instance
     */
    public function __construct(string $api_key, ?HandlerStack $handler = null)
    {
        $this->client = new BaseClient([
            'base_uri' => self::ENDPOINT,
            'timeout' => 10,
            'connect_timeout' => 10,
            'handler' => null === $handler ? $this->createHandlerStack() : $handler,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'x-api-key' => $api_key,
            ],
        ]);
    }

    private function createHandlerStack(): HandlerStack
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::retry($this->retryDecider(), $this->retryDelay()));

        return $stack;
    }

    private function retryDecider(): Closure
    {
        return static function (
            int $retries,
            RequestInterface $request,
            ?ResponseInterface $response = null,
            ?Throwable $exception = null
        ): bool {
            if ($retries >= self::MAX_RETRIES) {
                return false;
            }

            if ($exception instanceof ConnectException) {
                return true;
            }

            return null !== $response && in_array($response->getStatusCode(), self::RETRY_CODES, true);
        };
    }

    private function retryDelay(): Closure
    {
        return static function (int $numberOfRetries, ?ResponseInterface $response = null): int {
            if (null === $response || ! $response->hasHeader('Retry-After')) {
                return (int) min(1000 * 2 ** ($numberOfRetries - 1), self::MAX_DELAY);
            }

            $retryAfter = $response->getHeaderLine('Retry-After');

            if (! is_numeric($retryAfter)) {
                try {
                    $retryAfter = (new DateTime($retryAfter))->getTimestamp() - time();
                } catch (Exception $e) {
                    $retryAfter = 0;
                }
            }

            return (int) max(0, min((int) $retryAfter * 1000, self::MAX_DELAY));
        };
    }

    /**
     * Make a request to the API endpoint
     *
     * @param  string  $method
     * @param  string  $endpoint
     * @param  array   $options
     *
     * @return array
     */
    public function request(string $method, string $endpoint, array $options = []): array
    {
        $value = [
            'status_code' => 500,
            'data' => [],
        ];

        try {
            try {
                $response = $this->client->request($method, $endpoint, $options);

                $value['status_code'] = $response->getStatusCode();
                $value['data'] = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);

                if (isset($value['data']['status_code'], $value['data']['error'], $value['data']['message'])) {
                    $value['status_code'] = $value['data']['status_code'];

                    $value['error'] = $value['data'];
                    $value['data']  = [];
                }
            } catch (RequestException $error) {
                $response = $error->getResponse();

                if (null !== $response) {
                    $value['status_code'] = $response->getStatusCode();

                    try {
                        $value['error'] = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException $e) {
                        $value['error'] = $e->getMessage();
                    }
                }

                if (empty($value['error'])) {
                    $value['error'] = $error->getMessage();
                }
            } catch (GuzzleException $e) {
                $value['error'] = $e->getMessage();
            } catch (JsonException $e) {
                $value['error'] = $e->getMessage();
            }
        } catch (Throwable $e) {
            // A programming error is logged instead of breaking the page that asked for the data.
            $this->log(sprintf(
                '%s %s failed with %s: %s in %s:%d',
                $method,
                $endpoint,
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ), 'error');

            $value = [
                'status_code' => 500,
                'data' => [],
            ];
        }

        return $value;
    }
}
