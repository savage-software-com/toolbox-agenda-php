<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests\Support;

use SavageSoftware\ToolboxAgenda\Http\Request;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Http\Transport;

/**
 * A transport that checks every request the client sends, and every answer
 * of the API it gets, against the contract.
 */
final class CheckingTransport implements Transport
{
    /** @var list<string> what does not hold to the contract */
    public array $problems = [];

    /** @var array<string, int> the operations seen, by operationId, with how often */
    public array $operations = [];

    private readonly string $basePath;

    public function __construct(private readonly Transport $next, string $baseUrl)
    {
        $path = parse_url($baseUrl, PHP_URL_PATH);
        $this->basePath = is_string($path) ? rtrim($path, '/') : '';
    }

    public function send(Request $request): Response
    {
        $path = $request->path();
        if ($this->basePath !== '' && str_starts_with($path, $this->basePath)) {
            $path = substr($path, strlen($this->basePath));
        }

        $contract = Contract::load();
        $operation = $contract->operation($request->method, $path);
        if ($operation !== null) {
            $this->operations[$operation['id']] = ($this->operations[$operation['id']] ?? 0) + 1;
        }

        $this->problems = [
            ...$this->problems,
            ...$contract->checkRequest($request->method, $path, $request->body),
            ...$contract->checkParameters($request, $path),
        ];

        $response = $this->next->send($request);

        $this->problems = [...$this->problems, ...$contract->checkResponse($request->method, $path, $response)];

        return $response;
    }
}
