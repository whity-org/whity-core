<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\Messaging\Email\ReturnedEmail;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Hears that an emailed sign-in code came back, so the page that waits for the
 * code can say the address is wrong (WHIT-2260).
 *
 * The email's Message-ID names the code by a hash of its handle, sealed for the
 * workspace whose inbound address the report arrives at. The handle itself is
 * never in the email: with the code beside it, it would sign anybody in. What
 * came back is kept only as long as the code works.
 */
final class ReturnedCodeEmails
{
    /** The address does not exist. */
    public const NO_ADDRESS = 'no_address';
    /** It came back for another reason: a full or closed mailbox, or a server that refused it. */
    public const NOT_DELIVERED = 'not_delivered';

    private readonly string $key;

    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly MessagingSettings $settings,
        string $secret,
        private readonly string $host,
    ) {
        $this->key = hash_hmac('sha256', 'whity-returned-code-email', $secret, true);
    }

    /** Whether reports can reach this workspace at all: it takes inbound email. */
    public function reach(int $tenantId): bool
    {
        return $this->settings->inboundSecret($tenantId) !== null;
    }

    public function messageId(int $tenantId, string $challenge): string
    {
        $ref = self::ref($challenge);

        return '<c.' . $ref . '.' . $this->seal($tenantId, $ref) . '@' . $this->host . '>';
    }

    /** Keep a report about a code's email. False when it is about another email. */
    public function returned(int $tenantId, ReturnedEmail $report): bool
    {
        if (
            preg_match('/^<c\.([0-9a-f]{64})\.([0-9a-f]{32})@[^<>\s]+>$/D', $report->messageId, $m) !== 1
            || !hash_equals($this->seal($tenantId, $m[1]), $m[2])
        ) {
            return false;
        }
        if ($report->final) {
            $why = $report->code() === self::NO_ADDRESS ? self::NO_ADDRESS : self::NOT_DELIVERED;
            $this->store->increment(self::storeKey($m[1], $why), EmailSignInCodes::TTL_SECONDS);
        }

        return true;
    }

    /** Why the email with this code came back, or null when nothing says it did. */
    public function why(string $challenge): ?string
    {
        $ref = self::ref($challenge);
        foreach ([self::NO_ADDRESS, self::NOT_DELIVERED] as $why) {
            if ($this->store->count(self::storeKey($ref, $why)) > 0) {
                return $why;
            }
        }

        return null;
    }

    private static function ref(string $challenge): string
    {
        return hash('sha256', 'returned-code-email:' . $challenge);
    }

    private function seal(int $tenantId, string $ref): string
    {
        return substr(hash_hmac('sha256', $tenantId . ':' . $ref, $this->key), 0, 32);
    }

    private static function storeKey(string $ref, string $why): string
    {
        return 'emailcode:returned:' . $ref . ':' . $why;
    }
}
