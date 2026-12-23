<?php

declare(strict_types=1);

namespace Seadanse\Tests;

use Seadanse\Client;
use Seadanse\Http\Request;
use Seadanse\Http\Response;
use Seadanse\Http\TimeoutException;
use Seadanse\Http\Transport;

final class TransportTest extends MockTestCase
{
    public function testACustomTransportReplacesCurl(): void
    {
        $transport = self::transport(static fn (): Response => new Response(
            200,
            ['Content-Type' => ['application/json']],
            '{"success":true,"data":{"id":"user-1","scopes":[]}}',
        ));
        $client = new Client(self::API_KEY, timeout: 7, transport: $transport);
        self::assertSame('user-1', $client->getAccount()->id);
        [$request] = $transport->requests;
        self::assertSame('GET', $request->method);
        self::assertSame('https://seadanse.com/api/v1/me', $request->url);
        self::assertSame('Bearer ' . self::API_KEY, $request->headers['Authorization']);
        self::assertNull($request->body);
        self::assertSame(7.0, $request->timeout);
        self::assertStringNotContainsString(self::API_KEY, print_r($request, true) . self::dump($request));
    }

    public function testTransportFailuresAreRetriedAndTranslated(): void
    {
        $cause = new \RuntimeException('broken');
        $transport = self::transport(static fn () => throw $cause);
        $client = new Client(self::API_KEY, retryDelay: 0.001, transport: $transport);
        $error = self::rejected(fn () => $client->createGeneration(...self::JOB), 'NETWORK_ERROR');
        self::assertTrue($error->submissionUncertain);
        self::assertSame($cause, $error->getPrevious()?->getPrevious());
        self::assertCount(3, $transport->requests);
        self::assertSame($transport->requests[0]->body, $transport->requests[2]->body);
        self::assertSame($transport->requests[0]->headers, $transport->requests[2]->headers);

        $transport = self::transport(static fn () => throw new TimeoutException('late'));
        $client = new Client(self::API_KEY, maxRetries: 0, transport: $transport);
        self::rejected(fn () => $client->getAccount(), 'REQUEST_TIMEOUT');
    }

    public function testAnHttpAddressIsRefusedWhenTheApiUsesHttps(): void
    {
        $transport = self::transport(static fn (): Response => new Response(
            307,
            ['location' => 'http://127.0.0.1/video.mp4'],
            '',
        ));
        $client = new Client(self::API_KEY, maxRetries: 0, transport: $transport);
        self::rejected(
            fn () => $client->downloadFile(MockApi::RUN_ID, MockApi::FILE_ID),
            'INVALID_RESPONSE',
        );
        self::assertCount(1, $transport->requests);
    }

    public function testAProxyDoesNotSeePlainHttpTraffic(): void
    {
        $client = $this->client();
        $saved = getenv('http_proxy');
        putenv("http_proxy={$this->mock->externalUrl}");
        try {
            $client->getAccount();
        } finally {
            putenv($saved === false ? 'http_proxy' : "http_proxy={$saved}");
        }
        self::assertSame([], $this->mock->requests('external'));
    }

    private static function transport(\Closure $answer): object
    {
        return new class ($answer) implements Transport {
            /** @var list<Request> */
            public array $requests = [];

            public function __construct(private readonly \Closure $answer)
            {
            }

            public function send(Request $request): Response
            {
                $this->requests[] = $request;

                return ($this->answer)($request);
            }
        };
    }
}
