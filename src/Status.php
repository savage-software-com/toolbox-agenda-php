<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

/**
 * The statuses of an appointment (Appointment::$status).
 */
final class Status
{
    public const BOOKED = 'booked';
    public const CANCELLED = 'cancelled';

    private function __construct()
    {
    }
}
