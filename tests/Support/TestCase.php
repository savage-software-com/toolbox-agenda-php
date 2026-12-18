<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\Http\Transport;
use SavageSoftware\ToolboxAgenda\Testing\FakeAgenda;

/**
 * A test whose requests and answers of the API are checked against the
 * contract: a test fails when one does not hold to it.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    /** A Monday, in the team's time: the fake's now in the tests. */
    protected const NOW = '2026-12-14 08:00';

    /** The Tuesday after NOW. */
    protected const DAY = '2026-12-15';

    /** @var list<CheckingTransport> */
    private array $checking = [];

    protected function checked(Transport $next, string $baseUrl): CheckingTransport
    {
        $checking = new CheckingTransport($next, $baseUrl);
        $this->checking[] = $checking;

        return $checking;
    }

    /**
     * A FakeAgenda at NOW.
     */
    protected static function agenda(string $now = self::NOW): FakeAgenda
    {
        $agenda = new FakeAgenda();
        $agenda->now = static fn (): DateTimeImmutable => new DateTimeImmutable($now, new DateTimeZone(Client::TIME_ZONE));

        return $agenda;
    }

    /**
     * A client of $agenda whose requests and answers are checked against
     * the contract.
     */
    protected function client(FakeAgenda $agenda, string $key = FakeAgenda::SECRET_KEY, ?string $language = null): Client
    {
        return new Client($key, FakeAgenda::BASE_URL, $this->checked($agenda, FakeAgenda::BASE_URL), $language, 'test-site/1');
    }

    protected function assertPostConditions(): void
    {
        foreach ($this->checking as $checking) {
            self::assertSame([], $checking->problems, 'what the client sent and the API answered must hold to openapi.json');
        }
    }
}
