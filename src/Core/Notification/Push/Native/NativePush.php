<?php

declare(strict_types=1);

namespace Whity\Core\Notification\Push\Native;

use Psr\Log\LoggerInterface;

/**
 * Push to the person's phones running the Whity app (design 45 §9.2, MK10,
 * WHIT-1594): FCM for Android, Apple's service for iPhones.
 *
 * It is part of the `push` channel ({@see \Whity\Core\Notification\Push\PushTransport}):
 * a person who turned push on for a kind of notification gets it in the
 * browser and on the phone alike, with the same quiet hours and the same
 * limits, decided there. This only delivers.
 *
 * A token the provider says is gone is forgotten at once; one that keeps
 * failing goes after {@see self::MAX_FAILURES}. A provider the server has no
 * credentials for is skipped, and its devices are left as they are.
 */
final class NativePush
{
    public const MAX_FAILURES = 10;

    /** @var array<string, NativePushSender> */
    private array $senders = [];

    /** @param list<NativePushSender> $senders */
    public function __construct(
        private readonly PushDeviceRepository $devices,
        array $senders,
        private readonly ?LoggerInterface $logger = null,
    ) {
        foreach ($senders as $sender) {
            $this->senders[$sender->provider()] = $sender;
        }
    }

    /**
     * The push as the server is set up: FCM and Apple from their environment.
     *
     * @param array<string, mixed> $env
     */
    public static function fromEnv(\PDO $pdo, array $env, ?LoggerInterface $logger = null): self
    {
        $http = new CurlNativePushHttp();

        return new self(new PushDeviceRepository($pdo), [FcmSender::fromEnv($env, $http), ApnsSender::fromEnv($env, $http)], $logger);
    }

    /** Whether the person has a phone a push can reach now. */
    public function reaches(int $profileId): bool
    {
        foreach ($this->devices->forPerson($profileId) as $device) {
            if (($this->senders[$device['provider']] ?? null)?->configured() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{title: string, body: string, url: string, tag: string, tenant_id: int, urgent: bool, type?: string, id?: string, private?: bool, event?: string, pairing?: string} $push
     * @return array{sent: int, retry: int} how many phones took it, and how many may later
     */
    public function toPerson(int $profileId, array $push): array
    {
        return $this->deliver($profileId, $this->devices->forPerson($profileId), $push);
    }

    /**
     * To the phones the person registered from one sign-in session, or to all
     * of their phones when that session registered none (whity-desktop ADR
     * 0006, WHIT-1672: a desktop wakes the phone it is paired with).
     *
     * @param array{title: string, body: string, url: string, tag: string, tenant_id: int, urgent: bool, type?: string, id?: string, private?: bool, event?: string, pairing?: string} $push
     * @return array{sent: int, retry: int}
     */
    public function toSession(int $profileId, int $sessionId, array $push): array
    {
        $devices = $this->devices->forSession($profileId, $sessionId);

        return $this->deliver($profileId, $devices !== [] ? $devices : $this->devices->forPerson($profileId), $push);
    }

    /**
     * @param list<array{id: int, provider: string, platform: string, app_id: string, token: string, device_name: string, app_version: string, failures: int, created_at: string, last_success_at: string|null}> $devices
     * @param array{title: string, body: string, url: string, tag: string, tenant_id: int, urgent: bool, type?: string, id?: string, private?: bool, event?: string, pairing?: string} $push
     * @return array{sent: int, retry: int}
     */
    private function deliver(int $profileId, array $devices, array $push): array
    {
        $sent = 0;
        $retry = 0;
        foreach ($devices as $device) {
            $sender = $this->senders[$device['provider']] ?? null;
            if ($sender === null || !$sender->configured()) {
                continue;
            }
            try {
                $outcome = $sender->send($device, $push);
            } catch (\Throwable $e) {
                $this->logger?->warning('[push] a phone push failed', ['device_id' => $device['id'], 'provider' => $device['provider'], 'error' => $e->getMessage()]);
                $outcome = NativePushSender::RETRY;
            }
            if ($outcome === NativePushSender::SENT) {
                $sent++;
                $this->devices->markSuccess($profileId, $device['id']);
                continue;
            }
            if ($outcome === NativePushSender::GONE) {
                $this->devices->delete($profileId, $device['id']);
                continue;
            }
            if ($outcome === NativePushSender::RETRY) {
                $retry++;
            }
            $this->devices->markFailure($profileId, $device['id']);
            if ($device['failures'] + 1 >= self::MAX_FAILURES) {
                $this->devices->delete($profileId, $device['id']);
            }
            $this->logger?->info('[push] a phone push was refused', ['device_id' => $device['id'], 'provider' => $device['provider'], 'outcome' => $outcome]);
        }

        return ['sent' => $sent, 'retry' => $retry];
    }
}
