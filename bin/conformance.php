#!/usr/bin/env php
<?php

declare(strict_types=1);

// The conformance scenario of the clients of Agenda's booking API: the
// Go, JS and PHP clients run the same steps against the same Agenda, and
// print the same JSON object (the end-to-end test in toolbox-dev compares
// them).
//
//     AGENDA_API=http://localhost:7800/api/v1/booking AGENDA_KEY=agenda_sk_… \
//     AGENDA_DAY=2026-12-21 AGENDA_EMAIL=someone@example.test php bin/conformance.php
//
// It prints one JSON object on stdout, and exits 1 with the reason on
// stderr when a step does not go as it should.

namespace SavageSoftware\ToolboxAgenda\Conformance;

use RuntimeException;
use SavageSoftware\ToolboxAgenda\BookingInput;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Exception\AgendaException;
use SavageSoftware\ToolboxAgenda\Exception\ApiException;
use SavageSoftware\ToolboxAgenda\Service;
use SavageSoftware\ToolboxAgenda\Time;

/**
 * The scenario, with $client, on $day (YYYY-MM-DD), for a customer at
 * $email. What it found, in the order the clients print it.
 *
 * @return array{client: string, service: string, booked: string, taken: bool, next: int, current: string, moved: string, invalid: string, status: string}
 *
 * @throws RuntimeException when a step does not go as it should
 * @throws AgendaException  when a call fails that should not
 */
function run(Client $client, string $day, string $email): array
{
    // (a) The services, in Italian: the first one with people.
    $service = null;
    foreach ($client->services('it')->services as $one) {
        if ($one->people !== []) {
            $service = $one;
            break;
        }
    }

    if (!$service instanceof Service) {
        throw new RuntimeException('services: no service has people');
    }

    // (b) Its free times on the day: at least two.
    $times = $client->times($service->id, from: $day, days: 1);
    if (count($times) < 2) {
        throw new RuntimeException(sprintf('times: %d free times of %s on %s, at least 2 needed', count($times), $service->id, $day));
    }

    $first = $times[0];

    // (c) Book the first.
    $booking = new BookingInput(
        service: $service->id,
        person: $first->person,
        start: $first->start,
        name: 'Conformance php',
        email: $email,
    );

    $booked = $client->book($booking);
    $code = $booked->code;

    try {
        // (d) The same again: taken, with the next free times.
        $next = [];
        try {
            $client->book($booking);

            throw new RuntimeException('book: the same time twice was booked');
        } catch (ApiException $e) {
            if (!$e->is(ErrorCode::TAKEN)) {
                throw new RuntimeException(sprintf('book twice: %s (%d) %s, not taken', $e->error, $e->status, $e->getMessage()), 0, $e);
            }

            $next = $e->next;
        }

        if ($next === []) {
            throw new RuntimeException('book twice: taken without next times');
        }

        // (e) The appointment by its code.
        $current = $client->appointment($code);

        // (f) The free times again: move to the first other start with
        // the same person.
        $to = null;
        foreach ($client->times($service->id, from: $day, days: 1) as $time) {
            if ($time->start != $booked->appointment->start && $time->person === $booked->appointment->person) {
                $to = $time;
                break;
            }
        }

        if (!$to instanceof Time) {
            throw new RuntimeException(sprintf('times: no other free time with %s on %s to move to', $booked->appointment->person, $day));
        }

        $moved = $client->move($code, $to->start);

        // (g) A wrong e-mail address, in Italian: invalid.
        $invalid = '';
        try {
            $client->book($booking->with(email: 'nope'), 'it');

            throw new RuntimeException('book: an appointment with the e-mail address "nope" was booked');
        } catch (ApiException $e) {
            if (!$e->is(ErrorCode::INVALID)) {
                throw new RuntimeException(sprintf('book with "nope": %s (%d) %s, not invalid', $e->error, $e->status, $e->getMessage()), 0, $e);
            }

            $invalid = $e->getMessage();
        }

        // (h) Cancel.
        $cancelled = $client->cancel($code);
        $code = '';
    } finally {
        // An appointment of a scenario that failed halfway is cancelled,
        // so the next run finds its time free.
        if ($code !== '') {
            try {
                $client->cancel($code);
            } catch (AgendaException) {
                // What failed is reported; this is only tidying up.
            }
        }
    }

    return [
        'client' => 'php',
        'service' => $service->name,
        'booked' => $booked->appointment->time,
        'taken' => true,
        'next' => count($next),
        'current' => $current->time,
        'moved' => $moved->time,
        'invalid' => $invalid,
        'status' => $cancelled->status,
    ];
}

/**
 * An environment variable that must be set.
 */
function env(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || trim($value) === '') {
        throw new RuntimeException(sprintf('%s is not set', $name));
    }

    return trim($value);
}

// Run as a script, not when a test includes the file for run().
if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])
    && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $autoload = null;
    foreach ([__DIR__ . '/../vendor/autoload.php', __DIR__ . '/../../../autoload.php'] as $candidate) {
        if (is_file($candidate)) {
            $autoload = $candidate;
            break;
        }
    }

    if ($autoload === null) {
        fwrite(STDERR, "conformance: no vendor/autoload.php; run composer install\n");
        exit(1);
    }

    require $autoload;

    try {
        $client = new Client(env('AGENDA_KEY'), env('AGENDA_API'), userAgent: 'conformance');
        $out = run($client, env('AGENDA_DAY'), env('AGENDA_EMAIL'));
        echo json_encode($out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    } catch (ApiException $e) {
        fwrite(STDERR, sprintf("conformance (php): the API answered %d %s: %s\n", $e->status, $e->error !== '' ? $e->error : '-', $e->getMessage()));
        exit(1);
    } catch (\Throwable $e) {
        fwrite(STDERR, sprintf("conformance (php): %s: %s\n", get_class($e), $e->getMessage()));
        exit(1);
    }
}
