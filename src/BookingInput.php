<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use DateTimeInterface;
use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;
use SavageSoftware\ToolboxAgenda\Internal\Json;

/**
 * An appointment to book (Client::book): a free time (Time::$start and
 * Time::$person) of a service, and the customer. Use named arguments:
 *
 *     new BookingInput(service: $service->id, person: $time->person, start: $time->start, name: 'Lars Mol', email: 'lars@example.com')
 */
final class BookingInput implements JsonSerializable
{
    /**
     * @param string $person the person of the free time chosen
     * @param string $email  where the confirmation goes, with the link to move or cancel
     * @param string $phone  '' for none
     */
    public function __construct(
        public readonly string $service,
        public readonly string $person,
        public readonly DateTimeInterface $start,
        public readonly string $name,
        public readonly string $email,
        public readonly string $phone = '',
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'BookingInput');

        return new self(
            service: $f->string('service'),
            person: $f->string('person'),
            start: $f->time('start'),
            name: $f->string('name'),
            email: $f->string('email'),
            phone: $f->string('phone', false),
        );
    }

    /**
     * A copy with other values; the others stay.
     */
    public function with(
        ?string $service = null,
        ?string $person = null,
        ?DateTimeInterface $start = null,
        ?string $name = null,
        ?string $email = null,
        ?string $phone = null,
    ): self {
        return new self(
            $service ?? $this->service,
            $person ?? $this->person,
            $start ?? $this->start,
            $name ?? $this->name,
            $email ?? $this->email,
            $phone ?? $this->phone,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return Json::object([
            'service' => $this->service,
            'person' => $this->person,
            'start' => Json::time($this->start),
            'name' => $this->name,
            'email' => $this->email,
        ], ['phone' => $this->phone]);
    }
}
