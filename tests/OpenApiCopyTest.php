<?php

declare(strict_types=1);

namespace SavageSoftware\ToolboxAgenda\Tests;

use PHPUnit\Framework\TestCase;
use SavageSoftware\ToolboxAgenda\Tests\Support\Contract;

/**
 * The copy of the contract is Agenda's own, byte for byte, when a checkout
 * of Agenda is beside this one (or at AGENDA_OPENAPI).
 */
final class OpenApiCopyTest extends TestCase
{
    public function testTheContractIsAgendas(): void
    {
        $beside = dirname(__DIR__, 2);
        $candidates = [
            getenv('AGENDA_OPENAPI'),
            $beside . '/agenda-wt-e22/api/openapi.json',
            $beside . '/agenda/api/openapi.json',
        ];

        foreach ($candidates as $theirs) {
            if (is_string($theirs) && $theirs !== '' && is_file($theirs)) {
                self::assertFileEquals($theirs, Contract::file(), sprintf("openapi.json differs from Agenda's %s: copy it, and follow the change", $theirs));

                return;
            }
        }

        self::markTestSkipped('no checkout of Agenda beside this one: the copy of openapi.json is not compared');
    }
}
