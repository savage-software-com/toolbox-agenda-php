<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use DateTimeImmutable;
use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;
use SavageSoftware\ToolboxAgenda\Internal\Json;

/**
 * An appointment, as its customer sees it.
 */
final class Appointment implements JsonSerializable
{
    /**
     * @param string            $status          Status::BOOKED or Status::CANCELLED
     * @param string            $service         the id of the service
     * @param string            $serviceName     the service's name in the language asked
     * @param string            $person          the id of the person
     * @param string            $label           the name customers see of the person
     * @param DateTimeImmutable $start           in UTC
     * @param DateTimeImmutable $end             in UTC
     * @param string            $day             YYYY-MM-DD in the team's time
     * @param string            $time            HH:MM in the team's time
     * @param DateTimeImmutable $changeableUntil until when the customer moves or cancels it online
     * @param string            $manageUrl       the appointment's own page at Agenda; '' when the answer has none
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly string $service,
        public readonly string $serviceName,
        public readonly string $person,
        public readonly string $label,
        public readonly DateTimeImmutable $start,
        public readonly DateTimeImmutable $end,
        public readonly string $day,
        public readonly string $time,
        public readonly DateTimeImmutable $changeableUntil,
        public readonly string $manageUrl = '',
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Appointment');

        return new self(
            id: $f->string('id'),
            status: $f->string('status'),
            service: $f->string('service'),
            serviceName: $f->string('service_name'),
            person: $f->string('person'),
            label: $f->string('label'),
            start: $f->time('start'),
            end: $f->time('end'),
            day: $f->string('day'),
            time: $f->string('time'),
            changeableUntil: $f->time('changeable_until'),
            manageUrl: $f->string('manage_url', false),
        );
    }

    /**
     * Whether it is cancelled.
     */
    public function isCancelled(): bool
    {
        return $this->status === Status::CANCELLED;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return Json::object([
            'id' => $this->id,
            'status' => $this->status,
            'service' => $this->service,
            'service_name' => $this->serviceName,
            'person' => $this->person,
            'label' => $this->label,
            'start' => Json::time($this->start),
            'end' => Json::time($this->end),
            'day' => $this->day,
            'time' => $this->time,
            'changeable_until' => Json::time($this->changeableUntil),
        ], ['manage_url' => $this->manageUrl]);
    }
}
