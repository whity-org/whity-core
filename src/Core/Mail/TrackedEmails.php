<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Messaging\Email\ReturnedEmail as Report;
use Whity\Core\Platform\InWorkspace;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Sdk\Contribute\PluginReturnedEmailsInterface;
use Whity\Sdk\Mail\ReturnedEmail;
use Whity\Sdk\Mail\WorkspaceEmail;
use Whity\Sdk\PluginInterface;

/**
 * Tells a plugin that an email it sent came back (SDK 1.284, WHIT-2073).
 *
 * Nothing is stored. The email's own Message-ID says who sent it: workspace,
 * plugin and the plugin's reference, sealed with a key only this instance has.
 * So the person who gets the email cannot read them, and a report nobody here
 * sent an email for opens nothing.
 *
 * It is a call on the one plugin, not an event on the hook manager, because
 * every plugin can listen to an event.
 */
final class TrackedEmails implements \Whity\Sdk\Mail\TrackedEmails
{
    /** A plugin's reference, at most this long: it travels in the email. */
    public const MAX_REFERENCE = 64;

    private readonly string $key;

    private readonly LoggerInterface $logger;

    /**
     * @param Closure(int): list<PluginInterface> $plugins the plugins on for a workspace
     */
    public function __construct(
        private readonly SdkWorkspaceEmails $emails,
        string $secret,
        private readonly string $host,
        private readonly Closure $plugins,
        ?LoggerInterface $logger = null,
    ) {
        $this->key = hash_hmac('sha256', 'whity-tracked-email', $secret, true);
        $this->logger = $logger ?? new NullLogger();
    }

    public function send(PluginInterface $from, int $tenantId, string $to, string $subject, WorkspaceEmail $email, string $reference): bool
    {
        $plugin = PluginIdentity::slugOf($from);
        if (!$from instanceof PluginReturnedEmailsInterface) {
            throw new \InvalidArgumentException('Implement PluginReturnedEmailsInterface to hear that an email came back.');
        }
        if (preg_match('~^[A-Za-z0-9._:/-]{1,' . self::MAX_REFERENCE . '}$~D', $reference) !== 1) {
            throw new \InvalidArgumentException('A reference is 1 to ' . self::MAX_REFERENCE . ' letters, digits or . _ : / -');
        }

        return $this->emails->sendWithId($tenantId, $to, $subject, $email, $this->messageId($tenantId, $plugin, $reference));
    }

    private function messageId(int $tenantId, string $plugin, string $reference): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = $nonce . sodium_crypto_secretbox($tenantId . "\n" . $plugin . "\n" . $reference, $nonce, $this->key);

        return '<p.' . sodium_bin2base64($sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING) . '@' . $this->host . '>';
    }

    /**
     * Give a report to the plugin that sent the email. True when it is dealt
     * with; false when it is about something else, or the plugin is gone or
     * failed, so the caller keeps it as a message.
     */
    public function returned(int $tenantId, Report $report): bool
    {
        $sent = $this->open($report->messageId);
        if ($sent === null || $sent[0] !== $tenantId) {
            return false;
        }
        if (!$report->final) {
            return true;
        }
        foreach (($this->plugins)($tenantId) as $plugin) {
            if (!$plugin instanceof PluginReturnedEmailsInterface || !$this->is($plugin, $sent[1])) {
                continue;
            }
            $email = new ReturnedEmail($tenantId, $sent[2], $report->code(), new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
            try {
                InWorkspace::run($tenantId, static function () use ($plugin, $email): void {
                    $plugin->emailReturned($email);
                });

                return true;
            } catch (\Throwable $e) {
                $this->logger->warning('[mail] ' . $sent[1] . ' failed to hear that an email came back: ' . $e::class);

                return false;
            }
        }

        return false;
    }

    private function is(PluginInterface $plugin, string $slug): bool
    {
        try {
            return PluginIdentity::slugOf($plugin) === $slug;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /** @return array{0: int, 1: string, 2: string}|null workspace, plugin, reference */
    private function open(string $messageId): ?array
    {
        if (preg_match('/^<p\.([A-Za-z0-9_-]{60,700})@[^<>\s]+>$/', $messageId, $m) !== 1) {
            return null;
        }
        try {
            $sealed = sodium_base642bin($m[1], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $plain = sodium_crypto_secretbox_open(
                substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key
            );
        } catch (\SodiumException) {
            return null;
        }
        $parts = $plain === false ? [] : explode("\n", $plain, 3);

        return count($parts) === 3 ? [(int) $parts[0], $parts[1], $parts[2]] : null;
    }
}
