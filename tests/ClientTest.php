<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use SavageSoftware\ToolboxAgenda\BookingInput;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Exception\AgendaException;
use SavageSoftware\ToolboxAgenda\Exception\ApiException;
use SavageSoftware\ToolboxAgenda\Exception\InvalidKeyException;
use SavageSoftware\ToolboxAgenda\Exception\UnexpectedResponseException;
use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Status;
use SavageSoftware\ToolboxAgenda\Testing\FakeAgenda;
use SavageSoftware\ToolboxAgenda\Tests\Support\StubTransport;
use SavageSoftware\ToolboxAgenda\Tests\Support\TestCase;
use SavageSoftware\ToolboxAgenda\Time;

final class ClientTest extends TestCase
{
    private static function at(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone(Client::TIME_ZONE));
    }

    /**
     * The call fails with an ApiException of $code and $status.
     *
     * @param callable(): mixed $call
     */
    private static function refused(callable $call, ErrorCode $code, int $status, string $what = ''): ApiException
    {
        try {
            $call();
        } catch (ApiException $e) {
            self::assertInstanceOf(AgendaException::class, $e);
            self::assertSame($code, $e->errorCode, $what . ': ' . $e->getMessage());
            self::assertTrue($e->is($code));
            self::assertSame($code->value, $e->error);
            self::assertSame($status, $e->status, $what);
            self::assertNotSame('', $e->getMessage());

            return $e;
        }

        self::fail(sprintf('%s: no %s', $what, $code->value));
    }

    private static function booking(Time $time, string $email = 'lars@example.test', string $name = 'Lars Mol'): BookingInput
    {
        return new BookingInput(service: 'knippen', person: $time->person, start: $time->start, name: $name, email: $email);
    }

    public function testTheClientRefusesWhatIsNoKey(): void
    {
        foreach (['', 'shop_sk_123', 'agenda_xx_1', 'agenda_sk_', "agenda_sk_a\r\nb", 'agenda_pk_a b'] as $key) {
            try {
                new Client($key);
                self::fail(sprintf('the client took %s', json_encode($key)));
            } catch (InvalidKeyException $e) {
                self::assertInstanceOf(AgendaException::class, $e);
            }
        }

        self::assertTrue((new Client(' ' . FakeAgenda::SECRET_KEY . "\n"))->isSecret());
        self::assertFalse((new Client(FakeAgenda::PUBLIC_KEY))->isSecret());
    }

    /**
     * The team and its services, in the language asked, the client's own,
     * or the team's.
     */
    public function testServices(): void
    {
        $agenda = self::agenda();
        $client = $this->client($agenda);

        $services = $client->services();
        self::assertSame('Kapsalon Mol', $services->team->name);
        self::assertSame('nl', $services->team->language);
        self::assertSame(24, $services->team->changeHours);
        self::assertSame(FakeAgenda::URL . '/b/kapsalon-mol', $services->team->bookingPage);
        self::assertSame(['advies', 'knippen', 'kleuren'], array_map(static fn ($s): string => $s->id, $services->services));
        self::assertSame('Knippen', $services->services[1]->name);

        $knippen = $services->find('knippen');
        self::assertNotNull($knippen);
        self::assertSame(30, $knippen->minutes);
        self::assertNotNull($knippen->price);
        self::assertSame('32.00', $knippen->price->amount);
        self::assertSame('EUR', $knippen->price->currency);
        self::assertSame(3200, $knippen->price->cents());
        self::assertSame(['anna', 'bram'], array_map(static fn ($p): string => $p->id, $knippen->people));
        self::assertSame('Anna', $knippen->person('anna')?->label);
        self::assertNull($knippen->person('carla'));

        self::assertNull($services->services[0]->price);
        self::assertSame([], $services->services[0]->people);
        self::assertSame(6550, $services->services[2]->price?->cents());
        self::assertNull($services->find('nothing'));

        self::assertSame('Taglio', $client->services('it')->services[1]->name);
        self::assertSame('Haircut', $client->services('en')->services[1]->name);
        self::assertSame('Haircut', $client->withLanguage('en')->services()->services[1]->name);
        self::assertSame('Taglio', $this->client($agenda, language: 'it')->services()->services[1]->name);
        self::assertSame('Knippen', $this->client($agenda, language: 'it')->services('nl')->services[1]->name);
        self::assertSame('Haircut', $client->services('en-GB')->services[1]->name, 'Accept-Language picks the nearest');

        // A team with Danish customers: any language of the team, such as da (HLP-105).
        $agenda->names['knippen']['da'] = 'Herreklip';
        self::assertSame('Herreklip', $client->services('da')->services[1]->name);
        self::assertSame('Herreklip', $client->services('da-DK')->services[1]->name);
        self::assertSame('Kleuren', $client->services('da')->services[2]->name, 'a name the team has not in Danish');
    }

    /**
     * The free times of a service: with someone or with whoever has time,
     * from a day, over days.
     */
    public function testTimes(): void
    {
        $client = $this->client(self::agenda());

        $times = $client->times('knippen', from: self::DAY, days: 1);
        self::assertCount(32, $times, '9 to 17, every half hour, with two people');
        self::assertSame('2026-12-15T08:00:00Z', $times[0]->start->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-12-15T08:30:00Z', $times[0]->end->format('Y-m-d\TH:i:s\Z'));
        self::assertSame(self::DAY, $times[0]->day);
        self::assertSame('09:00', $times[0]->time);
        self::assertSame(['anna', 'Anna'], [$times[0]->person, $times[0]->label]);
        self::assertSame(['bram', '09:00'], [$times[1]->person, $times[1]->time]);
        self::assertSame('16:30', $times[31]->time);

        self::assertCount(16, $client->times('knippen', 'anna', self::DAY, 1));
        self::assertCount(14, $client->times('kleuren', null, self::DAY, 1), 'a service of 90 minutes fits from 9:00 to 15:30');
        self::assertCount(32, $client->times('knippen', from: self::at(self::DAY . ' 23:30'), days: 1), 'a time is a day of the team');
        self::assertCount(0, $client->times('knippen', from: '2026-12-20', days: 1), 'closed on Sunday');
        self::assertCount(32 * 6, $client->times('knippen', from: '2026-12-15', days: 7));
        self::assertCount(32 * 12, $client->times('knippen'), 'from today, 14 days');
        self::assertCount(32, $client->times('knippen', from: '2026-01-01', days: 1), 'a day past is today');

        self::refused(static fn () => $client->times('nothing'), ErrorCode::NOT_FOUND, 404, 'no such service');
        self::refused(static fn () => $client->times('kleuren', 'bram'), ErrorCode::NOT_FOUND, 404, 'no such person of the service');

        foreach ([static fn () => $client->times('knippen', from: '15-12-2026'), static fn () => $client->times('knippen', days: 0), static fn () => $client->times('knippen', days: 71)] as $i => $wrong) {
            try {
                $wrong();
                self::fail(sprintf('wrong argument %d', $i));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Booking, the appointment by its code, moving and cancelling it; and
     * what is refused on the way.
     */
    public function testBookMoveAndCancel(): void
    {
        $agenda = self::agenda();
        $client = $this->client($agenda);
        $times = $client->times('knippen', 'anna', self::DAY, 1);

        $booked = $client->book(self::booking($times[0]), 'en');
        self::assertNotSame('', $booked->code);
        self::assertSame([$booked->code], $agenda->codes());

        $a = $booked->appointment;
        self::assertSame(Status::BOOKED, $a->status);
        self::assertFalse($a->isCancelled());
        self::assertSame('knippen', $a->service);
        self::assertSame('Haircut', $a->serviceName);
        self::assertSame(['anna', 'Anna'], [$a->person, $a->label]);
        self::assertEquals($times[0]->start, $a->start);
        self::assertEquals($times[0]->end, $a->end);
        self::assertSame([self::DAY, '09:00'], [$a->day, $a->time]);
        self::assertEquals(self::at('2026-12-14 09:00'), $a->changeableUntil);
        self::assertSame(FakeAgenda::URL . '/b/kapsalon-mol/a/' . $booked->code, $a->manageUrl);

        // Booked twice: taken, with the next free times of the person.
        $e = self::refused(static fn () => $client->book(self::booking($times[0], 'other@example.test')), ErrorCode::TAKEN, 409, 'taken');
        self::assertSame('Net bezet: kies een andere tijd.', $e->getMessage());
        self::assertSame(['09:30', '10:00', '10:30'], array_map(static fn (Time $t): string => $t->time, $e->next));
        self::assertSame(['anna'], array_values(array_unique(array_map(static fn (Time $t): string => $t->person, $e->next))));
        self::assertCount(15, $client->times('knippen', 'anna', self::DAY, 1));

        // Not a free time at all.
        $e = self::refused(static fn () => $client->book(self::booking($times[0])->with(start: self::at(self::DAY . ' 09:10'))), ErrorCode::TAKEN, 409, 'no free time');
        self::assertSame('09:30', $e->next[0]->time);

        self::refused(static fn () => $client->book(self::booking($times[0])->with(service: 'nothing')), ErrorCode::NOT_FOUND, 404, 'no such service');

        $current = $client->appointment($booked->code, 'it');
        self::assertSame('Taglio', $current->serviceName);
        self::assertSame($a->id, $current->id);
        self::assertSame('09:00', $current->time);
        self::assertSame('09:00', $client->appointment(" {$booked->code}\n")->time, 'a code is trimmed');

        self::refused(static fn () => $client->appointment('no-such-code'), ErrorCode::NOT_FOUND, 404, 'no such code');

        // A code HTTP cannot carry is no code: the client sends none (which
        // the contract has as required), and Agenda finds no appointment.
        $unchecked = $agenda->client();
        self::refused(static fn () => $unchecked->appointment(''), ErrorCode::NOT_FOUND, 404, 'no code');
        self::refused(static fn () => $unchecked->appointment("{$booked->code}\r\nX-Evil: 1"), ErrorCode::NOT_FOUND, 404, 'a code HTTP cannot carry');


        // Moving: to a free time, onto another's time, or onto its own.
        $moved = $client->move($booked->code, $times[2]->start);
        self::assertSame('10:00', $moved->time);
        self::assertEquals(self::at('2026-12-14 10:00'), $moved->changeableUntil);
        self::assertSame($a->id, $moved->id);

        $other = $client->book(self::booking($times[4], 'other@example.test', 'Mia'));
        $e = self::refused(static fn () => $client->move($booked->code, $times[4]->start), ErrorCode::TAKEN, 409, 'moved onto another');
        self::assertSame(['11:30', '12:00', '12:30'], array_map(static fn (Time $t): string => $t->time, $e->next));

        self::assertSame('09:30', $client->move($booked->code, $times[1]->start)->time);
        self::assertSame('09:30', $client->move($booked->code, $times[1]->start)->time, 'its own time is free for itself');
        self::refused(static fn () => $client->move('no-such-code', $times[1]->start), ErrorCode::NOT_FOUND, 404, 'move no such code');

        // Cancelling: once.
        $cancelled = $client->cancel($booked->code);
        self::assertSame(Status::CANCELLED, $cancelled->status);
        self::assertTrue($cancelled->isCancelled());
        self::assertSame(Status::CANCELLED, $client->appointment($booked->code)->status);

        $e = self::refused(static fn () => $client->cancel($booked->code, 'it'), ErrorCode::CANCELLED, 409, 'cancelled twice');
        self::assertSame('Questo appuntamento è già disdetto.', $e->getMessage());
        self::refused(static fn () => $client->move($booked->code, $times[3]->start), ErrorCode::CANCELLED, 409, 'moved when cancelled');
        self::refused(static fn () => $client->cancel('no-such-code'), ErrorCode::NOT_FOUND, 404, 'cancel no such code');

        // Its time is free again.
        self::assertSame('09:30', $client->book(self::booking($times[1], 'third@example.test'))->appointment->time);
        self::assertSame(Status::BOOKED, $client->appointment($other->code)->status);
    }

    /**
     * Moving or cancelling after the team's hours before is too late.
     */
    public function testTooLate(): void
    {
        $agenda = self::agenda();
        $client = $this->client($agenda);
        $times = $client->times('knippen', 'bram', self::DAY, 1);
        $booked = $client->book(self::booking($times[0]));

        $agenda->now = static fn (): DateTimeImmutable => self::at('2026-12-14 09:01');

        $e = self::refused(static fn () => $client->move($booked->code, $times[5]->start, 'en'), ErrorCode::TOO_LATE, 409, 'move');
        self::assertSame('Moving or cancelling online is possible until 24 hours before. Call +31 30 123 4567.', $e->getMessage());

        $e = self::refused(static fn () => $client->cancel($booked->code, 'it'), ErrorCode::TOO_LATE, 409, 'cancel');
        self::assertSame('Spostare o disdire online è possibile fino a 24 ore prima. Chiama il +31 30 123 4567.', $e->getMessage());

        self::assertSame(Status::BOOKED, $client->appointment($booked->code)->status);
    }

    /**
     * What is wrong with the customer, per field, in the language asked.
     */
    public function testInvalid(): void
    {
        $client = $this->client(self::agenda());
        $time = $client->times('knippen', from: self::DAY, days: 1)[0];

        $e = self::refused(static fn () => $client->book(self::booking($time, 'nope'), 'it'), ErrorCode::INVALID, 422, 'nope');
        self::assertSame('Non tutto è corretto; vedi ogni campo.', $e->getMessage());
        self::assertSame(['email' => 'Un indirizzo email come nome@esempio.it.'], $e->fields);
        self::assertSame([], $e->next);

        $e = self::refused(static fn () => $client->book(self::booking($time, '', ' '), 'en'), ErrorCode::INVALID, 422, 'empty');
        self::assertSame('Not everything is right; see each field.', $e->getMessage());
        self::assertSame(['name' => 'Fill in your name.', 'email' => 'Fill in your email address; the confirmation goes there.'], $e->fields);

        $e = self::refused(static fn () => $client->book(self::booking($time, 'nope')), ErrorCode::INVALID, 422, "the team's language");
        self::assertSame('Niet alles klopt; zie per veld.', $e->getMessage());
    }

    /**
     * The key and the team: a wrong key, a public key from a server or a
     * site not of the team, a secret key from a browser, a team that takes
     * no appointments or whose access ended, too many requests, and work
     * that fails.
     */
    public function testRefusals(): void
    {
        $agenda = self::agenda();

        $e = self::refused(fn () => $this->client($agenda, 'agenda_sk_wrong')->services('en'), ErrorCode::BAD_KEY, 401, 'a wrong key');
        self::assertSame('The key is not right, or was revoked. Send it as Authorization: Bearer …', $e->getMessage());

        // The client never sends an Origin: a public key from a server is
        // refused.
        self::refused(fn () => $this->client($agenda, FakeAgenda::PUBLIC_KEY)->services(), ErrorCode::ORIGIN, 403, 'a public key from a server');

        // As a browser sends them.
        $browser = static fn (string $key, string $origin): Response => $agenda->send(new Request('GET', FakeAgenda::BASE_URL . '/services?lang=en', [
            'Authorization' => 'Bearer ' . $key,
            'Origin' => $origin,
        ]));

        self::assertSame(200, $browser(FakeAgenda::PUBLIC_KEY, 'https://kapsalon.test')->status);
        self::refused(static fn () => throw ApiException::fromResponse($browser(FakeAgenda::PUBLIC_KEY, 'https://elsewhere.test')), ErrorCode::ORIGIN, 403, 'another site');
        self::refused(static fn () => throw ApiException::fromResponse($browser(FakeAgenda::SECRET_KEY, 'https://kapsalon.test')), ErrorCode::SECRET_IN_BROWSER, 403, 'a secret key in a browser');

        $client = $this->client($agenda);

        $agenda->enabled = false;
        $e = self::refused(static fn () => $client->services('it'), ErrorCode::OFF, 403, 'off');
        self::assertSame('Questo team non accetta appuntamenti.', $e->getMessage());
        $agenda->enabled = true;

        $agenda->active = false;
        self::refused(static fn () => $client->times('knippen'), ErrorCode::ENDED, 403, 'ended');
        $agenda->active = true;

        $agenda->tooMany = true;
        $e = self::refused(static fn () => $client->services(), ErrorCode::TOO_MANY, 429, 'too many');
        self::assertSame(60, $e->retryAfter);
        $agenda->tooMany = false;

        $agenda->failing = true;
        $e = self::refused(static fn () => $client->services('en'), ErrorCode::FAILED, 500, 'failed');
        self::assertStringStartsWith('Something went wrong processing this (fake-', $e->getMessage());
        self::assertNull($e->retryAfter);
        $agenda->failing = false;

        self::assertSame('Kapsalon Mol', $client->services()->team->name);
    }

    /**
     * A body Agenda does not understand: bad_json. The client never sends
     * one, so the fake is asked directly.
     */
    public function testBadJson(): void
    {
        $agenda = self::agenda();
        $client = $agenda->client();
        $booked = $client->book(self::booking($client->times('knippen', from: self::DAY, days: 1)[0]));

        $bodies = [
            ['POST', '/appointments', '{"service": "knippen", "colour": "red"}', null],
            ['POST', '/appointments', '[1]', null],
            ['POST', '/appointments', '{"service": 1, "person": "anna", "start": "2026-12-15T08:00:00Z", "name": "x", "email": "x@example.test"}', null],
            ['PUT', '/appointments/current', 'not json', $booked->code],
            ['PUT', '/appointments/current', '{"start": "tomorrow"}', $booked->code],
        ];

        foreach ($bodies as [$method, $path, $body, $code]) {
            $headers = ['Authorization' => 'Bearer ' . FakeAgenda::SECRET_KEY, 'Content-Type' => 'application/json'];
            if ($code !== null) {
                $headers[Client::CODE_HEADER] = $code;
            }

            $response = $agenda->send(new Request($method, FakeAgenda::BASE_URL . $path . '?lang=en', $headers, $body));
            $e = self::refused(static fn () => throw ApiException::fromResponse($response), ErrorCode::BAD_JSON, 400, $body);
            self::assertStringStartsWith('This is no JSON Agenda understands: ', $e->getMessage());
        }
    }

    /**
     * The key, the language (lang and Accept-Language), the code, the
     * User-Agent, the body; never an Origin.
     */
    public function testWhatTheClientSends(): void
    {
        $appointment = '{"id": "apt_1", "status": "booked", "service": "knippen", "service_name": "Knippen", "person": "anna", "label": "Anna",'
            . ' "start": "2026-12-15T08:00:00Z", "end": "2026-12-15T08:30:00Z", "day": "2026-12-15", "time": "09:00", "changeable_until": "2026-12-14T08:00:00Z"}';
        $stub = new StubTransport(static fn (Request $r): Response => $r->method === 'POST'
            ? new Response(201, ['Content-Type' => 'application/json'], '{"appointment": ' . $appointment . ', "code": "c0de"}')
            : new Response(200, ['Content-Type' => 'application/json'], '{"appointment": ' . $appointment . '}'));
        $checking = $this->checked($stub, 'https://agenda.example.test/api/v1/booking');

        $client = new Client(FakeAgenda::SECRET_KEY, 'https://agenda.example.test/api/v1/booking/', $checking, userAgent: 'test-site/1');
        $client->appointment('c0de');

        $request = $stub->last();
        self::assertSame('GET', $request->method);
        self::assertSame('https://agenda.example.test/api/v1/booking/appointments/current', $request->url);
        self::assertSame('Bearer ' . FakeAgenda::SECRET_KEY, $request->header('Authorization'));
        self::assertSame('c0de', $request->header('Agenda-Booking'));
        self::assertSame('test-site/1 toolbox-agenda-php/' . Client::VERSION, $request->header('User-Agent'));
        self::assertSame('application/json', $request->header('Accept'));
        self::assertSame('', $request->header('Accept-Language'));
        self::assertSame('', $request->header('Origin'));
        self::assertSame('', $request->header('Content-Type'));
        self::assertNull($request->body);

        $client->appointment('c0de', 'en');
        self::assertSame('https://agenda.example.test/api/v1/booking/appointments/current?lang=en', $stub->last()->url);
        self::assertSame('en', $stub->last()->header('Accept-Language'));

        $italian = $client->withLanguage('IT');
        $italian->cancel('c0de');
        self::assertSame('DELETE', $stub->last()->method);
        self::assertSame(['lang' => 'it'], $stub->last()->query());
        self::assertSame('IT', $stub->last()->header('Accept-Language'));
        self::assertSame('test-site/1 toolbox-agenda-php/' . Client::VERSION, $stub->last()->header('User-Agent'));

        $italian->appointment('c0de', 'nl');
        self::assertSame(['lang' => 'nl'], $stub->last()->query());

        // Any language of the team goes as lang too, such as Danish (HLP-105).
        $client->appointment('c0de', 'da');
        self::assertSame(['lang' => 'da'], $stub->last()->query());
        self::assertSame('da', $stub->last()->header('Accept-Language'));

        // A tag with a region goes as Accept-Language only, so the API picks
        // the nearest.
        $client->appointment('c0de', 'de-CH');
        self::assertSame([], $stub->last()->query());
        self::assertSame('de-CH', $stub->last()->header('Accept-Language'));

        $client->appointment('c0de', "it\r\nX-Evil: 1");
        self::assertSame([], $stub->last()->query());
        self::assertSame('', $stub->last()->header('Accept-Language'), 'a language HTTP cannot carry is not sent');

        $client->move('c0de', new DateTimeImmutable('2026-12-15 10:30:00.250', new DateTimeZone(Client::TIME_ZONE)), 'it');
        self::assertSame('PUT', $stub->last()->method);
        self::assertSame('{"start":"2026-12-15T09:30:00.25Z"}', $stub->last()->body);
        self::assertSame('application/json', $stub->last()->header('Content-Type'));
        self::assertSame('c0de', $stub->last()->header('Agenda-Booking'));

        $booked = $client->book(new BookingInput('knippen', 'anna', self::at(self::DAY . ' 09:00'), 'Caffè Nero', 'nero@example.test', '+39 06 1234'));
        self::assertSame('c0de', $booked->code);
        self::assertSame('POST', $stub->last()->method);
        self::assertSame('https://agenda.example.test/api/v1/booking/appointments', $stub->last()->url);
        self::assertSame('', $stub->last()->header('Agenda-Booking'));
        self::assertSame('{"service":"knippen","person":"anna","start":"2026-12-15T08:00:00Z","name":"Caffè Nero","email":"nero@example.test","phone":"+39 06 1234"}', $stub->last()->body);

        $client->book(new BookingInput('knippen', 'anna', self::at(self::DAY . ' 09:00'), 'Lars', 'lars@example.test'));
        self::assertSame('{"service":"knippen","person":"anna","start":"2026-12-15T08:00:00Z","name":"Lars","email":"lars@example.test"}', $stub->last()->body, 'no phone, no field');

        $stub = new StubTransport(static fn (Request $r): Response => new Response(200, ['Content-Type' => 'application/json'], '{"times": []}'));
        $client = new Client(FakeAgenda::SECRET_KEY, 'https://agenda.example.test/api/v1/booking', $this->checked($stub, 'https://agenda.example.test/api/v1/booking'), 'it');

        self::assertSame([], $client->times('knip pen&x', 'anna/1', self::DAY, 3));
        self::assertSame('https://agenda.example.test/api/v1/booking/times?service=knip%20pen%26x&person=anna%2F1&from=2026-12-15&days=3&lang=it', $stub->last()->url);
        self::assertSame('it', $stub->last()->header('Accept-Language'));

        $client->times('knippen', '', null, null, 'en');
        self::assertSame('https://agenda.example.test/api/v1/booking/times?service=knippen&lang=en', $stub->last()->url);
    }

    /**
     * An answer that is no JSON of the API still becomes an ApiException,
     * with the wait of Retry-After; an error this client does not know yet
     * keeps its code as it came.
     */
    public function testErrorsThatAreNotJson(): void
    {
        $stub = new StubTransport(static fn (Request $r): Response => new Response(429, ['Retry-After' => '60', 'Content-Type' => 'text/plain; charset=utf-8'], "slow down\n"));

        try {
            (new Client(FakeAgenda::SECRET_KEY, transport: $stub))->services();
            self::fail('a 429');
        } catch (ApiException $e) {
            self::assertSame(429, $e->status);
            self::assertNull($e->errorCode);
            self::assertSame('', $e->error);
            self::assertSame(60, $e->retryAfter);
            self::assertSame('slow down', $e->getMessage());
        }

        $stub = new StubTransport(static fn (Request $r): Response => new Response(502));

        try {
            (new Client(FakeAgenda::SECRET_KEY, transport: $stub))->services();
            self::fail('a 502');
        } catch (ApiException $e) {
            self::assertSame('HTTP 502', $e->getMessage());
            self::assertNull($e->retryAfter);
        }

        $stub = new StubTransport(static fn (Request $r): Response => new Response(409, ['Content-Type' => 'application/json'], '{"error": "brand_new", "message": "Something new.", "next": [{"start": "never"}, 3]}'));

        try {
            (new Client(FakeAgenda::SECRET_KEY, transport: $stub))->cancel('c');
            self::fail('a 409');
        } catch (ApiException $e) {
            self::assertNull($e->errorCode);
            self::assertSame('brand_new', $e->error);
            self::assertSame('Something new.', $e->getMessage());
            self::assertSame([], $e->next, 'a time that is not the contract\'s is left out');
        }
    }

    /**
     * An answer the API took but that is no JSON of it, or not what the
     * contract says, is an UnexpectedResponseException.
     */
    public function testAnswersThatAreNotTheContracts(): void
    {
        $team = '{"name": "n", "phone": "p", "language": "nl", "change_hours": 24, "booking_page": "https://a.test/b/x"}';
        $answers = [
            'not JSON' => [new Response(200, ['Content-Type' => 'text/html'], '<html>'), 'no JSON of the API'],
            'a list' => [new Response(200, ['Content-Type' => 'application/json'], '[1, 2]'), 'no object of the API'],
            'a field missing' => [new Response(200, [], '{"team": ' . $team . '}'), 'Services.services is missing'],
            'a field of another type' => [new Response(200, [], '{"team": ' . $team . ', "services": [{"id": "a", "name": "A", "minutes": "30", "price": null, "people": []}]}'), 'Service.minutes is no integer'],
            'a price missing' => [new Response(200, [], '{"team": ' . $team . ', "services": [{"id": "a", "name": "A", "minutes": 30, "people": []}]}'), 'Service.price is missing'],
        ];

        foreach ($answers as $what => [$response, $message]) {
            $client = new Client(FakeAgenda::SECRET_KEY, transport: new StubTransport(static fn (Request $r): Response => $response));

            try {
                $client->services();
                self::fail($what);
            } catch (UnexpectedResponseException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $what);
            }
        }

        $client = new Client(FakeAgenda::SECRET_KEY, transport: new StubTransport(static fn (Request $r): Response => new Response(200, [], '{"times": [{"start": "15 December", "end": "x", "day": "d", "time": "t", "person": "p", "label": "l"}]}')));

        try {
            $client->times('knippen');
            self::fail('a time that is no time');
        } catch (UnexpectedResponseException $e) {
            self::assertStringContainsString('Time.start is no RFC 3339 time', $e->getMessage());
        }

        // A field the contract does not know yet is no problem.
        $client = new Client(FakeAgenda::SECRET_KEY, transport: new StubTransport(static fn (Request $r): Response => new Response(200, [], '{"team": ' . $team . ', "services": [], "new": {}}')));
        self::assertSame([], $client->services()->services);
    }
}
