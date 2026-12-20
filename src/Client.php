<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use SavageSoftware\ToolboxAgenda\Exception\AgendaException;
use SavageSoftware\ToolboxAgenda\Exception\ApiException;
use SavageSoftware\ToolboxAgenda\Exception\InvalidKeyException;
use SavageSoftware\ToolboxAgenda\Exception\TransportException;
use SavageSoftware\ToolboxAgenda\Exception\UnexpectedResponseException;
use SavageSoftware\ToolboxAgenda\Http\CurlTransport;
use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Http\Transport;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * The client of the booking API of Agenda, with a key of a team.
 *
 * Every call takes the language of names and messages as its last argument,
 * such as da; without it the client's own language, and without that
 * the team's. Every call throws an ApiException when the API refuses it,
 * and a TransportException when there is no answer; both are an
 * AgendaException.
 */
final class Client
{
    /** Where the booking API of Agenda lives. */
    public const DEFAULT_BASE_URL = 'https://agenda.savage-software.com/api/v1/booking';

    /** The version of this client, sent in its User-Agent. */
    public const VERSION = '0.1.0';

    /** The header that carries the code of the customer's own appointment. */
    public const CODE_HEADER = 'Agenda-Booking';

    /** The time of the team, in which days are counted. */
    public const TIME_ZONE = 'Europe/Amsterdam';

    private readonly string $key;
    private readonly string $baseUrl;
    private readonly Transport $transport;
    private readonly ?string $site;
    private readonly string $userAgent;

    /**
     * @param string         $key       a key of the team: agenda_sk_… on a server; agenda_pk_… works
     *                                  only from the team's own sites, in a browser
     * @param string         $baseUrl   another Agenda, such as a local one: http://localhost:7800/api/v1/booking
     * @param Transport|null $transport how requests are sent; CurlTransport when null
     * @param string|null    $language  the language when a call does not ask for one, such as da
     * @param string|null    $userAgent the site's name, put before the client's in the User-Agent
     *
     * @throws InvalidKeyException when $key is no key of a team
     */
    public function __construct(
        string $key,
        string $baseUrl = self::DEFAULT_BASE_URL,
        ?Transport $transport = null,
        private readonly ?string $language = null,
        ?string $userAgent = null,
    ) {
        $key = trim($key);
        if (preg_match('/^agenda_[sp]k_[\x21-\x7E]+$/', $key) !== 1) {
            throw new InvalidKeyException('Agenda: a key of a team begins with agenda_sk_ or agenda_pk_');
        }

        $this->key = $key;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport ?? new CurlTransport();

        $userAgent = $userAgent === null ? '' : trim($userAgent);
        $this->site = $userAgent === '' ? null : $userAgent;
        $this->userAgent = ltrim($userAgent . ' toolbox-agenda-php/' . self::VERSION);
    }

    /**
     * A copy of the client whose calls are in $language when they do not ask
     * for another, such as the customer's (any language of the team, such as da).
     */
    public function withLanguage(string $language): self
    {
        return new self($this->key, $this->baseUrl, $this->transport, $language, $this->site);
    }

    /**
     * Whether the client has a secret key of the team.
     */
    public function isSecret(): bool
    {
        return str_starts_with($this->key, 'agenda_sk_');
    }

    /**
     * The team, and its services with who does them, in the language asked.
     *
     * @throws AgendaException
     */
    public function services(?string $language = null): Services
    {
        return Services::fromArray($this->json('GET', '/services', $language));
    }

    /**
     * The free times of a service, by start: with $person, or with whoever
     * has time (then one start may come once per person).
     *
     * @param string|null                   $person someone of the service's people; null for whoever has time
     * @param DateTimeInterface|string|null $from   the first day: YYYY-MM-DD, or its day in the team's time;
     *                                              today when null or past
     * @param int|null                      $days   how many days, 1 to 70; 14 when null
     *
     * @return list<Time>
     *
     * @throws AgendaException ErrorCode::NOT_FOUND for no such service or person
     */
    public function times(
        string $service,
        ?string $person = null,
        DateTimeInterface|string|null $from = null,
        ?int $days = null,
        ?string $language = null,
    ): array {
        $query = ['service' => $service];

        if ($person !== null && $person !== '') {
            $query['person'] = $person;
        }

        if ($from instanceof DateTimeInterface) {
            $from = DateTimeImmutable::createFromInterface($from)->setTimezone(new DateTimeZone(self::TIME_ZONE))->format('Y-m-d');
        }

        if ($from !== null && $from !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
                throw new InvalidArgumentException(sprintf('Agenda: from is a day as YYYY-MM-DD, not "%s"', $from));
            }

            $query['from'] = $from;
        }

        if ($days !== null) {
            if ($days < 1 || $days > 70) {
                throw new InvalidArgumentException(sprintf('Agenda: days is 1 to 70, not %d', $days));
            }

            $query['days'] = (string) $days;
        }

        $f = Fields::of($this->json('GET', '/times', $language, query: $query), 'Times');

        return array_map(Time::fromArray(...), $f->objects('times'));
    }

    /**
     * Books a free time. The customer gets a confirmation by mail with the
     * link to move or cancel it. Booked::$code is the code of the customer's
     * own appointment: keep it with them for appointment(), move() and
     * cancel().
     *
     * When someone just booked the time, an ApiException with
     * ErrorCode::TAKEN and the next free times in $next; what is wrong with
     * the customer, ErrorCode::INVALID with $fields.
     *
     * @throws AgendaException
     */
    public function book(BookingInput $booking, ?string $language = null): Booked
    {
        return Booked::fromArray($this->json('POST', '/appointments', $language, $booking));
    }

    /**
     * The customer's own appointment, by its code.
     *
     * @throws AgendaException ErrorCode::NOT_FOUND for no such code
     */
    public function appointment(string $code, ?string $language = null): Appointment
    {
        return $this->appointmentAnswer('GET', $code, $language);
    }

    /**
     * Moves the customer's own appointment to another free time, with the
     * same person, until the team's hours before (Appointment::$changeableUntil).
     *
     * @throws AgendaException ErrorCode::TAKEN (with $next), ErrorCode::TOO_LATE or ErrorCode::CANCELLED
     */
    public function move(string $code, DateTimeInterface $start, ?string $language = null): Appointment
    {
        return $this->appointmentAnswer('PUT', $code, $language, ['start' => Internal\Json::time($start)]);
    }

    /**
     * Cancels the customer's own appointment, until the team's hours
     * before; the time is free again.
     *
     * @throws AgendaException ErrorCode::TOO_LATE or ErrorCode::CANCELLED
     */
    public function cancel(string $code, ?string $language = null): Appointment
    {
        return $this->appointmentAnswer('DELETE', $code, $language);
    }

    /**
     * @param array<string, string|null>|null $body
     *
     * @throws AgendaException
     */
    private function appointmentAnswer(string $method, string $code, ?string $language, ?array $body = null): Appointment
    {
        $f = Fields::of($this->json($method, '/appointments/current', $language, $body, $code), 'AppointmentAnswer');

        return Appointment::fromArray($f->object('appointment'));
    }

    /**
     * A call whose answer is a JSON object.
     *
     * @param array<string, string|null>|\JsonSerializable|null $body
     * @param array<string, string>                              $query
     *
     * @return array<array-key, mixed>
     *
     * @throws AgendaException
     */
    private function json(string $method, string $path, ?string $language, array|\JsonSerializable|null $body = null, ?string $code = null, array $query = []): array
    {
        $response = $this->call($method, $path, $language, $body, $code, $query);

        try {
            $answer = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new UnexpectedResponseException(sprintf('Agenda: %s %s: the answer is no JSON of the API: %s', $method, $path, $e->getMessage()), 0, $e);
        }

        if (!is_array($answer) || ($answer !== [] && array_is_list($answer))) {
            throw new UnexpectedResponseException(sprintf('Agenda: %s %s: the answer is no object of the API', $method, $path));
        }

        return $answer;
    }

    /**
     * Sends one request, and gives its answer when the API took it.
     *
     * @param array<string, string|null>|\JsonSerializable|null $body
     * @param array<string, string>                              $query
     *
     * @throws ApiException       when the answer has a status of 400 or more
     * @throws TransportException when there is no answer
     */
    private function call(
        string $method,
        string $path,
        ?string $language,
        array|\JsonSerializable|null $body = null,
        ?string $code = null,
        array $query = [],
    ): Response {
        $headers = [
            'Authorization' => 'Bearer ' . $this->key,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];

        $payload = null;
        if ($body !== null) {
            try {
                $payload = Internal\Json::encode($body);
            } catch (\JsonException $e) {
                throw new InvalidArgumentException(sprintf('Agenda: %s %s: %s', $method, $path, $e->getMessage()), 0, $e);
            }

            $headers['Content-Type'] = 'application/json';
        }

        // The language goes both ways: lang, which the API reads first, when
        // it is a plain language such as da; Accept-Language always, so the
        // API picks the nearest it has.
        $language ??= $this->language;
        if ($language !== null && preg_match('/^[A-Za-z]{1,8}(-[A-Za-z0-9]{1,8})*$/', $language) === 1) {
            $headers['Accept-Language'] = $language;

            if (preg_match('/^[a-z]{2,3}$/', strtolower($language)) === 1) {
                $query['lang'] = strtolower($language);
            }
        }

        // A code that HTTP cannot carry is no code: Agenda answers that
        // there is no such appointment.
        if ($code !== null) {
            $code = trim($code);
            if (preg_match('/^[\x21-\x7E]+$/', $code) === 1) {
                $headers[self::CODE_HEADER] = $code;
            }
        }

        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $response = $this->transport->send(new Request($method, $url, $headers, $payload));
        if ($response->status >= 400) {
            throw ApiException::fromResponse($response);
        }

        return $response;
    }
}
