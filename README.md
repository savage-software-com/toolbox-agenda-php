# toolbox-agenda-php

The PHP client of the **booking API of Agenda**, the planning tool of the
Savage Software Toolbox. With it a site, an app or a till system books
appointments with a team: the services with who does them, the free times,
booking, and the customer's own appointment by the code of its link (see
it, move it, cancel it).

```sh
composer require savage-software/toolbox-agenda
```

It needs PHP 8.1 or newer with the `curl` and `json` extensions, and
nothing else. Clients for Go and JavaScript follow the same contract:
toolbox-agenda-go and toolbox-agenda-js.

## Keys

A team makes its keys in Agenda (Appointments › On your own site). Agenda
shows a key once.

| Key | Begins with | Where | May |
| --- | --- | --- | --- |
| secret | `agenda_sk_` | on a server, never in a browser | everything the API does |
| public | `agenda_pk_` | in a browser, only from the team's own sites | the same, for the customer at that browser |

This client runs on a server, so give it the **secret key**, from the
environment, never from code. Agenda refuses a secret key that comes from a
browser; revoke such a key at once. A public key works only from a browser
on one of the team's sites, so from this client it is refused (`origin`).

The API never gives anyone else's appointments: a customer reaches only
their own, by its code.

## Booking

```php
use SavageSoftware\ToolboxAgenda\BookingInput;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Exception\ApiException;

$agenda = new Client(getenv('AGENDA_SECRET_KEY'));

// The team and its services with who does them, in the customer's
// language (nl, en or it).
$services = $agenda->services('it');
foreach ($services->services as $service) {
    echo $service->name, ' ', $service->minutes, ' min ', $service->price?->amount ?? '', "\n";
    foreach ($service->people as $person) {
        echo '  ', $person->label, "\n";
    }
}

// The free times of a service: with someone, or with whoever has time;
// from a day (YYYY-MM-DD, in the team's time), over 1 to 70 days.
$times = $agenda->times('knippen', from: '2026-12-21', days: 7);
foreach ($times as $time) {
    echo $time->day, ' ', $time->time, ' ', $time->label, "\n"; // 2026-12-21 10:30 Anna
}

// Book one: its start and its person.
$time = $times[0];

try {
    $booked = $agenda->book(new BookingInput(
        service: 'knippen',
        person: $time->person,
        start: $time->start,
        name: 'Lars Mol',
        email: 'lars@example.com',
        phone: '+31 6 1234 5678', // optional
    ), 'it');
} catch (ApiException $e) {
    if ($e->is(ErrorCode::TAKEN)) {
        // Someone just booked it: $e->next holds the next free times.
    } elseif ($e->is(ErrorCode::INVALID)) {
        // $e->fields says per field what is wrong, in the language asked.
    }
}

// The customer gets a confirmation by mail with the link to move or cancel
// it. $booked->code is the code of their own appointment: give it to them,
// or keep it with them. Agenda keeps only its hash.
$code = $booked->code;
```

## The customer's own appointment

Every call about an appointment sends its code in the `Agenda-Booking`
header; the client does that for you.

```php
$appointment = $agenda->appointment($code);
echo $appointment->serviceName, ' ', $appointment->day, ' ', $appointment->time, "\n";
echo $appointment->changeableUntil->format(DATE_ATOM), "\n"; // until when it can change online
echo $appointment->manageUrl, "\n";                           // its own page at Agenda

$moved = $agenda->move($code, $otherTime->start); // with the same person
$cancelled = $agenda->cancel($code);              // $cancelled->status === Status::CANCELLED
```

Moving and cancelling go online until the team's hours before
(`Team::$changeHours`); after that the API answers `too_late`, with a
message that says whom to call.

## Languages

Every call takes the language as its last argument: any language of the
team, such as `da` (chosen at Account). Without it, the call uses the
client's own language (`new Client($key, language: 'it')`, or
`$agenda->withLanguage('it')` for a copy), and without that the team's. The
client sends it as `lang` and as `Accept-Language`. The names of services
come in it when the team has it, otherwise in the team's main language;
Agenda's own messages are in `nl`, `en` or `it`, otherwise in the team's
language.

Times are `DateTimeImmutable` in UTC; `day` and `time` are the team's
(Europe/Amsterdam), ready to show.

## Errors

Everything the client throws is an `AgendaException`:

- `ApiException`: the API refused the request. It has the HTTP `$status`,
  an `$errorCode` to act on (an `ErrorCode`, or null for an answer that
  was no error of the API), `$fields`, `$next` and `$retryAfter`.
  `getMessage()` is a sentence for the customer, in the language asked;
  `$e->is(ErrorCode::TAKEN)` checks the code.
- `TransportException`: no answer (the network, a time-out).
- `UnexpectedResponseException`: an answer that is not what the contract
  says.
- `InvalidKeyException`: the key is no key of a team.

| `ErrorCode` | Status | What |
| --- | --- | --- |
| `BAD_KEY` | 401 | no key, or a wrong or revoked one |
| `ORIGIN` | 403 | a public key from a site not of the team, or from a server |
| `SECRET_IN_BROWSER` | 403 | a secret key from a browser: revoke it |
| `OFF` | 403 | the team takes no appointments |
| `ENDED` | 403 | the team's access to Agenda has ended |
| `TOO_MANY` | 429 | too many requests; wait `$retryAfter` seconds |
| `BAD_JSON` | 400 | Agenda did not understand the request |
| `INVALID` | 422 | `$fields` per field: service, person, start, name, email, phone |
| `NOT_FOUND` | 404 | no such service, person or appointment |
| `TAKEN` | 409 | the time was just booked; `$next` holds the next free times |
| `TOO_LATE` | 409 | too late to move or cancel online |
| `CANCELLED` | 409 | the appointment is already cancelled |
| `FAILED` | 500 | Agenda could not do it now; the message holds a request ID |

## Your own HTTP client

The client sends its requests through a `Transport`: `CurlTransport` by
default (certificates checked, no redirects followed, 30 seconds). Give it
another one to change the time-out, or to send with your own HTTP client:

```php
use SavageSoftware\ToolboxAgenda\Http\CurlTransport;

$agenda = new Client($key, transport: new CurlTransport(timeout: 10));
```

A `Transport` has one method, `send(Request): Response`, which gives every
answer as it came, also one with a status of 400 or more.

## Testing a site

`Testing\FakeAgenda` is an Agenda in memory, given to the client as its
transport: a hairdresser with three services and two people, open Monday to
Saturday from 9 to 17. It books, moves and cancels as Agenda does, with
Agenda's messages in nl, en and it:

```php
use SavageSoftware\ToolboxAgenda\Testing\FakeAgenda;

$fake = new FakeAgenda();
$agenda = $fake->client(); // or new Client(FakeAgenda::SECRET_KEY, FakeAgenda::BASE_URL, $fake)

$times = $agenda->times('knippen');
$booked = $agenda->book(new BookingInput('knippen', $times[0]->person, $times[0]->start, 'Lars Mol', 'lars@example.com'));
```

Change its public properties (`$team`, `$services`, `$names`, `$hours`,
`$now`, `$origins`, and `$enabled`, `$active`, `$tooMany`, `$failing` for
the refusals) to test other cases.

## The contract

`openapi.json` is the contract of the API (OpenAPI 3.1). It is the same
file as Agenda's own, and this client's tests check that:

- it is Agenda's, byte for byte, when a checkout of Agenda is beside this
  one;
- every class follows it, field for field, required or not;
- every operation has a method, which takes a language;
- every request the client sends (its body, query and headers), and every
  answer it gets from `FakeAgenda`, holds to it.

Changes that would break a client come in `/api/v2`. Until the client
reaches v1.0.0, its own API may still change in a minor version.

## Conformance

`bin/conformance.php` runs the scenario every client of the booking API
runs against a real Agenda (Go, JS and PHP alike): services in Italian,
the free times of a day, booking one, booking it again (`taken`), the
appointment by its code, moving it, a wrong e-mail address (`invalid`), and
cancelling. It prints one JSON object, and exits 1 with the reason on
stderr when a step does not go:

```sh
AGENDA_API=http://localhost:7800/api/v1/booking \
AGENDA_KEY=agenda_sk_… \
AGENDA_DAY=2026-12-21 \
AGENDA_EMAIL=someone@example.com \
php bin/conformance.php
```

```json
{"client":"php","service":"Taglio","booked":"09:00","taken":true,"next":3,"current":"09:00","moved":"09:30","invalid":"Non tutto è corretto; vedi ogni campo.","status":"cancelled"}
```

## Development

```sh
composer install
composer check      # composer validate, PHPStan at its highest level, the tests
```

## Licence

MIT, see [LICENSE](LICENSE).
