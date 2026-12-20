<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda;

/**
 * The languages of the API's own messages. The names of services can be in
 * any language of the team, such as da (chosen at Account).
 */
final class Language
{
    public const DUTCH = 'nl';
    public const ENGLISH = 'en';
    public const ITALIAN = 'it';

    /** All the languages of the messages. */
    public const ALL = [self::DUTCH, self::ENGLISH, self::ITALIAN];

    private function __construct()
    {
    }
}
