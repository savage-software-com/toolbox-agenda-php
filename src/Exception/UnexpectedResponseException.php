<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Exception;

use RuntimeException;

/**
 * An answer that is no JSON of the API, or not what the contract says: a
 * required field missing, or a field of another type.
 */
final class UnexpectedResponseException extends RuntimeException implements AgendaException
{
}
