<?php

declare(strict_types=1);

namespace Tests\Unit\Core\RBAC;

use PHPUnit\Framework\TestCase;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\RBAC\CoreRoleNames;

/** What the roles Whity makes are called (WHIT-1973). */
final class CoreRoleNamesTest extends TestCase
{
    public function testTheyReadTheSameHereAsInThePagesOwnTexts(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 4) . '/database/i18n/ar/common.json');
        self::assertIsString($raw);
        $keys = json_decode($raw, true)['keys'];

        self::assertSame($keys['roles.builtIn.admin'], CoreRoleNames::ALL['admin']['ar']);
        self::assertSame($keys['roles.builtIn.user'], CoreRoleNames::ALL['user']['ar']);
        self::assertSame($keys['roles.builtIn.accountant'], CoreRoleNames::ALL[AccountingWorkspace::ACCOUNTANT_ROLE]['ar']);
    }

    public function testEnglishIsTheStoredTextAndArabicHasNoLatinLetters(): void
    {
        foreach (CoreRoleNames::ALL as $stored => $names) {
            self::assertSame($stored, $names['en']);
            self::assertDoesNotMatchRegularExpression('/[A-Za-z]/', $names['ar']);
        }
    }
}
