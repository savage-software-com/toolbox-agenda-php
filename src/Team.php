<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * The team of the key: who customers book with.
 */
final class Team implements JsonSerializable
{
    /**
     * @param string $language    the team's own language: a Language constant
     * @param int    $changeHours until how many hours before a customer moves or cancels online
     * @param string $bookingPage the team's booking page at Agenda
     */
    public function __construct(
        public readonly string $name,
        public readonly string $phone,
        public readonly string $language,
        public readonly int $changeHours,
        public readonly string $bookingPage,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Team');

        return new self(
            name: $f->string('name'),
            phone: $f->string('phone'),
            language: $f->string('language'),
            changeHours: $f->int('change_hours'),
            bookingPage: $f->string('booking_page'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name,
            'phone' => $this->phone,
            'language' => $this->language,
            'change_hours' => $this->changeHours,
            'booking_page' => $this->bookingPage,
        ];
    }
}
