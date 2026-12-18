<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests\Support;

use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use stdClass;

/**
 * The contract, openapi.json, which is Agenda's own: the client's classes and
 * methods must follow it, and every answer the tests get, from FakeAgenda or
 * from a real Agenda, is checked against it.
 */
final class Contract
{
    private static ?self $loaded = null;

    /**
     * @param array<array-key, mixed> $doc
     */
    private function __construct(private readonly array $doc)
    {
    }

    public static function file(): string
    {
        return dirname(__DIR__, 2) . '/openapi.json';
    }

    public static function load(): self
    {
        if (self::$loaded === null) {
            $text = file_get_contents(self::file());
            $doc = json_decode((string) $text, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($doc)) {
                throw new \RuntimeException('openapi.json is no object');
            }

            self::$loaded = new self($doc);
        }

        return self::$loaded;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function str(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @return array<array-key, mixed>
     */
    public function doc(): array
    {
        return $this->doc;
    }

    /**
     * The schemas of the components, by name.
     *
     * @return array<string, array<array-key, mixed>>
     */
    public function schemas(): array
    {
        $schemas = [];
        foreach (self::arr(self::arr($this->doc['components'] ?? null)['schemas'] ?? null) as $name => $schema) {
            $schemas[(string) $name] = self::arr($schema);
        }

        return $schemas;
    }

    /**
     * Every operation: its method, path and operationId.
     *
     * @return list<array{method: string, path: string, id: string, operation: array<array-key, mixed>}>
     */
    public function operations(): array
    {
        $list = [];
        foreach (self::arr($this->doc['paths'] ?? null) as $path => $operations) {
            foreach (self::arr($operations) as $method => $operation) {
                $operation = self::arr($operation);
                if (!isset($operation['operationId'])) {
                    continue;
                }

                $list[] = ['method' => strtoupper((string) $method), 'path' => (string) $path, 'id' => self::str($operation['operationId']), 'operation' => $operation];
            }
        }

        return $list;
    }

    /**
     * The operation of a request, or null when the contract has none.
     *
     * @return array{method: string, path: string, id: string, operation: array<array-key, mixed>}|null
     */
    public function operation(string $method, string $path): ?array
    {
        $parts = explode('/', $path);

        foreach ($this->operations() as $operation) {
            $want = explode('/', $operation['path']);
            if ($operation['method'] !== strtoupper($method) || count($want) !== count($parts)) {
                continue;
            }

            $match = true;
            foreach ($want as $i => $part) {
                if (!str_starts_with($part, '{') && $part !== $parts[$i]) {
                    $match = false;
                    break;
                }
            }

            if ($match) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * What is wrong with a request's body.
     *
     * @return list<string>
     */
    public function checkRequest(string $method, string $path, ?string $body): array
    {
        $operation = $this->operation($method, $path);
        if ($operation === null) {
            return [sprintf('contract: %s %s is not in openapi.json', $method, $path)];
        }

        $where = sprintf('contract: the request of %s %s', $method, $operation['path']);
        $requestBody = self::arr($operation['operation']['requestBody'] ?? null);

        if ($requestBody === []) {
            return $body === null ? [] : [sprintf('%s: the contract has no body, the client sent %s', $where, $body)];
        }

        if ($body === null) {
            return ($requestBody['required'] ?? false) === true ? [sprintf('%s: a body is required', $where)] : [];
        }

        $schema = self::arr(self::arr(self::arr($requestBody['content'] ?? null)['application/json'] ?? null)['schema'] ?? null);

        try {
            $value = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [sprintf('%s: not JSON: %s', $where, $e->getMessage())];
        }

        // The shape the client writes, not the formats of what a visitor
        // typed: Agenda answers those per field, in the visitor's language.
        return array_map(static fn (string $p): string => $where . ': ' . $p, $this->validate($schema, $value, '$', false));
    }

    /**
     * What is wrong with an answer.
     *
     * @return list<string>
     */
    public function checkResponse(string $method, string $path, Response $response): array
    {
        $operation = $this->operation($method, $path);
        if ($operation === null) {
            return [sprintf('contract: %s %s is not in openapi.json', $method, $path)];
        }

        $where = sprintf('contract: %s %s → %d', $method, $operation['path'], $response->status);

        $answer = self::arr(self::arr($operation['operation']['responses'] ?? null)[(string) $response->status] ?? null);
        if ($answer === []) {
            return [sprintf('%s: status not in the contract (%s)', $where, $response->body)];
        }

        $answer = $this->resolve($answer, 'responses');

        $content = self::arr($answer['content'] ?? null);
        if ($content === []) {
            return $response->body === '' ? [] : [sprintf('%s: the contract has no body, the API sent %s', $where, $response->body)];
        }

        $kind = $response->mediaType();
        if (!isset($content[$kind])) {
            return [sprintf('%s: media type "%s" not in the contract', $where, $kind)];
        }

        if ($kind !== 'application/json') {
            return [];
        }

        try {
            $value = json_decode($response->body, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [sprintf('%s: not JSON: %s', $where, $e->getMessage())];
        }

        $schema = self::arr(self::arr($content[$kind])['schema'] ?? null);

        return array_map(static fn (string $p): string => $where . ': ' . $p, $this->validate($schema, $value, '$'));
    }

    /**
     * $schema itself when it is a $ref to a component.
     *
     * @param array<array-key, mixed> $schema
     *
     * @return array<array-key, mixed>
     */
    public function resolve(array $schema, string $kind = 'schemas'): array
    {
        while (is_string($schema['$ref'] ?? null)) {
            $name = substr($schema['$ref'], strlen('#/components/' . $kind . '/'));
            $schema = self::arr(self::arr(self::arr($this->doc['components'] ?? null)[$kind] ?? null)[$name] ?? null);
        }

        return $schema;
    }

    /**
     * What is wrong with $value, as json_decode(…, false) gives it, against
     * $schema; with $formats also the format of strings (date, date-time,
     * uri, email).
     *
     * @param array<array-key, mixed> $schema
     *
     * @return list<string>
     */
    public function validate(array $schema, mixed $value, string $where, bool $formats = true): array
    {
        $schema = $this->resolve($schema);
        if ($schema === []) {
            return [$where . ': no schema'];
        }

        $problem = self::validType($schema, $value, $where);
        if ($problem !== null) {
            return [$problem];
        }

        if (isset($schema['oneOf'])) {
            return $this->validOneOf(self::arr($schema['oneOf']), $value, $where, $formats);
        }

        if (isset($schema['enum']) && !in_array($value, self::arr($schema['enum']), true)) {
            return [sprintf('%s: %s is not one of %s', $where, json_encode($value), json_encode($schema['enum']))];
        }

        if (is_string($value)) {
            return $formats ? self::validFormat(self::str($schema['format'] ?? null), $value, $where) : [];
        }

        if (is_array($value)) {
            $problems = [];
            foreach ($value as $i => $item) {
                $problems = [...$problems, ...$this->validate(self::arr($schema['items'] ?? null), $item, sprintf('%s[%d]', $where, $i), $formats)];
            }

            return $problems;
        }

        if ($value instanceof stdClass) {
            return $this->validObject($schema, $value, $where, $formats);
        }

        return [];
    }

    /**
     * What is wrong with $value against alternatives of which exactly one
     * must hold.
     *
     * @param array<array-key, mixed> $alternatives
     *
     * @return list<string>
     */
    private function validOneOf(array $alternatives, mixed $value, string $where, bool $formats): array
    {
        $holds = 0;
        $problems = [];
        foreach ($alternatives as $alternative) {
            $wrong = $this->validate(self::arr($alternative), $value, $where, $formats);
            if ($wrong === []) {
                $holds++;
            }

            $problems = [...$problems, ...$wrong];
        }

        return match ($holds) {
            1 => [],
            0 => $problems,
            default => [sprintf('%s: more than one of oneOf holds', $where)],
        };
    }

    /**
     * What is wrong with the parameters of a request: every query parameter
     * must be one of the operation's, of its type, and every required one
     * there, in the query or as a header.
     *
     * @return list<string>
     */
    public function checkParameters(Request $request, string $path): array
    {
        $operation = $this->operation($request->method, $path);
        if ($operation === null) {
            return [];
        }

        $where = sprintf('contract: the request of %s %s', $request->method, $operation['path']);
        $query = $request->query();
        $problems = [];
        $known = [];

        foreach (self::arr($operation['operation']['parameters'] ?? null) as $parameter) {
            $parameter = self::arr($parameter);
            $name = self::str($parameter['name'] ?? null);
            $in = self::str($parameter['in'] ?? null);
            $schema = self::arr($parameter['schema'] ?? null);

            $value = match ($in) {
                'query' => $query[$name] ?? null,
                'header' => $request->header($name) === '' ? null : $request->header($name),
                default => null,
            };

            if ($in === 'query') {
                $known[] = $name;
            }

            if ($value === null) {
                if (($parameter['required'] ?? false) === true) {
                    $problems[] = sprintf('%s: the %s parameter "%s" is required', $where, $in, $name);
                }

                continue;
            }

            if (($schema['type'] ?? null) === 'integer') {
                if (preg_match('/^-?\d+$/', $value) !== 1) {
                    $problems[] = sprintf('%s: %s=%s is no integer', $where, $name, $value);

                    continue;
                }

                $number = (int) $value;
                if ((isset($schema['minimum']) && $number < $schema['minimum']) || (isset($schema['maximum']) && $number > $schema['maximum'])) {
                    $problems[] = sprintf('%s: %s=%d is out of its range', $where, $name, $number);
                }

                continue;
            }

            if (($schema['format'] ?? null) === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                $problems[] = sprintf('%s: %s=%s is no date', $where, $name, $value);
            }

            if (isset($schema['enum']) && !in_array($value, self::arr($schema['enum']), true)) {
                $problems[] = sprintf('%s: %s=%s is not one of %s', $where, $name, $value, json_encode($schema['enum']));
            }
        }

        foreach (array_keys($query) as $name) {
            if (!in_array($name, $known, true)) {
                $problems[] = sprintf('%s: the query parameter "%s" is not in the contract', $where, $name);
            }
        }

        return $problems;
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private static function validType(array $schema, mixed $value, string $where): ?string
    {
        $types = $schema['type'] ?? null;
        if ($types === null) {
            return null;
        }

        $types = is_array($types) ? $types : [$types];

        $got = match (true) {
            is_string($value) => 'string',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_array($value) => 'array',
            $value instanceof stdClass => 'object',
            default => 'null',
        };

        if (in_array($got, $types, true) || ($got === 'integer' && in_array('number', $types, true))) {
            return null;
        }

        return sprintf('%s: %s, the contract says %s', $where, $got, implode('|', array_map(static fn (mixed $t): string => self::str($t), $types)));
    }

    /**
     * @return list<string>
     */
    private static function validFormat(string $format, string $value, string $where): array
    {
        $ok = match ($format) {
            'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/', $value) === 1,
            'uri' => is_string(parse_url($value, PHP_URL_SCHEME)) && is_string(parse_url($value, PHP_URL_HOST)),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            default => true,
        };

        return $ok ? [] : [sprintf('%s: "%s" is no %s', $where, $value, $format)];
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return list<string>
     */
    private function validObject(array $schema, stdClass $value, string $where, bool $formats): array
    {
        $problems = [];
        $fields = get_object_vars($value);

        foreach (self::arr($schema['required'] ?? null) as $name) {
            if (!array_key_exists(self::str($name), $fields)) {
                $problems[] = sprintf('%s: "%s" is required', $where, self::str($name));
            }
        }

        $properties = self::arr($schema['properties'] ?? null);
        $additional = $schema['additionalProperties'] ?? null;

        foreach ($fields as $name => $field) {
            if (isset($properties[$name])) {
                $problems = [...$problems, ...$this->validate(self::arr($properties[$name]), $field, $where . '.' . $name, $formats)];
            } elseif ($additional === false) {
                $problems[] = sprintf('%s: "%s" is not in the contract', $where, $name);
            } elseif (is_array($additional)) {
                $problems = [...$problems, ...$this->validate($additional, $field, $where . '.' . $name, $formats)];
            }
        }

        return $problems;
    }

    /**
     * A value of $schema as json_decode(…, true) gives it: 'full' with every
     * field set and not empty, 'required' with only the required fields,
     * 'zero' with only the required fields at their zero value where the
     * contract allows one.
     *
     * @param array<array-key, mixed> $schema
     */
    public function sample(array $schema, string $mode, string $name = 'x'): mixed
    {
        $schema = $this->resolve($schema);

        // Of alternatives: null where it may be, for the zero value; else
        // the first that is not null.
        if (isset($schema['oneOf'])) {
            $alternatives = self::arr($schema['oneOf']);
            foreach ($alternatives as $alternative) {
                $alternative = self::arr($alternative);
                if (($alternative['type'] ?? null) === 'null' && $mode === 'zero') {
                    return null;
                }
            }

            foreach ($alternatives as $alternative) {
                $alternative = self::arr($alternative);
                if (($alternative['type'] ?? null) !== 'null') {
                    return $this->sample($alternative, $mode, $name);
                }
            }
        }

        if (isset($schema['enum'])) {
            $values = self::arr($schema['enum']);
            if ($mode === 'zero') {
                return $values[0] ?? null;
            }

            foreach ($values as $one) {
                if ($one !== '') {
                    return $one;
                }
            }
        }

        $type = $schema['type'] ?? 'object';
        $type = is_array($type) ? self::str($type[0] ?? null) : self::str($type);

        switch ($type) {
            case 'object':
                $properties = self::arr($schema['properties'] ?? null);
                if ($properties === []) {
                    $additional = $schema['additionalProperties'] ?? null;

                    return $mode === 'zero' || !is_array($additional) ? [] : ['key' => $this->sample($additional, 'full', $name)];
                }

                $required = self::arr($schema['required'] ?? null);
                $object = [];
                foreach ($properties as $property => $propertySchema) {
                    if ($mode !== 'full' && !in_array($property, $required, true)) {
                        continue;
                    }

                    $object[(string) $property] = $this->sample(self::arr($propertySchema), $mode, (string) $property);
                }

                return $object;
            case 'array':
                return $mode === 'zero' ? [] : [$this->sample(self::arr($schema['items'] ?? null), $mode, $name)];
            case 'integer':
                return $mode === 'zero' ? 0 : 7;
            case 'boolean':
                return $mode !== 'zero';
            default:
                return match (self::str($schema['format'] ?? null)) {
                    'date-time' => '2026-12-01T10:11:12.345Z',
                    'date' => '2026-12-01',
                    'uri' => 'https://example.test/' . $name,
                    'email' => 'someone@example.test',
                    default => $mode === 'zero' ? '' : 'x-' . $name,
                };
        }
    }
}
