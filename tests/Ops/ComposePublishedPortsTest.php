<?php

declare(strict_types=1);

namespace Tests\Ops;

use PHPUnit\Framework\TestCase;

/**
 * The database and the mail inbox of the development stack answer this computer
 * only (WHIT-1886). Both run with well-known development credentials or none, and a
 * bare "5432:5432" listens on every network the computer joins, past most
 * firewalls, because Docker writes its own rules.
 */
final class ComposePublishedPortsTest extends TestCase
{
    public function testTheDatabaseAndTheMailInboxAreOnlyOnThisComputer(): void
    {
        $text = file_get_contents(dirname(__DIR__, 2) . '/docker-compose.yml');
        self::assertIsString($text);

        $published = preg_match_all('/^\s*-\s*"([^"]*:(?:5432|1025|8025))"/m', $text, $ports);
        self::assertSame(3, $published, 'The port scan no longer matches docker-compose.yml.');

        foreach ($ports[1] as $port) {
            self::assertStringStartsWith('127.0.0.1:', $port);
        }
    }
}
