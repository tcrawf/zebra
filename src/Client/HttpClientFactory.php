<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Client;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Tcrawf\Zebra\EnvironmentWarning;
use Tcrawf\Zebra\Version;

final class HttpClientFactory
{
    private const array LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /**
     * @param string|null $baseUri Defaults to the environment variable ZEBRA_BASE_URI
     * @param callable|null $handler Sends the requests, defaults to the handler of Guzzle
     */
    public static function create(string|null $baseUri = null, callable|null $handler = null): ClientInterface
    {
        if ($baseUri === null) {
            $baseUri = getenv('ZEBRA_BASE_URI');
            if ($baseUri === false || $baseUri === '') {
                EnvironmentWarning::write(
                    "ZEBRA_BASE_URI environment variable is not set. API requests may fail.\n" .
                    "Please set your Zebra API base URI using: export ZEBRA_BASE_URI=your_base_uri_here\n" .
                    "Or add it to your .env file (installed zebra: ~/.config/zebra/.env): " .
                    "ZEBRA_BASE_URI=your_base_uri_here\n\n"
                );
                $baseUri = '';
            }
        }
        $token = getenv('ZEBRA_TOKEN');

        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => 'App zebra-cli(' . Version::getVersion() . ')',
        ];

        if ($token === false || $token === '') {
            EnvironmentWarning::write(
                "ZEBRA_TOKEN environment variable is not set. API requests may fail.\n" .
                "Please set your Zebra API token using: export ZEBRA_TOKEN=your_token_here\n" .
                "Or add it to your .env file (installed zebra: ~/.config/zebra/.env): " .
                "ZEBRA_TOKEN=your_token_here\n\n"
            );
        } else {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        try {
            $requestUri = Utils::uriFor($baseUri);
        } catch (\InvalidArgumentException) {
            // Commands that work offline must still run, requests are rejected below
            $requestUri = Utils::uriFor('');
        }

        // Added last, so that it also checks the target of every redirect
        $handler = HandlerStack::create($handler);
        $handler->push(self::rejectInsecureRequests($baseUri), 'require_https');

        $config = [
            'base_uri' => $requestUri,
            'handler' => $handler,
            'headers' => $headers,
            'connect_timeout' => 10,
            'timeout' => 60,
        ];

        return new Client($config);
    }

    /**
     * Stop requests that would send the API token unencrypted over the network.
     */
    private static function rejectInsecureRequests(string $baseUri): callable
    {
        return static fn(callable $next): callable => static function (
            RequestInterface $request,
            array $options
        ) use (
            $next,
            $baseUri
        ) {
            $uri = $request->getUri();
            $isAllowed = $uri->getScheme() === 'https'
                || ($uri->getScheme() === 'http' && in_array($uri->getHost(), self::LOCAL_HOSTS, true));
            if ($isAllowed) {
                return $next($request, $options);
            }

            throw new InvalidArgumentException(
                $baseUri === ''
                    ? 'ZEBRA_BASE_URI is not set. Set it to the address of the Zebra API, e.g. https://api.example.com'
                    : sprintf(
                        'The request to "%s" was not sent, because it would not be encrypted. ' .
                        'ZEBRA_BASE_URI must start with https:// (http:// is only allowed for localhost), it is "%s".',
                        $uri->withUserInfo(''),
                        $baseUri
                    )
            );
        };
    }
}
