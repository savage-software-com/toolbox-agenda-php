<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use SavageSoftware\ToolboxAgenda\Client;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Exception\ApiException;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Language;
use SavageSoftware\ToolboxAgenda\Status;
use SavageSoftware\ToolboxAgenda\Tests\Support\Contract;

/**
 * The classes and methods of the client follow the contract, openapi.json.
 */
final class ContractTest extends TestCase
{
    /** Bodies of one field, which the client builds or reads in place. */
    private const INLINE = ['Times', 'MoveInput', 'AppointmentAnswer'];

    /** The client's method for each operation of the contract. */
    private const METHODS = [
        'listServices' => 'services',
        'listTimes' => 'times',
        'bookAppointment' => 'book',
        'getAppointment' => 'appointment',
        'moveAppointment' => 'move',
        'cancelAppointment' => 'cancel',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function schemas(): iterable
    {
        foreach (array_keys(Contract::load()->schemas()) as $name) {
            if ($name !== 'Problem' && !in_array($name, self::INLINE, true)) {
                yield $name => [$name];
            }
        }
    }

    /**
     * @return class-string
     */
    private static function classOf(string $schema): string
    {
        $class = 'SavageSoftware\\ToolboxAgenda\\' . $schema;
        self::assertTrue(class_exists($class), sprintf('the schema %s has no class %s', $schema, $class));

        return $class;
    }

    private static function snake(string $property): string
    {
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', $property));
    }

    /**
     * The class of a schema has its fields: no more, no less.
     */
    #[DataProvider('schemas')]
    public function testTheClassHasTheFieldsOfItsSchema(string $schema): void
    {
        $class = new ReflectionClass(self::classOf($schema));

        $fields = array_map(
            static fn (ReflectionProperty $p): string => self::snake($p->getName()),
            $class->getProperties(ReflectionProperty::IS_PUBLIC),
        );

        $properties = Contract::load()->schemas()[$schema]['properties'] ?? null;
        self::assertIsArray($properties);
        $properties = array_keys($properties);

        sort($fields);
        sort($properties);
        self::assertSame($properties, $fields, sprintf('%s and the contract\'s %s', $class->getShortName(), $schema));

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            self::assertTrue($property->isReadOnly(), sprintf('%s::$%s is readonly', $class->getShortName(), $property->getName()));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function samples(): iterable
    {
        foreach (self::schemas() as $name => [$schema]) {
            foreach (['full', 'required', 'zero'] as $mode) {
                yield $name . ' ' . $mode => [$schema, $mode];
            }
        }
    }

    /**
     * A value of the schema read with fromArray() is written by
     * jsonSerialize() as it was, and holds to the contract: every field,
     * with its type, required or not.
     */
    #[DataProvider('samples')]
    public function testTheClassReadsAndWritesItsSchema(string $schema, string $mode): void
    {
        $contract = Contract::load();
        $class = self::classOf($schema);
        $sample = $contract->sample(['$ref' => '#/components/schemas/' . $schema], $mode);
        self::assertIsArray($sample);

        if ($mode !== 'zero') {
            // A PHP array cannot say "empty object", so only the samples
            // without empty maps are checked themselves.
            self::assertSame([], $contract->validate(['$ref' => '#/components/schemas/' . $schema], json_decode((string) json_encode($sample)), '$'), 'the sample');
        }

        $read = [$class, 'fromArray'];
        self::assertIsCallable($read);
        $value = $read($sample);
        self::assertInstanceOf($class, $value);
        self::assertInstanceOf(\JsonSerializable::class, $value);

        $json = json_encode($value, JSON_THROW_ON_ERROR);

        self::assertSame([], $contract->validate(['$ref' => '#/components/schemas/' . $schema], json_decode($json), '$'), $json);
        self::assertSame(self::sorted($sample), self::sorted(json_decode($json, true)));
    }

    private static function sorted(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }

    /**
     * The contract's Problem is ApiException: its error, message, fields and
     * next.
     */
    public function testTheProblemIsTheApiException(): void
    {
        $contract = Contract::load();
        $schema = $contract->schemas()['Problem'];
        $properties = array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : []);
        sort($properties);
        self::assertSame(['error', 'fields', 'message', 'next'], $properties);

        $sample = $contract->sample($schema, 'full');
        self::assertIsArray($sample);
        self::assertSame([], $contract->validate($schema, json_decode((string) json_encode($sample)), '$'), 'the sample');

        $e = ApiException::fromResponse(new Response(409, ['Content-Type' => 'application/json', 'Retry-After' => '5'], (string) json_encode($sample)));

        self::assertSame(409, $e->status);
        self::assertSame(409, $e->getCode());
        self::assertSame($sample['error'], $e->errorCode?->value);
        self::assertSame($sample['error'], $e->error);
        self::assertSame($sample['message'], $e->getMessage());
        self::assertSame($sample['fields'], $e->fields);
        self::assertSame($sample['next'], json_decode((string) json_encode($e->next), true));
        self::assertSame(5, $e->retryAfter);
    }

    /**
     * ErrorCode has every error of the contract, and no other.
     */
    public function testTheErrorCodesAreTheContracts(): void
    {
        $error = Contract::load()->schemas()['Problem']['properties'] ?? null;
        self::assertIsArray($error);
        self::assertIsArray($error['error'] ?? null);

        self::assertSame($error['error']['enum'] ?? null, array_map(static fn (ErrorCode $c): string => $c->value, ErrorCode::cases()));
    }

    /**
     * Status and Language have the values of the contract.
     */
    public function testTheStatusesAndLanguagesAreTheContracts(): void
    {
        $schemas = Contract::load()->schemas();

        $statuses = array_values((new ReflectionClass(Status::class))->getConstants(ReflectionClassConstant::IS_PUBLIC));
        self::assertSame(self::enum($schemas['Appointment'], 'status'), $statuses);
        self::assertSame(self::enum($schemas['Team'], 'language'), Language::ALL);

        foreach (Contract::load()->operations() as $operation) {
            $lang = null;
            foreach (is_array($operation['operation']['parameters'] ?? null) ? $operation['operation']['parameters'] : [] as $parameter) {
                if (is_array($parameter) && ($parameter['name'] ?? null) === 'lang') {
                    $lang = $parameter;
                }
            }

            self::assertIsArray($lang, $operation['id'] . ' takes lang');
            self::assertIsArray($lang['schema'] ?? null);
            // Any language of the team, such as da (HLP-105); Language::ALL are
            // the languages of the messages.
            self::assertNull($lang['schema']['enum'] ?? null, $operation['id']);
            self::assertSame('^[a-z]{2,3}$', $lang['schema']['pattern'] ?? null, $operation['id']);
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     *
     * @return mixed the enum of $property
     */
    private static function enum(array $schema, string $property): mixed
    {
        $properties = $schema['properties'] ?? null;
        self::assertIsArray($properties);
        self::assertIsArray($properties[$property] ?? null);

        return $properties[$property]['enum'] ?? null;
    }

    /**
     * Every operation of the contract has a method of the client, and every
     * public method of the client is an operation.
     */
    public function testEveryOperationHasAMethod(): void
    {
        $seen = [];
        foreach (Contract::load()->operations() as $operation) {
            $name = self::METHODS[$operation['id']] ?? null;
            self::assertNotNull($name, sprintf('%s %s (%s) has no method of the client', $operation['method'], $operation['path'], $operation['id']));
            self::assertTrue(method_exists(Client::class, $name), sprintf('%s: the client has no method %s', $operation['id'], $name));
            $seen[] = $name;
        }

        self::assertCount(6, $seen);

        $public = array_map(
            static fn (ReflectionMethod $m): string => $m->getName(),
            (new ReflectionClass(Client::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );

        $extra = array_diff($public, $seen, ['__construct', 'withLanguage', 'isSecret']);
        self::assertSame([], array_values($extra), 'public methods of the client that are no operation');
    }

    /**
     * Every operation takes a language, as its last argument.
     */
    public function testEveryOperationTakesALanguage(): void
    {
        foreach (self::METHODS as $name) {
            $parameters = (new ReflectionMethod(Client::class, $name))->getParameters();
            $last = end($parameters);

            self::assertNotFalse($last);
            self::assertSame('language', $last->getName(), $name);
            self::assertTrue($last->isOptional() && $last->allowsNull(), $name);
        }
    }

    /**
     * The contract's server is the client's default address, and its
     * header of the code the client's.
     */
    public function testTheDefaultAddressIsTheContracts(): void
    {
        $servers = Contract::load()->doc()['servers'] ?? null;
        self::assertIsArray($servers);
        self::assertIsArray($servers[0] ?? null);
        self::assertSame(Client::DEFAULT_BASE_URL, $servers[0]['url'] ?? null);

        $headers = [];
        foreach (Contract::load()->operations() as $operation) {
            foreach (is_array($operation['operation']['parameters'] ?? null) ? $operation['operation']['parameters'] : [] as $parameter) {
                if (is_array($parameter) && ($parameter['in'] ?? null) === 'header' && is_string($parameter['name'] ?? null)) {
                    $headers[$parameter['name']] = true;
                }
            }
        }

        self::assertSame([Client::CODE_HEADER], array_keys($headers));
    }
}
