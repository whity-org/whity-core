<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Identity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Identity\InvitationNote;

/** WHIT-2025: the inviter's own words go to strangers, so they carry no address. */
final class InvitationNoteTest extends TestCase
{
    public function testItKeepsPlainWordsAsOneParagraph(): void
    {
        self::assertSame('Give your opinion. It takes 5.5 minutes.', InvitationNote::clean("  Give your opinion.\n\nIt takes 5.5 minutes. "));
        self::assertSame('أبدِ رأيك في طلبين.', InvitationNote::clean('أبدِ رأيك في طلبين.'));
        self::assertSame(str_repeat('ن', 300), InvitationNote::clean(str_repeat('ن', 300)));
    }

    #[DataProvider('refused')]
    public function testItRefuses(mixed $raw): void
    {
        self::assertNull(InvitationNote::clean($raw));
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return [
            'nothing' => ['  '],
            'not text' => [['a']],
            'too long' => [str_repeat('n', 301)],
            'a link' => ['See http://localhost now'],
            'a bare address' => ['Go to example.com/now'],
            'in capitals' => ['Go to EXAMPLE.Com'],
            'an email address' => ['Write to me@example.org'],
            'hidden inside' => ["exam\u{200B}ple.com"],
        ];
    }

    public function testANameNeverReadsAsAnAddress(): void
    {
        self::assertSame('Dr. Lina at example. com', InvitationNote::unlinked('Dr.Lina at example.com'));
        self::assertSame('Lina A. Haddad', InvitationNote::unlinked('Lina A. Haddad'));
    }
}
