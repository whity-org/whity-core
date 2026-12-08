<?php

declare(strict_types=1);

namespace Whity\Sdk\Http;

/**
 * What the host tells a plugin's workspace webhook handler (SDK 1.213, WHIT-1579).
 *
 * A route declared `'public' => 'webhook'` on POST
 * `/api/<slug>/webhooks/<name>/{key}` is the address an outside service (a
 * point-of-sale, a delivery app) calls for ONE workspace. A workspace admin
 * issues the key in Settings › Public forms and pastes the whole address into
 * the outside service. The host resolves the workspace from that key alone,
 * before anything else runs, and refuses a malformed, unknown or revoked key,
 * and a key issued for another plugin or another webhook name, with the same
 * 404. {@see self::from()} reads the result: use {@see self::$tenantId} and
 * never read a workspace from a header, the query string, the Host or the body.
 *
 * The key only says WHICH workspace. It does not say the caller is who it
 * claims: verify the sender's signature over the raw body with that
 * workspace's own secret before acting on anything in it, and answer a 4xx on
 * bad input rather than throwing.
 */
final class PublicWebhook
{
    /** The request attribute the host sets. Read it through {@see self::from()}. */
    public const ATTRIBUTE = 'whity.public_webhook';

    public function __construct(
        public readonly int $tenantId,
        public readonly string $plugin,
        public readonly string $name,
    ) {
    }

    /** The gate's result for this request, or null if the host set none. */
    public static function from(Request $request): ?self
    {
        $value = $request->getAttribute(self::ATTRIBUTE);

        return $value instanceof self ? $value : null;
    }
}
