<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * A service of the team, with who does it.
 */
final class Service implements JsonSerializable
{
    /**
     * @param string       $name    in the language asked
     * @param int          $minutes how long it takes
     * @param Price|null   $price   null when the team shows no price
     * @param list<Person> $people  who does it; book a time with one of them
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly int $minutes,
        public readonly ?Price $price = null,
        public readonly array $people = [],
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Service');

        if (!array_key_exists('price', $data)) {
            throw new Exception\UnexpectedResponseException('Agenda: Service.price is missing');
        }

        $price = $f->optionalObject('price');

        return new self(
            id: $f->string('id'),
            name: $f->string('name'),
            minutes: $f->int('minutes'),
            price: $price === null ? null : Price::fromArray($price),
            people: array_map(Person::fromArray(...), $f->objects('people')),
        );
    }

    /**
     * The person of the service with $id, or null.
     */
    public function person(string $id): ?Person
    {
        foreach ($this->people as $person) {
            if ($person->id === $id) {
                return $person;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'minutes' => $this->minutes,
            'price' => $this->price,
            'people' => $this->people,
        ];
    }
}
