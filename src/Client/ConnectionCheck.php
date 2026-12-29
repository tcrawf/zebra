<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Client;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use Tcrawf\Zebra\User\UserApiService;

final class ConnectionCheck implements ConnectionCheckInterface
{
    /** @var callable|null */
    private $handler;

    /**
     * @param callable|null $handler Sends the requests, defaults to the handler of Guzzle
     */
    public function __construct(?callable $handler = null)
    {
        $this->handler = $handler;
    }

    public function check(string $baseUri, string $token): void
    {
        try {
            (new UserApiService(HttpClientFactory::create($baseUri, $this->handler, $token)))->fetchAll();
        } catch (ZebraApiException $e) {
            throw new \RuntimeException($this->describe($e->getPrevious()), 0, $e);
        }
    }

    private function describe(?\Throwable $reason): string
    {
        if ($reason instanceof BadResponseException) {
            $status = $reason->getResponse()->getStatusCode();

            return match (true) {
                $status === 401, $status === 403 => sprintf('Zebra rejected the token (HTTP %d).', $status),
                $status === 404 => 'There is no Zebra API at this URL (HTTP 404).',
                default => sprintf('Zebra answered with an error (HTTP %d).', $status),
            };
        }
        if ($reason instanceof ConnectException) {
            return 'The server cannot be reached. Check the URL and your network connection (VPN).';
        }

        return 'The answer did not come from the Zebra API. Check the URL.';
    }
}
