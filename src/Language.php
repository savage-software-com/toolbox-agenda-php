<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

/**
 * The languages of the API: of the names of services, and of its messages.
 */
final class Language
{
    public const DUTCH = 'nl';
    public const ENGLISH = 'en';
    public const ITALIAN = 'it';

    /** All of them. */
    public const ALL = [self::DUTCH, self::ENGLISH, self::ITALIAN];

    private function __construct()
    {
    }
}
