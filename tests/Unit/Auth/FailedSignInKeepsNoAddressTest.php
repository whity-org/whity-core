<?php

declare(strict_types=1);

namespace Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;

/**
 * WHIT-2067: a failed sign-in is written with who the person is, never with an
 * address. Only where nobody was found may a masked one stand. Read from the
 * source, so an entry added later is held to it too.
 */
final class FailedSignInKeepsNoAddressTest extends TestCase
{
    public function testNoEntryForAKnownPersonHoldsAnAddress(): void
    {
        $entries = 0;
        $holding = [];
        $root = dirname(__DIR__, 3) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach (str_contains($source, "'auth.login.failure'") ? self::entries($source) : [] as $line => $entry) {
                $entries++;
                if (self::holdsAnAddress($entry)) {
                    $holding[] = $file->getFilename() . ':' . $line;
                }
            }
        }

        self::assertGreaterThanOrEqual(10, $entries, 'The entries were not found: has the way they are written changed?');
        self::assertSame([], $holding, 'The person is their id, so the entry needs no address. For nobody, use AuditAddress::masked().');
    }

    public function testItSeesAnAddressHoweverItIsWritten(): void
    {
        $sees = static fn (string $call): array => array_map(self::holdsAnAddress(...), array_values(self::entries("<?php\n{$call};")));

        self::assertSame([true], $sees("\$this->audit('auth.login.failure', \$request, null, \$profileId, ['email' => \$email, 'reason' => 'x'])"));
        self::assertSame([true], $sees("\$this->audit('auth.login.failure', \$request, null, \$profileId, ['who' => \$identity->email ?? ''])"));
        self::assertSame([true], $sees("\$this->audit('auth.login.failure', \$request, null, \$profileId, ['email' => AuditAddress::masked(\$email)])"));
        self::assertSame([true], $sees("\$this->audit('auth.login.failure', \$request, null, null, ['email' => \$email])"));
        self::assertSame([false], $sees("\$this->audit('auth.login.failure', \$request, null, null, ['email' => AuditAddress::masked(\$email)])"));
        self::assertSame([false], $sees("\$this->audit('auth.login.failure', \$request, null, \$profileId, ['reason' => 'x', 'via' => 'email_code'])"));
    }

    private static function holdsAnAddress(string $entry): bool
    {
        if (!str_contains($entry, '$profileId')) {
            $entry = (string) preg_replace("/'email'=>AuditAddress::masked\\(\\\$\\w+\\)/", '', $entry);
        }

        return preg_match("/'email'|\\\$\\w*(email|address)\\w*|->\\w*(email|address)\\w*|AuditAddress/i", $entry) === 1;
    }

    /** @return array<int, string> line => the whole call, without spaces and comments */
    private static function entries(string $source): array
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize($source),
            static fn (\PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $entries = [];
        foreach ($tokens as $i => $token) {
            if ($token->text !== "'auth.login.failure'" || ($tokens[$i - 1]->text ?? '') !== '(') {
                continue;
            }
            $depth = 1;
            $call = '';
            for ($at = $i; isset($tokens[$at]) && $depth > 0; $at++) {
                $depth += match ($tokens[$at]->text) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                $call .= $tokens[$at]->text;
            }
            $entries[$token->line] = $call;
        }

        return $entries;
    }
}
