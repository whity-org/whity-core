<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * The opaque `$skiptoken` in `@odata.nextLink` (WHIT-1469, design section 43
 * §5.3, DF.6).
 *
 * It holds where the last page ended (the key, and `updated_at` when paging by
 * change), what is left of a `$top`, and the workspace, dataset and query it
 * was made for. It is signed with a key derived from the deployment's secret,
 * so it cannot be edited into another workspace's range or carried over to a
 * different query: either is refused as a cursor that does not belong here.
 */
final class FeedCursor
{
    public function __construct(private readonly string $key)
    {
        if (strlen($key) < 32) {
            throw new \InvalidArgumentException('The feed cursor key is too short');
        }
    }

    /** A key derived from the deployment's secret, kept apart from its other uses. */
    public static function fromDeploymentSecret(string $secret): self
    {
        return new self(hash('sha256', 'whity.feed.cursor|' . $secret));
    }

    /** @param array{k: int, u: string|null} $after */
    public function sign(int $tenantId, string $entitySet, string $queryHash, array $after, ?int $remaining): string
    {
        $payload = self::b64(json_encode([
            't' => $tenantId, 's' => $entitySet, 'q' => $queryHash, 'k' => $after['k'], 'u' => $after['u'], 'r' => $remaining,
        ], JSON_THROW_ON_ERROR));

        return $payload . '.' . self::b64(hash_hmac('sha256', $payload, $this->key, true));
    }

    /**
     * @return array{after: array{k: int, u: string|null}, remaining: int|null}
     * @throws FeedQueryException
     */
    public function open(string $token, int $tenantId, string $entitySet, string $queryHash): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            throw self::refused();
        }
        [$payload, $signature] = $parts;
        if (!hash_equals(self::b64(hash_hmac('sha256', $payload, $this->key, true)), $signature)) {
            throw self::refused();
        }
        $raw = base64_decode(strtr($payload, '-_', '+/'), true);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (
            !is_array($data)
            || ($data['t'] ?? null) !== $tenantId
            || ($data['s'] ?? null) !== $entitySet
            || ($data['q'] ?? null) !== $queryHash
            || !is_int($data['k'] ?? null)
            || !(is_string($data['u'] ?? null) || ($data['u'] ?? null) === null)
            || !(is_int($data['r'] ?? null) || ($data['r'] ?? null) === null)
        ) {
            throw self::refused();
        }

        return ['after' => ['k' => $data['k'], 'u' => $data['u']], 'remaining' => $data['r']];
    }

    private static function refused(): FeedQueryException
    {
        return FeedQueryException::badRequest('This page link is not valid here. Refresh the data from the start.');
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
