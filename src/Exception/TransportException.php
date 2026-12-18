<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Exception;

use RuntimeException;

/**
 * No answer from Agenda: the network, a time-out, or an answer too big to
 * take. The message never holds the key or the code of an appointment.
 */
final class TransportException extends RuntimeException implements AgendaException
{
}
