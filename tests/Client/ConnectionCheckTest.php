<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Tests\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tcrawf\Zebra\Client\ConnectionCheck;

class ConnectionCheckTest extends TestCase
{
    public function testGivenSettingsAreUsed(): void
    {
        $handler = new MockHandler([new Response(200, [], '{"success":true,"data":{"list":[]}}')]);

        (new ConnectionCheck($handler))->check('https://zebra.example.com', 'new-token');

        $request = $handler->getLastRequest();
        $this->assertNotNull($request);
        $this->assertSame('zebra.example.com', $request->getUri()->getHost());
        $this->assertSame('Bearer new-token', $request->getHeaderLine('Authorization'));
    }

    #[DataProvider('failures')]
    public function testFailureIsExplained(Response|ConnectException $answer, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new ConnectionCheck(new MockHandler([$answer])))->check('https://zebra.example.com', 'token');
    }

    /**
     * @return iterable<string, array{Response|ConnectException, string}>
     */
    public static function failures(): iterable
    {
        yield 'token' => [new Response(401), 'rejected the token'];
        yield 'other page' => [new Response(404), 'no Zebra API at this URL'];
        yield 'server error' => [new Response(500), 'HTTP 500'];
        yield 'login page' => [new Response(200, [], '<html>'), 'did not come from the Zebra API'];
        yield 'offline' => [new ConnectException('x', new Request('GET', 'https://x')), 'cannot be reached'];
    }
}
