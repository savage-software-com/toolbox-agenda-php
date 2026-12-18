<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests;

use RuntimeException;
use SavageSoftware\ToolboxAgenda\Service;
use SavageSoftware\ToolboxAgenda\Status;
use SavageSoftware\ToolboxAgenda\Tests\Support\TestCase;

use function SavageSoftware\ToolboxAgenda\Conformance\run;

require_once dirname(__DIR__) . '/bin/conformance.php';

/**
 * The conformance scenario (bin/conformance.php), against FakeAgenda: the
 * steps and what it prints. toolbox-dev runs it against a real Agenda,
 * beside the Go and JS clients.
 */
final class ConformanceTest extends TestCase
{
    public function testTheScenario(): void
    {
        $agenda = self::agenda();

        $out = run($this->client($agenda), self::DAY, 'conformance@example.test');

        self::assertSame([
            'client' => 'php',
            'service' => 'Taglio',
            'booked' => '09:00',
            'taken' => true,
            'next' => 3,
            'current' => '09:00',
            'moved' => '09:30',
            'invalid' => 'Non tutto è corretto; vedi ogni campo.',
            'status' => Status::CANCELLED,
        ], $out);

        self::assertSame(
            '{"client":"php","service":"Taglio","booked":"09:00","taken":true,"next":3,"current":"09:00","moved":"09:30","invalid":"Non tutto è corretto; vedi ogni campo.","status":"cancelled"}',
            json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );

        // Nothing is left booked: the next run finds the same times.
        self::assertCount(1, $agenda->codes());
        self::assertSame($out, run($this->client($agenda), self::DAY, 'conformance@example.test'));
    }

    /**
     * A step that does not go: the reason, and the appointment cancelled.
     */
    public function testAStepThatFails(): void
    {
        $agenda = self::agenda();
        $agenda->hours = [2 => ['09:00', '09:30']];
        $knippen = $agenda->services[1];

        // One free time on the day: too few.
        $agenda->services = [new Service('knippen', 'Knippen', 30, null, [$knippen->people[0]])];

        try {
            run($this->client($agenda), self::DAY, 'conformance@example.test');
            self::fail('a day with one free time');
        } catch (RuntimeException $e) {
            self::assertSame('times: 1 free times of knippen on 2026-12-15, at least 2 needed', $e->getMessage());
        }

        self::assertSame([], $agenda->codes());

        // Two free times, with two people: nothing to move to with the same
        // person; the appointment is cancelled again.
        $agenda->services = [$knippen];

        try {
            run($this->client($agenda), self::DAY, 'conformance@example.test');
            self::fail('nothing to move to');
        } catch (RuntimeException $e) {
            self::assertSame('times: no other free time with anna on 2026-12-15 to move to', $e->getMessage());
        }

        self::assertCount(1, $agenda->codes());
        self::assertSame(Status::CANCELLED, $agenda->client()->appointment($agenda->codes()[0])->status);
    }

    /**
     * Run as a script without its environment: the reason on stderr, exit
     * 1, nothing on stdout.
     */
    public function testTheScriptWithoutItsEnvironment(): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/conformance.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertSame("conformance (php): RuntimeException: AGENDA_KEY is not set\n", $stderr);
    }
}
