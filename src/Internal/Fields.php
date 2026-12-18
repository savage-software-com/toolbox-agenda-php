<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Internal;

use DateTimeImmutable;
use DateTimeZone;
use SavageSoftware\ToolboxAgenda\Exception\UnexpectedResponseException;

/**
 * Reads the fields of one object of the API, as decoded by json_decode(…,
 * true). A required field must be there with its type; an optional one that
 * is absent (or null) is its zero value: '', 0, false, [] or null. Fields the
 * contract does not know yet are ignored, so a newer Agenda does not break an
 * older client.
 *
 * @internal
 */
final class Fields
{
    /**
     * @param array<array-key, mixed> $data
     */
    private function __construct(private readonly array $data, private readonly string $schema)
    {
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data, string $schema): self
    {
        if ($data !== [] && array_is_list($data)) {
            throw new UnexpectedResponseException(sprintf('Agenda: %s is a list, not an object of the API', $schema));
        }

        return new self($data, $schema);
    }

    private function value(string $name, bool $required): mixed
    {
        $value = $this->data[$name] ?? null;
        if ($value === null && $required) {
            throw $this->wrong($name, 'is missing');
        }

        return $value;
    }

    private function wrong(string $name, string $what): UnexpectedResponseException
    {
        return new UnexpectedResponseException(sprintf('Agenda: %s.%s %s', $this->schema, $name, $what));
    }

    public function string(string $name, bool $required = true): string
    {
        $value = $this->value($name, $required) ?? '';
        if (!is_string($value)) {
            throw $this->wrong($name, 'is no string');
        }

        return $value;
    }

    public function int(string $name, bool $required = true): int
    {
        $value = $this->value($name, $required) ?? 0;
        if (!is_int($value)) {
            throw $this->wrong($name, 'is no integer');
        }

        return $value;
    }

    public function bool(string $name, bool $required = true): bool
    {
        $value = $this->value($name, $required) ?? false;
        if (!is_bool($value)) {
            throw $this->wrong($name, 'is no boolean');
        }

        return $value;
    }

    public function time(string $name): DateTimeImmutable
    {
        $time = $this->optionalTime($name);
        if ($time === null) {
            throw $this->wrong($name, 'is missing');
        }

        return $time;
    }

    public function optionalTime(string $name): ?DateTimeImmutable
    {
        $value = $this->value($name, false);
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw $this->wrong($name, 'is no time');
        }

        $time = Json::parseTime($value);
        if ($time === null) {
            throw $this->wrong($name, sprintf('is no RFC 3339 time: "%s"', $value));
        }

        return $time->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * An object in the object.
     *
     * @return array<array-key, mixed>
     */
    public function object(string $name): array
    {
        $value = $this->optionalObject($name);
        if ($value === null) {
            throw $this->wrong($name, 'is missing');
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function optionalObject(string $name): ?array
    {
        $value = $this->value($name, false);
        if ($value === null) {
            return null;
        }

        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw $this->wrong($name, 'is no object');
        }

        return $value;
    }

    /**
     * A list of objects.
     *
     * @return list<array<array-key, mixed>>
     */
    public function objects(string $name, bool $required = true): array
    {
        $list = [];
        foreach ($this->list($name, $required) as $i => $item) {
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw $this->wrong(sprintf('%s[%d]', $name, $i), 'is no object');
            }

            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return list<string>
     */
    public function strings(string $name, bool $required = true): array
    {
        $list = [];
        foreach ($this->list($name, $required) as $i => $item) {
            if (!is_string($item)) {
                throw $this->wrong(sprintf('%s[%d]', $name, $i), 'is no string');
            }

            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return list<mixed>
     */
    private function list(string $name, bool $required): array
    {
        $value = $this->value($name, $required) ?? [];
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->wrong($name, 'is no list');
        }

        return $value;
    }

    /**
     * An object of strings by name.
     *
     * @return array<string, string>
     */
    public function stringMap(string $name, bool $required = true): array
    {
        $map = [];
        foreach ($this->map($name, $required) as $key => $item) {
            if (!is_string($item)) {
                throw $this->wrong(sprintf('%s.%s', $name, $key), 'is no string');
            }

            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * An object of integers by name.
     *
     * @return array<string, int>
     */
    public function intMap(string $name, bool $required = true): array
    {
        $map = [];
        foreach ($this->map($name, $required) as $key => $item) {
            if (!is_int($item)) {
                throw $this->wrong(sprintf('%s.%s', $name, $key), 'is no integer');
            }

            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function map(string $name, bool $required): array
    {
        if ($required) {
            return $this->object($name);
        }

        return $this->optionalObject($name) ?? [];
    }
}
