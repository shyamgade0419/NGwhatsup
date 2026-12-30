<?php

declare(strict_types=1);

namespace OpenWA\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OpenWA\Client;
use OpenWA\Exceptions\OpenWAApiException;
use OpenWA\Exceptions\OpenWAAuthException;
use OpenWA\Exceptions\OpenWAConflictException;
use OpenWA\Exceptions\OpenWAException;
use OpenWA\Exceptions\OpenWAForbiddenException;
use OpenWA\Exceptions\OpenWANotFoundException;
use OpenWA\Exceptions\OpenWANotImplementedException;
use OpenWA\Exceptions\OpenWARateLimitException;
use OpenWA\Exceptions\OpenWAServiceUnavailableException;
use OpenWA\Exceptions\OpenWATimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    /** @var array<int,array<string,mixed>> */
    private array $history = [];

    /** @param array<string,mixed> $config */
    private function client(array $responses, array $config = []): Client
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client($config + [
            'baseUrl' => 'https://gateway.test',
            'apiKey' => 'test-key',
            'httpClient' => new GuzzleClient(['handler' => $stack]),
        ]);
    }

    private function sent(): Request
    {
        self::assertCount(1, $this->history);

        return $this->history[0]['request'];
    }

    /** @param array<string,mixed> $body */
    private static function json(int $status, array $body, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    public function testSendTextPostsTheBodyWithTheApiKey(): void
    {
        $client = $this->client([self::json(201, ['messageId' => 'm1'])]);
        $body = ['chatId' => '628123456789@c.us', 'text' => 'Hello'];

        self::assertSame(['messageId' => 'm1'], $client->messages->sendText('s 1', $body, 'order-1'));

        $request = $this->sent();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://gateway.test/api/sessions/s%201/messages/send-text', (string) $request->getUri());
        self::assertSame('test-key', $request->getHeaderLine('X-API-Key'));
        self::assertSame('order-1', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame($body, json_decode((string) $request->getBody(), true));
    }

    public function testKeepsABasePathAndSkipsNullQueryValues(): void
    {
        $client = $this->client([self::json(200, [])], ['baseUrl' => 'https://gateway.test/v1/']);

        self::assertSame([], $client->sessions->list(['limit' => 5, 'name' => null]));
        self::assertSame('https://gateway.test/v1/api/sessions?limit=5', (string) $this->sent()->getUri());
    }

    public function testDefaultHeadersCannotReplaceTheApiKey(): void
    {
        $client = $this->client(
            [self::json(200, [])],
            ['defaultHeaders' => ['x-api-key' => 'other', 'X-Trace' => 'abc']]
        );
        $client->sessions->list();

        self::assertSame(['test-key'], $this->sent()->getHeader('X-API-Key'));
        self::assertSame('abc', $this->sent()->getHeaderLine('X-Trace'));
    }

    public function testRefusesAPathSegmentThatWouldLeaveTheResource(): void
    {
        $client = $this->client([]);

        $this->expectException(\InvalidArgumentException::class);
        $client->sessions->getConfig('..');
    }

    /** @return array<string,array{int,class-string}> */
    public static function statuses(): array
    {
        return [
            '302 (redirects are not followed)' => [302, OpenWAApiException::class],
            '400' => [400, OpenWAApiException::class],
            '401' => [401, OpenWAAuthException::class],
            '403' => [403, OpenWAForbiddenException::class],
            '404' => [404, OpenWANotFoundException::class],
            '409' => [409, OpenWAConflictException::class],
            '429' => [429, OpenWARateLimitException::class],
            '501' => [501, OpenWANotImplementedException::class],
            '503' => [503, OpenWAServiceUnavailableException::class],
        ];
    }

    /** @param class-string $class */
    #[DataProvider('statuses')]
    public function testMapsAnErrorStatusToItsException(int $status, string $class): void
    {
        $body = ['statusCode' => $status, 'message' => ['first', 'second'], 'error' => 'Kind', 'code' => 'SOME_CODE'];
        $client = $this->client([self::json($status, $body, ['Location' => 'https://elsewhere.test/'])]);

        try {
            $client->sessions->list();
            self::fail('expected an exception');
        } catch (OpenWAApiException $e) {
            self::assertSame($class, $e::class);
            self::assertSame($status, $e->getStatus());
            self::assertSame('Kind', $e->getErrorKind());
            self::assertSame('SOME_CODE', $e->getErrorCode());
            self::assertStringContainsString('first, second', $e->getMessage());
        }
        self::assertCount(1, $this->history);
    }

    public function testTheRetryDelayInTheBodyWinsOverTheHeader(): void
    {
        $responses = [
            self::json(429, ['statusCode' => 429, 'message' => 'x', 'retryAfterSeconds' => 90], ['Retry-After' => '5']),
            self::json(429, ['statusCode' => 429, 'message' => 'x'], ['Retry-After' => '5']),
        ];
        $client = $this->client($responses);

        foreach ([90, 5] as $expected) {
            try {
                $client->sessions->list();
                self::fail('expected an exception');
            } catch (OpenWARateLimitException $e) {
                self::assertSame($expected, $e->getRetryAfterSeconds());
            }
        }
    }

    public function testATimeoutBecomesATimeoutException(): void
    {
        $client = $this->client([new ConnectException('Operation timed out', new Request('GET', '/'))]);

        $this->expectException(OpenWATimeoutException::class);
        $client->sessions->list();
    }

    public function testRefusesASuccessBodyThatIsNotJson(): void
    {
        $client = $this->client([new Response(200, [], '<html></html>')]);

        $this->expectException(OpenWAException::class);
        $this->expectExceptionMessage('non-JSON response');
        $client->sessions->list();
    }

    public function testTrimsTheKeyAndKeepsItOutOfDumps(): void
    {
        $client = $this->client([self::json(200, [])], ['apiKey' => "secret-key-value\n"]);
        $client->sessions->list();

        self::assertSame('secret-key-value', $this->sent()->getHeaderLine('X-API-Key'));
        self::assertStringNotContainsString('secret-key-value', print_r($client->sessions, true));
    }

    /** @return array<string,array{array<string,string>}> */
    public static function invalidConfigs(): array
    {
        return [
            'no base URL' => [['baseUrl' => '', 'apiKey' => 'k']],
            'no key' => [['baseUrl' => 'https://gateway.test', 'apiKey' => '']],
            'newline inside the key' => [['baseUrl' => 'https://gateway.test', 'apiKey' => "a\nb"]],
        ];
    }

    /** @param array<string,string> $config */
    #[DataProvider('invalidConfigs')]
    public function testRefusesAnInvalidConfig(array $config): void
    {
        $this->expectException(OpenWAException::class);
        new Client($config);
    }
}
