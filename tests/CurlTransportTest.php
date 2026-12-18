<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests;

use PHPUnit\Framework\TestCase;
use SavageSoftware\ToolboxAgenda\Exception\TransportException;
use SavageSoftware\ToolboxAgenda\Http\CurlTransport;
use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Tests\Support\BuiltInServer;

/**
 * CurlTransport against PHP's built-in server, which answers with what it
 * got (Support/echo-server.php).
 */
final class CurlTransportTest extends TestCase
{
    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        self::$base = BuiltInServer::start();
    }

    public static function tearDownAfterClass(): void
    {
        BuiltInServer::stop();
    }

    /**
     * @return array{method: string, uri: string, headers: array<string, string>, body: string}
     */
    private static function echoed(Response $response): array
    {
        self::assertSame(200, $response->status, $response->body);
        self::assertSame('application/json', $response->mediaType());

        /** @var array{method: string, uri: string, headers: array<string, string>, body: string} */
        return json_decode($response->body, true, 16, JSON_THROW_ON_ERROR);
    }

    public function testAGetWithHeaders(): void
    {
        $echo = self::echoed((new CurlTransport())->send(new Request('GET', self::$base . '/api/v1/booking/services?a=1', [
            'Authorization' => 'Bearer agenda_sk_test',
            'Accept-Language' => 'it',
        ])));

        self::assertSame('GET', $echo['method']);
        self::assertSame('/api/v1/booking/services?a=1', $echo['uri']);
        self::assertSame('Bearer agenda_sk_test', $echo['headers']['authorization']);
        self::assertSame('it', $echo['headers']['accept-language']);
        self::assertSame('', $echo['body']);
    }

    public function testAPostWithABody(): void
    {
        $body = '{"service":"knippen","name":"Caffè Nero"}';
        $echo = self::echoed((new CurlTransport())->send(new Request('POST', self::$base . '/api/v1/booking/appointments', ['Content-Type' => 'application/json'], $body)));

        self::assertSame('POST', $echo['method']);
        self::assertSame($body, $echo['body']);
        self::assertSame('application/json', $echo['headers']['content-type']);
        self::assertSame((string) strlen($body), $echo['headers']['content-length']);
        self::assertArrayNotHasKey('expect', $echo['headers']);
    }

    public function testAPostAndADeleteWithoutABody(): void
    {
        $echo = self::echoed((new CurlTransport())->send(new Request('POST', self::$base . '/api/v1/booking/appointments')));
        self::assertSame('POST', $echo['method']);
        self::assertSame('0', $echo['headers']['content-length']);
        self::assertArrayNotHasKey('content-type', $echo['headers']);

        $echo = self::echoed((new CurlTransport())->send(new Request('DELETE', self::$base . '/api/v1/booking/appointments/current', ['Agenda-Booking' => 'abc'])));
        self::assertSame('DELETE', $echo['method']);
        self::assertSame('abc', $echo['headers']['agenda-booking']);
    }

    public function testAnErrorIsAnAnswer(): void
    {
        $response = (new CurlTransport())->send(new Request('GET', self::$base . '/too-many'));

        self::assertSame(429, $response->status);
        self::assertSame('60', $response->header('Retry-After'));
        self::assertSame('text/plain', $response->mediaType());
        self::assertSame("slow down\n", $response->body);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $response = (new CurlTransport())->send(new Request('POST', self::$base . '/redirect'));

        self::assertSame(303, $response->status);
        self::assertSame('/elsewhere', $response->header('location'));
    }

    public function testAHeaderTwice(): void
    {
        $response = (new CurlTransport())->send(new Request('GET', self::$base . '/twice'));

        self::assertSame('a, b', $response->header('X-Twice'));
    }

    public function testAnAnswerTooBig(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('bigger than 1024 bytes');

        (new CurlTransport(maxBytes: 1024))->send(new Request('GET', self::$base . '/big'));
    }

    public function testATimeOut(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('GET /slow');

        (new CurlTransport(timeout: 0.3))->send(new Request('GET', self::$base . '/slow'));
    }

    /**
     * No answer at all; the message names the request, never its key.
     */
    public function testNoServer(): void
    {
        try {
            (new CurlTransport(connectTimeout: 2))->send(new Request('GET', 'http://127.0.0.1:' . BuiltInServer::freePort() . '/api/v1/booking/services', ['Authorization' => 'Bearer agenda_sk_secret']));
            self::fail('an answer from nowhere');
        } catch (TransportException $e) {
            self::assertStringContainsString('GET /api/v1/booking/services', $e->getMessage());
            self::assertStringNotContainsString('agenda_sk_secret', $e->getMessage());
        }
    }

    /**
     * A header HTTP cannot carry is refused before anything is sent.
     */
    public function testAHeaderThatBreaksHttp(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Request('GET', self::$base . '/', ['Agenda-Booking' => "abc\r\nX-Evil: 1"]);
    }
}
