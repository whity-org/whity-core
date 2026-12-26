<?php

declare(strict_types=1);

namespace Whity\Sdk\Http;

/**
 * Two people editing one record (SDK 1.277).
 *
 * Whity's record pages and forms send the version of the record a person
 * opened. When it changed since, refuse the save: the page shows what the
 * other person saved, keeps everything that was typed, and lets the person
 * choose.
 *
 *     // On every record you hand out, so the page has a version to send:
 *     return $public + [RecordVersion::KEY => RecordVersion::of($public)];
 *
 *     // Where you save, in the transaction that writes, with the row locked:
 *     if (!RecordVersion::matches($request, RecordVersion::of($current))) {
 *         return RecordVersion::conflict($currentWithItsVersion, $savedByName, $savedAt);
 *     }
 *
 * The version travels in `If-Match`. A request without one is saved as before,
 * so another app that doesn't know about versions keeps working. Every plugin
 * whose list doesn't carry the key is unaffected.
 *
 * {@see \Whity\Sdk\Sync\SyncController} has versions of its own, which the
 * pages send and understand too.
 */
final class RecordVersion
{
    /** The key a record carries its version under; no field can be called this. */
    public const KEY = '_version';

    /** `details.reason` of a refusal. */
    public const REASON = 'record_changed';

    /**
     * A version made from what the record says, for a table without a version
     * column. It changes when a value does. Leave out what changes by itself,
     * such as a view counter.
     *
     * @param array<array-key, mixed> $record
     */
    public static function of(array $record): string
    {
        unset($record[self::KEY]);

        return substr(hash('sha256', json_encode(self::ordered($record), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE)), 0, 32);
    }

    /** The version the caller opened, or null when they sent none. */
    public static function sent(Request $request): ?string
    {
        $header = $request->getHeader('If-Match');
        if (!is_string($header)) {
            return null;
        }
        $version = trim((string) preg_replace('/^\s*W\//', '', $header), "\" \t");

        return $version === '' || $version === '*' ? null : $version;
    }

    /** Whether the save may go on: no version was sent, or it is still the current one. */
    public static function matches(Request $request, string|int $current): bool
    {
        $sent = self::sent($request);

        return $sent === null || hash_equals((string) $current, $sent);
    }

    /**
     * The refusal the pages understand.
     *
     * @param array<string, mixed>       $current the record as it is now, with its version under {@see self::KEY}
     * @param string|null                $savedBy the name of who saved it, when you know
     * @param \DateTimeInterface|null    $savedAt when, when you know
     */
    public static function conflict(array $current, ?string $savedBy = null, ?\DateTimeInterface $savedAt = null): Response
    {
        return Response::json([
            'error' => 'Somebody saved this record after you opened it, so your change was not saved.',
            'details' => [
                'reason' => self::REASON,
                'savedBy' => $savedBy,
                'savedAt' => $savedAt === null ? null : gmdate('Y-m-d\TH:i:s\Z', $savedAt->getTimestamp()),
            ],
            'current' => $current,
        ], 409);
    }

    /** The same record in any key order has one version. */
    private static function ordered(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::ordered(...), $value);
    }

    /**
     * Static helpers only: never instantiated.
     */
    private function __construct()
    {
    }
}
