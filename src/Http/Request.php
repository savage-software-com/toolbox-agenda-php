<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Http;

use InvalidArgumentException;

/**
 * A request to the API.
 */
final class Request
{
    /**
     * @param string                $method  GET, POST, PUT or DELETE
     * @param string                $url     the whole address, with the query
     * @param array<string, string> $headers by name
     * @param string|null           $body    JSON, or null for none
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly ?string $body = null,
    ) {
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+$/', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException(sprintf('Agenda: the header %s is not one HTTP can send', $name));
            }
        }
    }

    /**
     * The value of a header, whatever the case of its name, or ''.
     */
    public function header(string $name): string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    /**
     * The path of the address, without the query.
     */
    public function path(): string
    {
        $path = parse_url($this->url, PHP_URL_PATH);

        return is_string($path) ? $path : '/';
    }

    /**
     * The query of the address, decoded.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $query = parse_url($this->url, PHP_URL_QUERY);
        if (!is_string($query)) {
            return [];
        }

        parse_str($query, $values);

        $strings = [];
        foreach ($values as $name => $value) {
            if (is_string($value)) {
                $strings[(string) $name] = $value;
            }
        }

        return $strings;
    }
}
