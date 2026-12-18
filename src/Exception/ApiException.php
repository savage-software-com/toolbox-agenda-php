<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Exception;

use RuntimeException;
use SavageSoftware\ToolboxAgenda\ErrorCode;
use SavageSoftware\ToolboxAgenda\Http\Response;
use SavageSoftware\ToolboxAgenda\Time;

/**
 * A request the API refused or could not do: an answer with a status of 400
 * or more.
 *
 * getMessage() is a sentence for the customer, in the language asked; show
 * it as it is. getCode() is the HTTP status, as $status.
 */
final class ApiException extends RuntimeException implements AgendaException
{
    /**
     * @param ErrorCode|null        $errorCode  what to act on; null when the answer was no error of the
     *                                          API, or one this client does not know yet ($error)
     * @param array<string, string> $fields     per field what is wrong, for ErrorCode::INVALID:
     *                                          service, person, start, name, email, phone
     * @param list<Time>            $next       the next free times, for ErrorCode::TAKEN
     * @param int|null              $retryAfter seconds to wait (Retry-After), for ErrorCode::TOO_MANY
     * @param string                $error      the error as the API wrote it; '' when it was no error of the API
     */
    public function __construct(
        public readonly int $status,
        public readonly ?ErrorCode $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $next = [],
        public readonly ?int $retryAfter = null,
        public readonly string $error = '',
    ) {
        parent::__construct($message, $status);
    }

    /**
     * Whether this is an error of the API with $errorCode.
     */
    public function is(ErrorCode $errorCode): bool
    {
        return $this->errorCode === $errorCode;
    }

    /**
     * The error of an answer with a status of 400 or more. An answer that is
     * no error of the API (a proxy's page, say) keeps its text as the
     * message, with no error code.
     */
    public static function fromResponse(Response $response): self
    {
        $retry = trim($response->header('Retry-After'));
        $retryAfter = $retry !== '' && ctype_digit($retry) ? (int) $retry : null;

        $problem = null;
        if ($response->mediaType() === 'application/json') {
            try {
                $problem = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $problem = null;
            }
        }

        if (!is_array($problem) || !is_string($problem['error'] ?? null) || $problem['error'] === '') {
            $text = trim($response->body);

            return new self($response->status, null, $text !== '' ? $text : 'HTTP ' . $response->status, retryAfter: $retryAfter);
        }

        $fields = [];
        if (is_array($problem['fields'] ?? null)) {
            foreach ($problem['fields'] as $name => $why) {
                if (is_string($why)) {
                    $fields[(string) $name] = $why;
                }
            }
        }

        // A time that is not what the contract says is left out: the error
        // itself is what matters.
        $next = [];
        if (is_array($problem['next'] ?? null)) {
            foreach ($problem['next'] as $time) {
                if (!is_array($time)) {
                    continue;
                }

                try {
                    $next[] = Time::fromArray($time);
                } catch (UnexpectedResponseException) {
                    continue;
                }
            }
        }

        $message = is_string($problem['message'] ?? null) ? $problem['message'] : '';

        return new self(
            $response->status,
            ErrorCode::tryFrom($problem['error']),
            $message,
            $fields,
            $next,
            $retryAfter,
            $problem['error'],
        );
    }
}
