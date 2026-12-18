<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * A booked appointment (Client::book), and the code of its link.
 */
final class Booked implements JsonSerializable
{
    /**
     * @param string $code the code of the customer's own appointment: give it to the customer, or
     *                     keep it with them, for Client::appointment, move and cancel; Agenda
     *                     keeps only its hash
     */
    public function __construct(
        public readonly Appointment $appointment,
        public readonly string $code,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Booked');

        return new self(appointment: Appointment::fromArray($f->object('appointment')), code: $f->string('code'));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['appointment' => $this->appointment, 'code' => $this->code];
    }
}
