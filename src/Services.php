<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

use JsonSerializable;
use SavageSoftware\ToolboxAgenda\Internal\Fields;

/**
 * The team, and its services with who does them (Client::services).
 */
final class Services implements JsonSerializable
{
    /**
     * @param list<Service> $services
     */
    public function __construct(
        public readonly Team $team,
        public readonly array $services = [],
    ) {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $f = Fields::of($data, 'Services');

        return new self(
            team: Team::fromArray($f->object('team')),
            services: array_map(Service::fromArray(...), $f->objects('services')),
        );
    }

    /**
     * The service with $id, or null.
     */
    public function find(string $id): ?Service
    {
        foreach ($this->services as $service) {
            if ($service->id === $id) {
                return $service;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return ['team' => $this->team, 'services' => $this->services];
    }
}
