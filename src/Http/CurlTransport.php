<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Http;

use SavageSoftware\ToolboxAgenda\Exception\TransportException;

/**
 * Sends requests with PHP's curl extension: certificates checked, no
 * redirects followed, a time-out, and a limit on the size of an answer.
 */
final class CurlTransport implements Transport
{
    /**
     * @param float $timeout        seconds for the whole request
     * @param float $connectTimeout seconds to connect
     * @param int   $maxBytes       the largest answer taken
     */
    public function __construct(
        private readonly float $timeout = 30.0,
        private readonly float $connectTimeout = 10.0,
        private readonly int $maxBytes = 32 << 20,
    ) {
    }

    public function send(Request $request): Response
    {
        $url = $request->url;
        $method = $request->method;
        if ($url === '' || $method === '') {
            throw new TransportException('Agenda: a request needs a method and an address');
        }

        $headers = ['Expect:'];
        foreach ($request->headers as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        if ($request->body === null && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $headers[] = 'Content-Length: 0';
        }

        $received = [];
        $body = '';
        $tooBig = false;

        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException('Agenda: curl could not start');
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING => '',
            CURLOPT_TIMEOUT_MS => max(1, (int) round($this->timeout * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) round($this->connectTimeout * 1000)),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $received = []; // a new answer: after 100 Continue

                    return strlen($line);
                }

                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $name = strtolower(trim($parts[0]));
                    $value = trim($parts[1]);
                    $received[$name] = isset($received[$name]) ? $received[$name] . ', ' . $value : $value;
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (&$body, &$tooBig): int {
                if (strlen($body) + strlen($chunk) > $this->maxBytes) {
                    $tooBig = true;

                    return 0;
                }

                $body .= $chunk;

                return strlen($chunk);
            },
        ];

        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }

        curl_setopt_array($handle, $options);

        $where = sprintf('%s %s', $method, $request->path());

        if (curl_exec($handle) === false) {
            if ($tooBig) {
                throw new TransportException(sprintf('Agenda: %s: the answer is bigger than %d bytes', $where, $this->maxBytes));
            }

            throw new TransportException(sprintf('Agenda: %s: %s', $where, curl_error($handle)), curl_errno($handle));
        }

        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        unset($handle);

        /** @var array<string, string> $received */
        return new Response($status, $received, $body);
    }
}
