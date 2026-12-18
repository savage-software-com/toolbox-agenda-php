<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use DateTimeImmutable;
use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;
use SavageSoftware\ToolboxAgenda\Internal\Json;

/**
 * A free time of a service, with one person: book it with its $start and
 * $person.
 */
final class Time implements JsonSerializable
{
    /**
     * @param DateTimeImmutable $start  in UTC
     * @param DateTimeImmutable $end    in UTC: when the service ends
     * @param string            $day    YYYY-MM-DD in the team's time (Europe/Amsterdam)
     * @param string            $time   HH:MM in the team's time, such as 10:30
     * @param string            $person the id of the person
     * @param string            $label  the name customers see of the person
     */
    public function __construct(
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly string $day,
        public readonly string $time,
        public readonly string $person,
        public readonly string $label,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Time');

        return new self(
            start: $f->time('start'),
            end: $f->time('end'),
            day: $f->string('day'),
            time: $f->string('time'),
            person: $f->string('person'),
            label: $f->string('label'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'start' => Json::time($this->start),
            'end' => Json::time($this->end),
            'day' => $this->day,
            'time' => $this->time,
            'person' => $this->person,
            'label' => $this->label,
        ];
    }
}
