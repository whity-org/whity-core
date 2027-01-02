<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools\Chat;

use Whity\Core\Agent\ProposalTier;
use Whity\Core\Audit\SecretFields;

/**
 * Which changes a person may settle in an AI app's chat (WHIT-2352, the owner's
 * decision of 2 January 2027): everyday work. Everything else waits in Whity, also
 * when the app can show Whity's question.
 *
 * The app carries the question and the answer, so an app that is wrong or was
 * tricked can answer by itself. That is why this is closed: a change is in only
 * when it is ordinary ({@see ProposalTier::ORDINARY}: it can be undone and touches
 * nothing sensitive) or its product marked it `everyday`, and nothing below says no. The tier alone is too loose for
 * this, because it knows only permissions: an API key or a refund is no more than
 * "check first" to it.
 *
 * `tests/Unit/Mcp/Tools/Chat/ChatChangesTest.php` walks core's real operations and
 * names the ones that are in, so a new one can't slip in unseen.
 *
 * NOT BUILT YET: the weaker way, where the app passes on a code by itself. It may
 * only ever cover changes that can be undone.
 */
final class ChatChanges
{
    /**
     * Words of a path, a tool's name or a permission that put it out: money, ways
     * in, who belongs here, what others outside can reach, other products, and
     * deleting, also where it is no DELETE.
     */
    private const NEVER = [
        'pay', 'paid', 'payment', 'payout', 'payroll', 'refund', 'deposit', 'capture', 'charge', 'void', 'billing', 'bank', 'cash', 'commission',
        'invoice', 'bill', 'journal', 'ledger', 'tax', 'price', 'subscription',
        'key', 'secret', 'token', 'credential', 'password', 'passkey', 'sso', 'oauth', 'otp', '2fa', 'login',
        'access', 'permission', 'role', 'user', 'member', 'membership', 'owner', 'ownership', 'invitation', 'invite', 'delegation', 'convene', 'convening',
        'public', 'link', 'share', 'feed', 'webhook', 'connect', 'connection', 'connector', 'integration', 'plugin', 'setting',
        'delete', 'erase', 'purge', 'destroy', 'sign', 'signature', 'export', 'backup',
    ];

    /** The same for the fields a call sends, where `key` is only what a record is called in code. */
    private const NEVER_SENT = [
        'pay', 'payment', 'refund', 'deposit', 'bank', 'password', 'access', 'permission', 'role', 'member', 'owner', 'public', 'link', 'share', 'webhook',
    ];

    /**
     * Whether an operation may be settled in the chat at all.
     *
     * @param string               $method     '' for a tool a plugin wrote, which has no route
     * @param string               $address    the route's path and the tool's name, either may be empty
     * @param string|null          $permission the one the call needs
     * @param array<string, mixed> $schema     what it takes
     * @param bool                 $everyday   its product marked it as its own everyday work
     */
    public static function allows(string $method, string $address, ?string $permission, ?int $undoWindowSeconds, array $schema, bool $answersPrivately, bool $everyday = false): bool
    {
        return self::never($method, $address, $permission, $undoWindowSeconds, $schema, $answersPrivately) === null
            && ($everyday || ProposalTier::of([(string) $permission], $undoWindowSeconds) === ProposalTier::ORDINARY);
    }

    /**
     * Why an operation can never be settled in the chat, also when its product marks
     * it as everyday work, or null.
     *
     * @param array<string, mixed> $schema
     */
    public static function never(string $method, string $address, ?string $permission, ?int $undoWindowSeconds, array $schema, bool $answersPrivately): ?string
    {
        if ($permission === null || $permission === '') {
            return 'it has no permission of its own';
        }
        if (strtoupper($method) === 'DELETE') {
            return 'it deletes';
        }
        if (ProposalTier::of([$permission], $undoWindowSeconds) === ProposalTier::NEEDS_VERIFYING) {
            return 'it is a change a person confirms with their identity';
        }
        if ($answersPrivately) {
            return 'its answer is private';
        }
        $word = self::wordIn($address . ' ' . $permission, self::NEVER);
        if ($word !== null) {
            return "it is about '{$word}'";
        }
        if (SecretFields::markedIn($schema) !== [] || self::secretIn(self::namesIn($schema))) {
            return 'it takes a secret';
        }

        return null;
    }

    /**
     * Whether this call sends a field that puts it out, such as who may see
     * something, though the operation itself is everyday work.
     *
     * @param array<array-key, mixed> $arguments
     */
    public static function sendsMore(array $arguments): bool
    {
        foreach ($arguments as $name => $value) {
            if (is_string($name) && (SecretFields::isSecret($name) || self::wordIn($name, self::NEVER_SENT) !== null)) {
                return true;
            }
            if (is_array($value) && self::sendsMore($value)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $words */
    private static function wordIn(string $text, array $words): ?string
    {
        $spaced = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $text);
        foreach (preg_split('/[^a-z0-9]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            foreach ($words as $word) {
                if ($part === $word || $part === $word . 's') {
                    return $word;
                }
            }
        }

        return null;
    }

    /** @param list<string> $names */
    private static function secretIn(array $names): bool
    {
        return array_filter($names, SecretFields::isSecret(...)) !== [];
    }

    /**
     * The names of every field a schema describes, however deep.
     *
     * @param array<array-key, mixed> $schema
     * @return list<string>
     */
    private static function namesIn(array $schema): array
    {
        $names = [];
        foreach ($schema as $key => $part) {
            if (is_array($part)) {
                $names = [...$names, ...($key === 'properties' ? array_map('strval', array_keys($part)) : []), ...self::namesIn($part)];
            }
        }

        return $names;
    }
}
