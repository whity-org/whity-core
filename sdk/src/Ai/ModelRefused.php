<?php

declare(strict_types=1);

namespace Whity\Sdk\Ai;

/**
 * A call to a model that could not be made or did not come back (SDK 1.222).
 * `reason` is stable; the message is plain words and never holds a key.
 */
final class ModelRefused extends \RuntimeException implements \Whity\Sdk\SdkException
{
    /** No provider has a key for this workspace. */
    public const NO_KEY = 'no_key';
    /** The provider asked for isn't one the workspace can use, or can't do what was asked (tools on the local runner). */
    public const NOT_AVAILABLE = 'not_available';
    /** The provider turned the key down. */
    public const KEY_REJECTED = 'key_rejected';
    /** Too many requests; try again after `retryAfter` seconds when known. */
    public const RATE_LIMITED = 'rate_limited';
    /** The provider is busy or failing. */
    public const UNAVAILABLE = 'provider_unavailable';
    /** No answer in time. */
    public const TIMEOUT = 'timeout';
    /** The provider said the request is wrong (an unknown model, too long). */
    public const BAD_REQUEST = 'bad_request';

    public const REASONS = [
        self::NO_KEY, self::NOT_AVAILABLE, self::KEY_REJECTED, self::RATE_LIMITED,
        self::UNAVAILABLE, self::TIMEOUT, self::BAD_REQUEST,
    ];

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $provider = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }
}
