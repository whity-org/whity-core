<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

/**
 * One provider of native push: Firebase Cloud Messaging or Apple's push
 * service (WHIT-1594).
 */
interface NativePushSender
{
    /** It took the push. */
    public const SENT = 'sent';
    /** The token is gone (the app was removed, or the token replaced): forget the device. */
    public const GONE = 'gone';
    /** It may work later (no connection, too many, a fault at the provider). */
    public const RETRY = 'retry';
    /** It was refused for a reason a retry won't change (our credentials, a bad message). */
    public const FAILED = 'failed';

    public function provider(): string;

    /** Whether the server has what it needs to send through this provider. */
    public function configured(): bool;

    /**
     * @param array{token: string, platform: string, app_id: string} $device
     * @param array{title: string, body: string, url: string, tag: string, tenant_id: int, urgent: bool, type?: string, id?: string, private?: bool, event?: string, pairing?: string} $push
     * @return self::SENT|self::GONE|self::RETRY|self::FAILED
     */
    public function send(array $device, array $push): string;
}
