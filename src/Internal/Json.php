<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use stdClass;

/**
 * Writes values as the API has them in JSON.
 *
 * @internal
 */
final class Json
{
    private function __construct()
    {
    }

    /**
     * The fields of an object: the required ones always, the optional ones
     * only when they are not their zero value ('', 0, false, [], null), as
     * Agenda leaves them out.
     *
     * @param array<string, mixed> $required
     * @param array<string, mixed> $optional
     *
     * @return array<string, mixed>
     */
    public static function object(array $required, array $optional = []): array
    {
        foreach ($optional as $name => $value) {
            if ($value !== '' && $value !== 0 && $value !== false && $value !== [] && $value !== null) {
                $required[$name] = $value;
            }
        }

        return $required;
    }

    /**
     * A map, which stays a JSON object when it is empty.
     *
     * @param array<array-key, mixed> $map
     *
     * @return array<array-key, mixed>|stdClass
     */
    public static function map(array $map): array|stdClass
    {
        return $map === [] ? new stdClass() : $map;
    }

    /**
     * A time in RFC 3339, in UTC, with its fraction of a second when it has
     * one: 2026-12-01T10:00:00Z, 2026-12-01T10:00:00.25Z.
     */
    public static function time(?DateTimeInterface $time): ?string
    {
        if ($time === null) {
            return null;
        }

        $utc = DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'));
        $fraction = rtrim($utc->format('u'), '0');

        return $utc->format('Y-m-d\TH:i:s') . ($fraction === '' ? '' : '.' . $fraction) . 'Z';
    }

    /**
     * Parses a time in RFC 3339, also with nanoseconds (Go writes them),
     * which PHP keeps to the microsecond.
     */
    public static function parseTime(string $value): ?DateTimeImmutable
    {
        $pattern = '/^(\d{4}-\d{2}-\d{2})[Tt](\d{2}:\d{2}:\d{2})(?:\.(\d+))?([Zz]|[+-]\d{2}:\d{2})$/';
        if (preg_match($pattern, $value, $m) !== 1) {
            return null;
        }

        $fraction = substr(str_pad($m[3], 6, '0'), 0, 6);
        $zone = strtoupper($m[4]) === 'Z' ? '+00:00' : $m[4];

        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', sprintf('%sT%s.%s%s', $m[1], $m[2], $fraction, $zone));
        if ($time === false) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $time;
    }

    /**
     * @param array<array-key, mixed>|\JsonSerializable $value
     */
    public static function encode(array|\JsonSerializable $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
