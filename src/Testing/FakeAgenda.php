<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Testing;

use Closure;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use SavageSoftware\ToolboxAgenda\Appointment;
use SavageSoftware\ToolboxAgenda\Booked;
use SavageSoftware\ToolboxAgenda\BookingInput;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Exception\UnexpectedResponseException;
use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Http\Transport;
use SavageSoftware\ToolboxAgenda\Internal\Fields;
use SavageSoftware\ToolboxAgenda\Internal\Json;
use SavageSoftware\ToolboxAgenda\Language;
use SavageSoftware\ToolboxAgenda\Person;
use SavageSoftware\ToolboxAgenda\Price;
use SavageSoftware\ToolboxAgenda\Service;
use SavageSoftware\ToolboxAgenda\Services;
use SavageSoftware\ToolboxAgenda\Status;
use SavageSoftware\ToolboxAgenda\Team;
use SavageSoftware\ToolboxAgenda\Time;

/**
 * An Agenda in memory with the booking API, to test a site or an app
 * without a network: give it to the client as its transport. It has a
 * hairdresser with three services and two people, open Monday to Saturday
 * from 9 to 17, with a free time every half hour where the whole service
 * fits. It books, moves and cancels as Agenda does: a time booked twice is
 * `taken` with the next free times, moving or cancelling after the team's
 * hours before is `too_late`. Its answers follow the same contract
 * (openapi.json) as Agenda's, and its messages are Agenda's own, in nl, en
 * and it.
 *
 *     $agenda = new FakeAgenda();
 *     $client = $agenda->client();
 *     $times = $client->times('knippen');
 *
 * Change its public properties before the first request, or between two.
 */
final class FakeAgenda implements Transport
{
    /** A secret key of the team: made up, for tests only. */
    public const SECRET_KEY = 'agenda_sk_test_00000000000000000000000000000000';

    /** A public key of the team: made up, for tests only. */
    public const PUBLIC_KEY = 'agenda_pk_test_00000000000000000000000000000000';

    /** Where the fake lives; nothing is ever sent there. */
    public const URL = 'https://agenda.test';

    /** The address of its API, for the client's $baseUrl. */
    public const BASE_URL = self::URL . self::API;

    private const API = '/api/v1/booking';

    /** Free times begin every this many minutes. */
    private const STEP = 30;

    /** The team of the keys. */
    public Team $team;

    /** @var list<string> the sites the public key works from */
    public array $origins = ['https://kapsalon.test'];

    /** Whether the team takes appointments; false answers `off`. */
    public bool $enabled = true;

    /** Whether the team's access to Agenda goes on; false answers `ended`. */
    public bool $active = true;

    /** Whether the API counts too many requests: `too_many`, with Retry-After. */
    public bool $tooMany = false;

    /** Whether the work fails: `failed`. */
    public bool $failing = false;

    /** @var list<Service> the services, with their names in the team's language */
    public array $services;

    /** @var array<string, array<string, string>> the names of a service by its id, per language of the team (such as en, it or da) */
    public array $names;

    /** @var array<int, array{string, string}> the opening hours per ISO day of the week (1 is Monday): from, until */
    public array $hours;

    /** @var Closure(): DateTimeImmutable the time of the fake */
    public Closure $now;

    /** @var array<string, array{id: string, status: string, service: string, person: string, start: DateTimeImmutable, end: DateTimeImmutable, name: string, email: string}> by code */
    private array $appointments = [];

    private int $next = 0;

    /** The language the current request asks the names of services in. */
    private string $namesIn = Language::DUTCH;

    public function __construct()
    {
        $this->team = new Team(
            name: 'Kapsalon Mol',
            phone: '+31 30 123 4567',
            language: Language::DUTCH,
            changeHours: 24,
            bookingPage: self::URL . '/b/kapsalon-mol',
        );

        $anna = new Person('anna', 'Anna');
        $bram = new Person('bram', 'Bram');

        $this->services = [
            new Service('advies', 'Advies', 15),
            new Service('knippen', 'Knippen', 30, new Price('32.00'), [$anna, $bram]),
            new Service('kleuren', 'Kleuren', 90, new Price('65.50'), [$anna]),
        ];

        $this->names = [
            'advies' => ['en' => 'Advice', 'it' => 'Consulenza'],
            'knippen' => ['en' => 'Haircut', 'it' => 'Taglio'],
            'kleuren' => ['en' => 'Colouring', 'it' => 'Colore'],
        ];

        $this->hours = [];
        foreach (range(1, 6) as $weekday) {
            $this->hours[$weekday] = ['09:00', '17:00'];
        }

        $this->now = static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * A client of the fake, with its secret key unless another is given.
     */
    public function client(string $key = self::SECRET_KEY, ?string $language = null, ?string $userAgent = null): Client
    {
        return new Client($key, self::BASE_URL, $this, $language, $userAgent);
    }

    /**
     * The codes of the appointments booked, oldest first.
     *
     * @return list<string>
     */
    public function codes(): array
    {
        return array_keys($this->appointments);
    }

    public function send(Request $request): Response
    {
        $l = self::language($request, Language::DUTCH);

        if ($this->tooMany) {
            return self::problem(429, ErrorCode::TOO_MANY, self::t($l, 'Te veel verzoeken; probeer het over een minuut opnieuw.'), ['Retry-After' => '60']);
        }

        $refused = $this->key($request, $l);
        if ($refused !== null) {
            return $refused;
        }

        $l = self::language($request, $this->team->language);
        $this->namesIn = self::namesLanguage($request, $this->team->language);

        if (!$this->enabled) {
            return self::problem(403, ErrorCode::OFF, self::t($l, 'Dit team neemt geen afspraken aan.'));
        }

        if (!$this->active) {
            return self::problem(403, ErrorCode::ENDED, self::t($l, 'De toegang van dit team tot Agenda is beëindigd.'));
        }

        $path = str_starts_with($request->url, self::BASE_URL . '/') ? substr($request->path(), strlen(self::API)) : '';

        $handler = match ([$request->method, $path]) {
            ['GET', '/services'] => $this->servicesAnswer(...),
            ['GET', '/times'] => $this->timesAnswer(...),
            ['POST', '/appointments'] => $this->book(...),
            ['GET', '/appointments/current'] => $this->current(...),
            ['PUT', '/appointments/current'] => $this->move(...),
            ['DELETE', '/appointments/current'] => $this->cancel(...),
            default => null,
        };

        if ($handler === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        if ($this->failing) {
            return self::problem(500, ErrorCode::FAILED, self::t($l, 'Er ging iets mis bij het verwerken (%s). Probeer het later opnieuw.', 'fake-' . ($this->next + 1)));
        }

        return $handler($request, $l);
    }

    /**
     * Lets a request in with a key of the team, as Agenda does: a public key
     * only from the team's sites, a secret key only from a server. A
     * refusal, or null.
     */
    private function key(Request $request, string $l): ?Response
    {
        $authorization = $request->header('Authorization');
        $key = str_starts_with($authorization, 'Bearer ') ? trim(substr($authorization, 7)) : '';
        $origin = $request->header('Origin');

        return match (true) {
            $key !== self::SECRET_KEY && $key !== self::PUBLIC_KEY => self::problem(401, ErrorCode::BAD_KEY,
                self::t($l, 'De sleutel klopt niet, of is ingetrokken. Stuur hem mee als Authorization: Bearer …')),
            $key === self::SECRET_KEY && $origin !== '' => self::problem(403, ErrorCode::SECRET_IN_BROWSER,
                self::t($l, 'Een geheime sleutel hoort op een server, nooit in een browser. Trek hem in en maak een nieuwe.')),
            $key === self::PUBLIC_KEY && !in_array($origin, $this->origins, true) => self::problem(403, ErrorCode::ORIGIN,
                self::t($l, 'Deze openbare sleutel werkt alleen vanaf de sites van het team. Zet de site erbij bij Afspraken › Op je eigen site.')),
            default => null,
        };
    }

    /**
     * The language of a request: lang, then Accept-Language, otherwise
     * $fallback.
     */
    private static function language(Request $request, string $fallback): string
    {
        $lang = $request->query()['lang'] ?? '';
        if (in_array($lang, Language::ALL, true)) {
            return $lang;
        }

        foreach (explode(',', $request->header('Accept-Language')) as $tag) {
            $primary = strtolower(trim(explode('-', explode(';', $tag)[0])[0]));
            if (in_array($primary, Language::ALL, true)) {
                return $primary;
            }
        }

        return in_array($fallback, Language::ALL, true) ? $fallback : Language::DUTCH;
    }

    /**
     * The language a request asks the names of services in: lang, then the
     * first tag of Accept-Language (da of da-DK), otherwise $fallback. Any
     * language of the team, such as da.
     */
    private static function namesLanguage(Request $request, string $fallback): string
    {
        $lang = $request->query()['lang'] ?? '';
        if (preg_match('/^[a-z]{2,3}$/', $lang) === 1) {
            return $lang;
        }

        $primary = strtolower(trim(explode('-', explode(';', explode(',', $request->header('Accept-Language'))[0])[0])[0]));

        return preg_match('/^[a-z]{2,3}$/', $primary) === 1 ? $primary : $fallback;
    }

    /** Agenda's messages in English and Italian, by the Dutch. */
    private const MESSAGES = [
        'Te veel verzoeken; probeer het over een minuut opnieuw.' => [
            'en' => 'Too many requests; try again in a minute.',
            'it' => 'Troppe richieste; riprova tra un minuto.',
        ],
        'De sleutel klopt niet, of is ingetrokken. Stuur hem mee als Authorization: Bearer …' => [
            'en' => 'The key is not right, or was revoked. Send it as Authorization: Bearer …',
            'it' => 'La chiave non è valida, o è stata revocata. Inviala come Authorization: Bearer …',
        ],
        'Een geheime sleutel hoort op een server, nooit in een browser. Trek hem in en maak een nieuwe.' => [
            'en' => 'A secret key belongs on a server, never in a browser. Revoke it and make a new one.',
            'it' => 'Una chiave segreta va su un server, mai in un browser. Revocala e creane una nuova.',
        ],
        'Deze openbare sleutel werkt alleen vanaf de sites van het team. Zet de site erbij bij Afspraken › Op je eigen site.' => [
            'en' => "This public key only works from the team's sites. Add the site at Appointments › On your own site.",
            'it' => 'Questa chiave pubblica funziona solo dai siti del team. Aggiungi il sito in Appuntamenti › Sul tuo sito.',
        ],
        'Dit team neemt geen afspraken aan.' => [
            'en' => 'This team takes no appointments.',
            'it' => 'Questo team non accetta appuntamenti.',
        ],
        'De toegang van dit team tot Agenda is beëindigd.' => [
            'en' => "This team's access to Agenda has ended.",
            'it' => "L'accesso di questo team ad Agenda è terminato.",
        ],
        'Niet gevonden.' => ['en' => 'Not found.', 'it' => 'Non trovato.'],
        'Er ging iets mis bij het verwerken (%s). Probeer het later opnieuw.' => [
            'en' => 'Something went wrong processing this (%s). Try again later.',
            'it' => "Qualcosa è andato storto nell'elaborazione (%s). Riprova più tardi.",
        ],
        'Dit is geen JSON die Agenda begrijpt: %s' => [
            'en' => 'This is no JSON Agenda understands: %s',
            'it' => 'Questo non è un JSON che Agenda capisce: %s',
        ],
        'Niet alles klopt; zie per veld.' => [
            'en' => 'Not everything is right; see each field.',
            'it' => 'Non tutto è corretto; vedi ogni campo.',
        ],
        'Vul je naam in.' => ['en' => 'Fill in your name.', 'it' => 'Inserisci il tuo nome.'],
        'Een e-mailadres zoals naam@voorbeeld.nl.' => [
            'en' => 'An email address such as name@example.com.',
            'it' => 'Un indirizzo email come nome@esempio.it.',
        ],
        'Vul je e-mailadres in; daar komt de bevestiging heen.' => [
            'en' => 'Fill in your email address; the confirmation goes there.',
            'it' => 'Inserisci il tuo indirizzo email; lì arriva la conferma.',
        ],
        'Net bezet: kies een andere tijd.' => [
            'en' => 'Just taken: choose another time.',
            'it' => 'Appena occupato: scegli un altro orario.',
        ],
        'Deze afspraak is al afgezegd.' => [
            'en' => 'This appointment is already cancelled.',
            'it' => 'Questo appuntamento è già disdetto.',
        ],
        'Verzetten of afzeggen kan online tot %d uur van tevoren. Bel %s.' => [
            'en' => 'Moving or cancelling online is possible until %d hours before. Call %s.',
            'it' => 'Spostare o disdire online è possibile fino a %d ore prima. Chiama il %s.',
        ],
    ];

    /**
     * A message of Agenda in language $l.
     */
    private static function t(string $l, string $dutch, string|int ...$args): string
    {
        $format = self::MESSAGES[$dutch][$l] ?? $dutch;

        return $args === [] ? $format : sprintf($format, ...$args);
    }

    /**
     * An error of the API.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     * @param list<Time>            $next
     */
    private static function problem(int $status, ErrorCode $code, string $message, array $headers = [], array $fields = [], array $next = []): Response
    {
        return self::json($status, Json::object(['error' => $code->value, 'message' => $message], ['fields' => $fields, 'next' => $next]), $headers);
    }

    /**
     * @param array<array-key, mixed>|\JsonSerializable $value
     * @param array<string, string>                     $headers
     */
    private static function json(int $status, array|\JsonSerializable $value, array $headers = []): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'] + $headers,
            Json::encode($value) . "\n",
        );
    }

    /**
     * The body of a request as an object with only the fields in $known, or
     * the refusal of a body Agenda would not understand.
     *
     * @param list<string> $known
     *
     * @return array<array-key, mixed>|Response
     */
    private static function body(Request $request, array $known, string $l): array|Response
    {
        $bad = static fn (string $why): Response => self::problem(400, ErrorCode::BAD_JSON, self::t($l, 'Dit is geen JSON die Agenda begrijpt: %s', $why));

        try {
            $data = json_decode($request->body ?? '', true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return $bad($e->getMessage());
        }

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            return $bad('no object');
        }

        foreach (array_keys($data) as $name) {
            if (!in_array($name, $known, true)) {
                return $bad(sprintf('json: unknown field "%s"', $name));
            }
        }

        return $data;
    }

    private function now(): DateTimeImmutable
    {
        return ($this->now)()->setTimezone(new DateTimeZone('UTC'));
    }

    private static function zone(): DateTimeZone
    {
        return new DateTimeZone(Client::TIME_ZONE);
    }

    private function today(): string
    {
        return $this->now()->setTimezone(self::zone())->format('Y-m-d');
    }

    private function findService(string $id): ?Service
    {
        foreach ($this->services as $service) {
            if ($service->id === $id) {
                return $service;
            }
        }

        return null;
    }

    /**
     * $service with its name in the language the request asks for.
     */
    private function named(Service $service): Service
    {
        $name = $this->names[$service->id][$this->namesIn] ?? $service->name;

        return new Service($service->id, $name, $service->minutes, $service->price, $service->people);
    }

    private function servicesAnswer(Request $request, string $l): Response
    {
        return self::json(200, new Services($this->team, array_map(fn (Service $s): Service => $this->named($s), $this->services)));
    }

    private function timesAnswer(Request $request, string $l): Response
    {
        $query = $request->query();

        $service = $this->findService($query['service'] ?? '');
        $person = $query['person'] ?? '';
        if ($service === null || ($person !== '' && $service->person($person) === null)) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        $from = $query['from'] ?? '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || $from < $this->today()) {
            $from = $this->today();
        }

        $days = (int) ($query['days'] ?? '14');
        if ($days < 1 || $days > 70) {
            $days = 14;
        }

        return self::json(200, ['times' => $this->freeTimes($service, $person, $from, $days)]);
    }

    /**
     * The free times of $service with $person ('' for anyone), over $days
     * from $from, by start and then by person.
     *
     * @param string $except the code of an appointment that does not count, as it moves
     *
     * @return list<Time>
     */
    private function freeTimes(Service $service, string $person, string $from, int $days, string $except = ''): array
    {
        $people = $person === '' ? $service->people : array_values(array_filter($service->people, static fn (Person $p): bool => $p->id === $person));
        $now = $this->now();
        $times = [];

        $day = new DateTimeImmutable($from, self::zone());
        for ($i = 0; $i < $days; $i++, $day = $day->add(new DateInterval('P1D'))) {
            $hours = $this->hours[(int) $day->format('N')] ?? null;
            if ($hours === null) {
                continue;
            }

            $open = new DateTimeImmutable($day->format('Y-m-d') . ' ' . $hours[0], self::zone());
            $close = new DateTimeImmutable($day->format('Y-m-d') . ' ' . $hours[1], self::zone());

            for ($start = $open; ; $start = $start->add(new DateInterval('PT' . self::STEP . 'M'))) {
                $end = $start->add(new DateInterval('PT' . $service->minutes . 'M'));
                if ($end > $close) {
                    break;
                }

                if ($start <= $now) {
                    continue;
                }

                foreach ($people as $p) {
                    if ($this->busy($p->id, $start, $end, $except)) {
                        continue;
                    }

                    $utc = new DateTimeZone('UTC');
                    $times[] = new Time($start->setTimezone($utc), $end->setTimezone($utc), $start->format('Y-m-d'), $start->format('H:i'), $p->id, $p->label);
                }
            }
        }

        return $times;
    }

    /**
     * Whether $person has an appointment between $start and $end.
     */
    private function busy(string $person, DateTimeImmutable $start, DateTimeImmutable $end, string $except): bool
    {
        foreach ($this->appointments as $code => $a) {
            if ($code !== $except && $a['status'] === Status::BOOKED && $a['person'] === $person && $a['start'] < $end && $start < $a['end']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The free time of $service with $person at $start, or null.
     */
    private function freeAt(Service $service, string $person, DateTimeImmutable $start, string $except = ''): ?Time
    {
        $day = $start->setTimezone(self::zone())->format('Y-m-d');

        foreach ($this->freeTimes($service, $person, $day, 1, $except) as $time) {
            if ($time->start == $start) {
                return $time;
            }
        }

        return null;
    }

    /**
     * «Net bezet», with the next three free times of the service with the
     * person from $start.
     */
    private function taken(Service $service, string $person, DateTimeImmutable $start, string $l): Response
    {
        $day = max($start->setTimezone(self::zone())->format('Y-m-d'), $this->today());

        $next = array_values(array_filter($this->freeTimes($service, $person, $day, 14), static fn (Time $t): bool => $t->start >= $start));

        return self::problem(409, ErrorCode::TAKEN, self::t($l, 'Net bezet: kies een andere tijd.'), next: array_slice($next, 0, 3));
    }

    private function book(Request $request, string $l): Response
    {
        $data = self::body($request, ['service', 'person', 'start', 'name', 'email', 'phone'], $l);
        if ($data instanceof Response) {
            return $data;
        }

        try {
            $in = BookingInput::fromArray($data);
        } catch (UnexpectedResponseException $e) {
            return self::problem(400, ErrorCode::BAD_JSON, self::t($l, 'Dit is geen JSON die Agenda begrijpt: %s', $e->getMessage()));
        }

        $name = trim($in->name);
        $email = trim($in->email);

        $fields = [];
        if ($name === '') {
            $fields['name'] = self::t($l, 'Vul je naam in.');
        }

        if ($email === '') {
            $fields['email'] = self::t($l, 'Vul je e-mailadres in; daar komt de bevestiging heen.');
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $fields['email'] = self::t($l, 'Een e-mailadres zoals naam@voorbeeld.nl.');
        }

        if ($fields !== []) {
            return self::problem(422, ErrorCode::INVALID, self::t($l, 'Niet alles klopt; zie per veld.'), fields: $fields);
        }

        $service = $this->findService($in->service);
        if ($service === null || $service->person($in->person) === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        $start = DateTimeImmutable::createFromInterface($in->start)->setTimezone(new DateTimeZone('UTC'));
        $time = $this->freeAt($service, $in->person, $start);
        if ($time === null) {
            return $this->taken($service, $in->person, $start, $l);
        }

        $code = bin2hex(random_bytes(16));
        $this->appointments[$code] = [
            'id' => sprintf('apt_%d', ++$this->next),
            'status' => Status::BOOKED,
            'service' => $service->id,
            'person' => $in->person,
            'start' => $time->start,
            'end' => $time->end,
            'name' => $name,
            'email' => $email,
        ];

        return self::json(201, new Booked($this->answer($code, $l), $code));
    }

    /**
     * The appointment of $code as its customer sees it, in language $l.
     */
    private function answer(string $code, string $l): Appointment
    {
        $a = $this->appointments[$code];
        $service = $this->findService($a['service']);
        $person = $service?->person($a['person']);
        $start = $a['start']->setTimezone(self::zone());

        return new Appointment(
            id: $a['id'],
            status: $a['status'],
            service: $a['service'],
            serviceName: $service === null ? $a['service'] : $this->named($service)->name,
            person: $a['person'],
            label: $person === null ? $a['person'] : $person->label,
            start: $a['start'],
            end: $a['end'],
            day: $start->format('Y-m-d'),
            time: $start->format('H:i'),
            changeableUntil: $this->changeableUntil($code),
            manageUrl: $this->team->bookingPage . '/a/' . $code,
        );
    }

    private function changeableUntil(string $code): DateTimeImmutable
    {
        return $this->appointments[$code]['start']->sub(new DateInterval('PT' . max(0, $this->team->changeHours) . 'H'));
    }

    /**
     * The code of the request, when it is one of an appointment.
     */
    private function code(Request $request): ?string
    {
        $code = trim($request->header(Client::CODE_HEADER));

        return $code !== '' && isset($this->appointments[$code]) ? $code : null;
    }

    /**
     * Refuses a change of the appointment of $code: cancelled, or too late.
     */
    private function refuseChange(string $code, string $l): ?Response
    {
        if ($this->appointments[$code]['status'] === Status::CANCELLED) {
            return self::problem(409, ErrorCode::CANCELLED, self::t($l, 'Deze afspraak is al afgezegd.'));
        }

        if ($this->now() > $this->changeableUntil($code)) {
            return self::problem(409, ErrorCode::TOO_LATE, self::t(
                $l,
                'Verzetten of afzeggen kan online tot %d uur van tevoren. Bel %s.',
                $this->team->changeHours,
                $this->team->phone,
            ));
        }

        return null;
    }

    private function current(Request $request, string $l): Response
    {
        $code = $this->code($request);
        if ($code === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        return self::json(200, ['appointment' => $this->answer($code, $l)]);
    }

    private function move(Request $request, string $l): Response
    {
        $code = $this->code($request);
        if ($code === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        $data = self::body($request, ['start'], $l);
        if ($data instanceof Response) {
            return $data;
        }

        try {
            $start = Fields::of($data, 'MoveInput')->time('start');
        } catch (UnexpectedResponseException $e) {
            return self::problem(400, ErrorCode::BAD_JSON, self::t($l, 'Dit is geen JSON die Agenda begrijpt: %s', $e->getMessage()));
        }

        $refused = $this->refuseChange($code, $l);
        if ($refused !== null) {
            return $refused;
        }

        $a = $this->appointments[$code];
        $service = $this->findService($a['service']);
        if ($service === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        $time = $this->freeAt($service, $a['person'], $start, $code);
        if ($time === null) {
            return $this->taken($service, $a['person'], $start, $l);
        }

        $a['start'] = $time->start;
        $a['end'] = $time->end;
        $this->appointments[$code] = $a;

        return self::json(200, ['appointment' => $this->answer($code, $l)]);
    }

    private function cancel(Request $request, string $l): Response
    {
        $code = $this->code($request);
        if ($code === null) {
            return self::problem(404, ErrorCode::NOT_FOUND, self::t($l, 'Niet gevonden.'));
        }

        $refused = $this->refuseChange($code, $l);
        if ($refused !== null) {
            return $refused;
        }

        $a = $this->appointments[$code];
        $a['status'] = Status::CANCELLED;
        $this->appointments[$code] = $a;

        return self::json(200, ['appointment' => $this->answer($code, $l)]);
    }
}
