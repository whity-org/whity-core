<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

/**
 * Whether the render service can print for this app, and if not, why not and
 * what fixes it (WHIT-1001).
 *
 * Two sentences, on purpose, because they have two readers:
 *
 * - `message` may reach anyone whose print failed. It names the KIND of fault
 *   and nothing about the deployment: no URL, no secret, no host. It is what a
 *   503 from a document route says instead of a bare "unavailable".
 * - `fix` is for the operator, and is only shown on the admin status line and
 *   by `whity-cli render:check`. It says exactly what to change.
 *
 * Version numbers appear in both. They are not a secret: `GET /api/health`
 * already publishes the app's, and the mismatch is the thing to fix.
 */
final class RenderReadiness
{
    /** Ready to print. */
    public const READY = 'ready';
    /** RENDER_SERVICE_URL is empty. */
    public const NOT_CONFIGURED = 'not_configured';
    /** RENDER_SHARED_SECRET is unset or under 32 characters on the app. */
    public const SECRET_MISSING = 'secret_missing';
    /** Nothing answered at RENDER_SERVICE_URL. */
    public const UNREACHABLE = 'unreachable';
    /** The render service answered but refused the app's secret. */
    public const SECRET_MISMATCH = 'secret_mismatch';
    /**
     * The render service does not print this app's documents: it neither serves
     * the app's render contract ({@see RenderContract}) nor is of its release.
     */
    public const VERSION_MISMATCH = 'version_mismatch';

    /** The smallest secret either side accepts. */
    public const MIN_SECRET_LENGTH = 32;

    private function __construct(
        public readonly string $state,
        public readonly string $appVersion,
        public readonly ?string $renderVersion,
        public readonly string $message,
        public readonly string $fix,
        private readonly bool $setUp = true,
        /** The newest contract a ready renderer serves; null when it does not say. */
        public readonly ?int $contract = null,
    ) {
    }

    /**
     * Whether anyone has set printing up here at all. False means there is
     * nothing to be down: no URL, or no secret. A secret that is there but too
     * short is a set-up that doesn't work.
     */
    public function isSetUp(): bool
    {
        return $this->setUp;
    }

    public function isReady(): bool
    {
        return $this->state === self::READY;
    }

    public static function ready(string $appVersion, ?string $renderVersion, ?int $contract = null): self
    {
        return new self(
            self::READY,
            $appVersion,
            $renderVersion,
            'The document renderer is connected',
            '',
            contract: $contract,
        );
    }

    public static function notConfigured(string $appVersion): self
    {
        return new self(
            self::NOT_CONFIGURED,
            $appVersion,
            null,
            'Document rendering is not set up on this instance',
            'Set RENDER_SERVICE_URL on the app (normally http://render:8130) and start the render service. '
                . 'See docs/wiki/Document-Render-Service.md, "Set up rendering".',
            false,
        );
    }

    /** @param bool $tooShort There is a secret, of fewer than {@see MIN_SECRET_LENGTH} characters. */
    public static function secretMissing(string $appVersion, bool $tooShort = false): self
    {
        return new self(
            self::SECRET_MISSING,
            $appVersion,
            null,
            'Document rendering is not set up on this instance',
            'Set RENDER_SHARED_SECRET to the same random value, at least ' . self::MIN_SECRET_LENGTH
                . ' characters, on the app and on the render service (for example the output of '
                . '`openssl rand -hex 32`), then restart both. `whity install` writes one for you.',
            $tooShort,
        );
    }

    public static function unreachable(string $appVersion, string $baseUrl): self
    {
        return new self(
            self::UNREACHABLE,
            $appVersion,
            null,
            'The document renderer is not reachable',
            'Start the render service: add `render` to COMPOSE_PROFILES in .env (or run '
                . '`docker compose --profile render up -d`), and check that RENDER_SERVICE_URL ('
                . $baseUrl . ') reaches it from the app container.',
        );
    }

    public static function secretMismatch(string $appVersion, ?string $renderVersion): self
    {
        return new self(
            self::SECRET_MISMATCH,
            $appVersion,
            $renderVersion,
            'The document renderer refused this app\'s key',
            'RENDER_SHARED_SECRET differs between the app and the render service, or the render '
                . 'service has none of at least ' . self::MIN_SECRET_LENGTH . ' characters. Set the same '
                . 'value on both and restart both. A renderer shared by several apps lists each app\'s own '
                . 'secret in RENDER_SHARED_SECRETS.',
        );
    }

    /**
     * @param RenderContract|null $contract What the renderer says it serves, when it says.
     * @param int                 $needed   The contract this app is written for.
     */
    public static function versionMismatch(
        string $appVersion,
        ?string $renderVersion,
        ?RenderContract $contract = null,
        int $needed = RenderContract::CURRENT,
    ): self {
        $atLeast = min($needed, RenderContract::ORDINARY);
        $reported = $renderVersion ?? 'an unknown version';
        $why = match (true) {
            $contract?->current === null => 'It does not say which render contracts it serves, so only the same version is accepted.',
            $contract->current < $atLeast => 'It is too old: it serves render contract ' . $contract->describe() . ' and this app needs ' . $atLeast . '.',
            default => 'It is too new: it serves render contract ' . $contract->describe() . ' and this app still prints by ' . $needed . '.',
        };

        return new self(
            self::VERSION_MISMATCH,
            $appVersion,
            $renderVersion,
            'The document renderer is version ' . $reported . ' and does not print for this app\'s version, '
                . $appVersion . ', so printing is paused',
            $why . ' Point RENDER_SERVICE_URL at a renderer that serves this app: ghcr.io/whity-org/whity-core/render:v'
                . $appVersion . ' always does (with the published compose files, set WHITY_VERSION to v' . $appVersion
                . ' and run `docker compose up -d`). To try another one before switching to it, run '
                . '`php bin/whity-cli render:check --url=<its address>` on this app.',
        );
    }

    /**
     * @return array{state: string, ready: bool, app_version: string, render_version: ?string, message: string, fix: string}
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'ready' => $this->isReady(),
            'app_version' => $this->appVersion,
            'render_version' => $this->renderVersion,
            'message' => $this->message,
            'fix' => $this->fix,
        ];
    }
}
