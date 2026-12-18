<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Http;

/**
 * An answer of the API.
 */
final class Response
{
    /**
     * @var array<string, string> by name in lower case
     */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers by name, in any case
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = '',
    ) {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }

        $this->headers = $lower;
    }

    /**
     * The value of a header, whatever the case of its name, or ''.
     */
    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * The media type of the body, such as application/json, without its
     * parameters.
     */
    public function mediaType(): string
    {
        return strtolower(trim(explode(';', $this->header('Content-Type'))[0]));
    }
}
