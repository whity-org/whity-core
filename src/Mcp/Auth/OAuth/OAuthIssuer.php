<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use Closure;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * Where this installation's OAuth authorization server is named (WHIT-1623).
 *
 * The environment wins: `MCP_OAUTH_ISSUER`, when set, is the issuer and nothing
 * saved can change it, so a deployment configured by its server behaves exactly
 * as before. Otherwise the issuer saved by Connect to Whity ID (the operator's
 * Sign-in settings) is used, from `app_settings`.
 *
 * Read lazily and remembered for a short while: a FrankenPHP worker builds its
 * routes once, so the verifiers ask this object on each use rather than
 * reading the issuer at boot. After a connect or disconnect the worker that did
 * it {@see forget()}s at once; the others see it within {@see self::REMEMBER_SECONDS}.
 *
 * The JWKS address (`MCP_OAUTH_JWKS_URI`) belongs to the environment's issuer:
 * it is used only when the issuer comes from the environment too. A saved
 * issuer's keys are discovered from its metadata.
 */
final class OAuthIssuer
{
    /** The saved issuer, a global setting outside the settings registry. */
    public const SETTING = 'whity_id.issuer';

    public const REMEMBER_SECONDS = 30;

    private Closure $clock;

    private ?string $remembered = null;

    private int $rememberedUntil = 0;

    private bool $hasRemembered = false;

    /**
     * @param array<string, mixed>|null $env  The environment; null reads $_ENV and getenv().
     * @param (Closure(): int)|null     $clock
     */
    public function __construct(
        private readonly ?GlobalSettingsRepository $settings,
        private readonly ?array $env = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** A fixed issuer (or none), for tests and for callers that already know it. */
    public static function fixed(?string $issuer): self
    {
        return new self(null, ['MCP_OAUTH_ISSUER' => $issuer ?? '']);
    }

    /** The issuer the environment names, or null when `MCP_OAUTH_ISSUER` is unset. */
    public function fromEnvironment(): ?string
    {
        return self::normalise($this->env('MCP_OAUTH_ISSUER'));
    }

    /** Whether the environment decides, so the saved setting is not used. */
    public function setByEnvironment(): bool
    {
        return $this->fromEnvironment() !== null;
    }

    /** The issuer in force: the environment's, else the saved one, else null (OAuth off). */
    public function current(): ?string
    {
        $fromEnv = $this->fromEnvironment();
        if ($fromEnv !== null) {
            return $fromEnv;
        }

        return $this->saved();
    }

    /** The JWKS address to use for {@see current()}, or null to discover it. */
    public function jwksUri(): ?string
    {
        if (!$this->setByEnvironment()) {
            return null;
        }
        $value = $this->env('MCP_OAUTH_JWKS_URI');

        return $value === '' ? null : $value;
    }

    /** The saved issuer, read again after a short while. */
    public function saved(): ?string
    {
        if ($this->settings === null) {
            return null;
        }
        $now = ($this->clock)();
        if ($this->hasRemembered && $now < $this->rememberedUntil) {
            return $this->remembered;
        }

        try {
            $value = self::normalise($this->settings->get(self::SETTING));
        } catch (\Throwable) {
            // Before migrations have run, or the database is away: OAuth stays off.
            $value = null;
        }

        $this->remembered = $value;
        $this->rememberedUntil = $now + self::REMEMBER_SECONDS;
        $this->hasRemembered = true;

        return $value;
    }

    /** Save the issuer Connect to Whity ID was given. */
    public function save(string $issuer): void
    {
        $normalised = self::normalise($issuer);
        if ($normalised === null || $this->settings === null) {
            return;
        }
        $this->settings->set(self::SETTING, $normalised);
        $this->forget();
    }

    /** Remove the saved issuer (Disconnect). */
    public function clear(): void
    {
        $this->settings?->delete(self::SETTING);
        $this->forget();
    }

    /** Read the saved issuer again on the next use. */
    public function forget(): void
    {
        $this->hasRemembered = false;
        $this->remembered = null;
        $this->rememberedUntil = 0;
    }

    private function env(string $name): string
    {
        if ($this->env !== null) {
            $value = $this->env[$name] ?? '';
        } else {
            $value = $_ENV[$name] ?? getenv($name);
        }

        return is_string($value) ? trim($value) : '';
    }

    private static function normalise(?string $issuer): ?string
    {
        $issuer = $issuer === null ? '' : rtrim(trim($issuer), '/');

        return $issuer === '' ? null : $issuer;
    }
}
