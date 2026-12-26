<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\Store\SharedStoreInterface;

/**
 * The key a person is adding to their code app, the same one each time they open
 * the setup window during one sign-in.
 *
 * Every opening used to make a new key, so somebody who opened the window twice had
 * the account twice in the app, and only the newest entry worked.
 *
 * Nothing secret is stored. The key is computed from the server's encryption key, the
 * person, the token they came with and a round number, and the shared store holds only
 * the round number and when the round ends. A round ends ten minutes after the window
 * was first opened, or when the setup is finished. Another person, or another sign-in
 * of the same person, comes with another token, and so gets another key.
 */
final class TwoFactorSetupKeys
{
    public const TTL_SECONDS = 600;

    /** How long a round number is kept: longer than any token that can ask for it. */
    private const ROUND_TTL_SECONDS = 86400;

    public function __construct(
        private readonly TotpService $totp,
        private readonly SharedStoreInterface $store,
    ) {}

    /**
     * The unfinished key of this sign-in, a new one when there is none.
     *
     * @param array<string, mixed> $claims A validated access or enrollment token.
     */
    public function current(int $profileId, array $claims): string
    {
        $signIn = self::signIn($profileId, $claims);
        if ($signIn === null) {
            return $this->totp->generateSecret();
        }

        // The first opening of a round starts the next number, later ones reuse it.
        $round = $this->store->increment(self::openKey($signIn), self::TTL_SECONDS) === 1
            ? $this->store->increment(self::roundKey($signIn), self::ROUND_TTL_SECONDS)
            : max(1, $this->store->count(self::roundKey($signIn)));

        return $this->totp->setupSecret($signIn . '|' . $round);
    }

    /**
     * The setup is finished: this sign-in is never shown that key again.
     *
     * @param array<string, mixed> $claims A validated access or enrollment token.
     */
    public function finish(int $profileId, array $claims): void
    {
        $signIn = self::signIn($profileId, $claims);
        if ($signIn !== null) {
            $this->store->delete(self::openKey($signIn));
        }
    }

    /** @param array<string, mixed> $claims */
    private static function signIn(int $profileId, array $claims): ?string
    {
        $jti = $claims['jti'] ?? null;

        return is_string($jti) && $jti !== '' ? hash('sha256', $profileId . '|' . $jti) : null;
    }

    private static function openKey(string $signIn): string
    {
        return '2fa_setup:open:' . $signIn;
    }

    private static function roundKey(string $signIn): string
    {
        return '2fa_setup:round:' . $signIn;
    }
}
