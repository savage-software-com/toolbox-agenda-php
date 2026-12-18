<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * Someone of the team who does a service.
 */
final class Person implements JsonSerializable
{
    /**
     * @param string $label the name customers see
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Person');

        return new self(id: $f->string('id'), label: $f->string('label'));
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['id' => $this->id, 'label' => $this->label];
    }
}
