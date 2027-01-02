<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use Whity\Auth\RoleChecker;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\Kernel\HostKernel;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;

/**
 * What matching people by email for AI apps would do here (WHIT-2340), before
 * an operator turns it on: the numbers the single sign-on settings page shows.
 *
 *   whity-cli identity:ai-app-match
 *
 * Changes nothing, and prints no name and no address.
 */
final class IdentityAiAppMatchCommand implements NamedSubcommand, CommandHelp
{
    private const REASONS = [
        AiAppMatch::OPERATOR      => 'members of the System workspace',
        AiAppMatch::ADMINISTRATOR => 'administrators',
        AiAppMatch::TWO_STEP      => 'have two-step on, or must turn it on',
        AiAppMatch::OTHER_ACCOUNT => 'another sign-in account linked',
        AiAppMatch::ADDRESS       => 'no confirmed email address',
    ];

    public function __construct(private readonly ?AiAppMatch $match = null, private readonly ?OAuthIssuer $issuer = null)
    {
    }

    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return [];
    }

    /** @param list<string> $argv */
    public function execute(array $argv, string $commandName): int
    {
        foreach ($argv as $arg) {
            $this->showHelp();

            return in_array($arg, ['help', '--help', '-h'], true) ? 0 : 2;
        }

        $match = $this->match;
        $issuer = $this->issuer;
        if ($match === null || $issuer === null) {
            // The web kernel's wiring: active plugins say which of their
            // permissions are for customers, so the numbers are the page's.
            $db = HostKernel::boot()['db'];
            $match ??= new AiAppMatch($db->getPdo(), new RoleChecker($db, new PermissionRegistry()), new TwoFactorPolicyResolver($db));
            $issuer ??= new OAuthIssuer(new GlobalSettingsRepository($db->getPdo()));
        }

        $at = $issuer->current();
        echo 'Matching is ' . ($match->on() ? 'on' : 'off') . ', for '
            . ($match->who() === AiAppMatch::MEMBERS ? 'members only' : 'members and customers') . ".\n";
        if ($at === null) {
            echo "AI apps don't sign in at a provider here yet, so nobody is matched. These are the numbers if they did.\n";
        }
        $counts = $match->counts($at ?? '');
        foreach ([AiAppMatch::MEMBERS => 'Members only', AiAppMatch::MEMBERS_AND_CUSTOMERS => 'Members and customers'] as $who => $title) {
            $of = $counts[$who];
            echo "\n{$title}\n";
            self::line('shared with the sign-in provider', $of['shared']);
            self::line('matched by email', $of['match']);
            self::line('already linked', $of['linked']);
            self::line('link their account themselves', array_sum($of['by_hand']));
            foreach (self::REASONS as $reason => $text) {
                self::line('  ' . $text, $of['by_hand'][$reason] ?? 0);
            }
        }

        return 0;
    }

    private static function line(string $text, int $count): void
    {
        echo sprintf("  %-42s %7d\n", $text, $count);
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli identity:ai-app-match\n\n";
        echo "Counts who would be shared with the sign-in provider and matched by email for AI apps, and who\n";
        echo "links their account themselves and why, for both choices. Changes nothing and names nobody.\n";
    }
}
