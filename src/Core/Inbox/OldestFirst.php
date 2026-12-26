<?php

declare(strict_types=1);

namespace Whity\Core\Inbox;

use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxOrder;

/**
 * The Inbox's other order (WHIT-2151): urgent first, then whoever has waited the
 * longest. Also a position in it, for the next page.
 *
 * A form counts from the day it was first sent, not the day it reached this
 * person: moving forms to another route, or sending one back for changes, must
 * not cost anybody their place. Everything else counts from when it arrived.
 *
 * Ties go by source, then id, both ascending, so the order is total.
 */
final class OldestFirst
{
    private function __construct(
        private readonly bool $urgent,
        private readonly int $since,
        private readonly string $source,
        private readonly string $id,
    ) {
    }

    public static function at(string $source, InboxItem $item): self
    {
        $sent = ($item->meta['subject_type'] ?? null) === FormSubmissionRouteSubject::TYPE ? ($item->meta['sent_at'] ?? null) : null;

        return new self(
            $item->urgent,
            // A date nobody can read is the oldest, as in the SDK's order.
            (is_string($sent) ? InboxOrder::epochMicros($sent) : null) ?? InboxOrder::epochMicros($item->timestamp) ?? PHP_INT_MIN,
            $source,
            $item->id,
        );
    }

    /** Negative when this one comes first. */
    public function compare(self $other): int
    {
        return $other->urgent <=> $this->urgent
            ?: $this->since <=> $other->since
            ?: strcmp($this->source, $other->source)
            ?: (self::isNumber($this->id) && self::isNumber($other->id) ? (int) $this->id <=> (int) $other->id : strcmp($this->id, $other->id));
    }

    /** URL-safe and opaque to clients. Five parts, so it is never taken for the SDK's cursor of four. */
    public function encode(): string
    {
        $json = json_encode(['oldest', $this->urgent ? 1 : 0, $this->since, $this->source, $this->id], JSON_UNESCAPED_SLASHES);

        return rtrim(strtr(base64_encode((string) $json), '+/', '-_'), '=');
    }

    /** Null for anything this class did not encode. */
    public static function decode(string $encoded): ?self
    {
        $raw = strlen($encoded) > 1024 ? false : base64_decode(strtr($encoded, '-_', '+/'), true);
        $parts = $raw === false ? null : json_decode($raw, true);
        if (
            !is_array($parts) || !array_is_list($parts) || count($parts) !== 5 || $parts[0] !== 'oldest'
            || !in_array($parts[1], [0, 1], true) || !is_int($parts[2]) || !is_string($parts[3]) || !is_string($parts[4])
        ) {
            return null;
        }

        return new self($parts[1] === 1, $parts[2], $parts[3], $parts[4]);
    }

    private static function isNumber(string $id): bool
    {
        return ctype_digit($id) && strlen($id) < 19;
    }
}
