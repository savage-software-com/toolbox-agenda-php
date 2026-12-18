<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Http;

use SavageSoftware\ToolboxAgenda\Exception\TransportException;

/**
 * How the client sends a request and gets its answer: CurlTransport, or
 * FakeAgenda in a test, or an adapter of your own HTTP client.
 *
 * A transport gives every answer as it came, also one with a status of 400
 * or more, and does not follow redirects.
 */
interface Transport
{
    /**
     * @throws TransportException when there is no answer
     */
    public function send(Request $request): Response;
}
