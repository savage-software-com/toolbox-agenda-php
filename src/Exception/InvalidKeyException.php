<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Exception;

use InvalidArgumentException;

/**
 * The key given to the client is no key of a team: one begins with
 * agenda_sk_ (secret) or agenda_pk_ (public).
 */
final class InvalidKeyException extends InvalidArgumentException implements AgendaException
{
}
