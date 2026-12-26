<?php

declare(strict_types=1);

namespace Whity\Core\Realtime;

use Closure;
use Firebase\JWT\JWT;

/**
 * Tells open browsers that something changed, through the Mercure hub built
 * into FrankenPHP (design section 47 §4, WC.1, WHIT-1495;
 * `docker/realtime.caddyfile`).
 *
 * A nudge carries ids only, never a message's words: the browser then asks the
 * API, which checks who may read what as it always does. Each person has one
 * topic per workspace and their token opens only that one, so nobody can
 * listen in on someone else.
 *
 * A nudge is a courtesy, never a duty. Where there is no hub (a queue worker,
 * the CLI, another web server) nothing is sent, and browsers find the change on
 * their next poll.
 */
final class RealtimeHub
{
    /** How long a listener's token lasts. The browser then asks for a new one, so leaving a workspace ends it by then at the latest. */
    public const TOKEN_SECONDS = 300;

    /** Names this hub in its tokens, so no other Whity token works on it. Never looked up. */
    private const RESOURCE = 'https://realtime.whity.invalid';
    private const ISSUER = 'whity-realtime';

    /** Closes the line that hears it, on whatever topic: only {@see self::endLine()} may say it. */
    private const ENDED = ['access' => 'ended'];

    /** @var (Closure(list<string>, string): void)|null */
    private readonly ?Closure $publish;

    /** @param (Closure(list<string>, string): void)|null $publish for tests; the built-in hub when null */
    public function __construct(private readonly string $secret, ?Closure $publish = null)
    {
        $builtIn = 'mercure_publish';
        $this->publish = $publish ?? (function_exists($builtIn)
            ? static function (array $topics, string $data) use ($builtIn): void {
                $builtIn($topics, $data, true);
            }
            : null);
    }

    /**
     * @param list<int>                 $profileIds
     * @param array<string, int|string> $data
     */
    public function toPeople(int $tenantId, array $profileIds, array $data): void
    {
        $this->send(array_map(static fn (int $id): string => self::personTopic($tenantId, $id), array_values(array_unique($profileIds))), $data);
    }

    /**
     * To everyone in the workspace who may read customer conversations.
     *
     * @param array<string, int|string> $data
     */
    public function toCustomerReaders(int $tenantId, array $data): void
    {
        $this->send([self::customersTopic($tenantId)], $data);
    }

    /**
     * Close this person's open lines in the workspace now. The web server that
     * holds them reads this (`web/app/api/live-updates/route.ts`); without it a
     * line lasts until its token does.
     */
    public function endLine(int $tenantId, int $profileId): void
    {
        $this->say([self::accessTopic($tenantId, $profileId)], self::ENDED);
    }

    /** Whether there is a hub here to publish to (the web server's built-in one). */
    public function available(): bool
    {
        return $this->publish !== null;
    }

    /**
     * Tell a remote party that frames are waiting (whity-desktop ADR 0006,
     * WHIT-1672). Carries the frame's seq, never the frame.
     *
     * @param array<string, int|string> $data
     */
    public function toRemote(string $topic, array $data): void
    {
        $this->send([$topic], $data);
    }

    /** A desktop's private relay topic. */
    public static function remoteDeviceTopic(int $tenantId, int $deviceId): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/remote/devices/{$deviceId}";
    }

    /** A phone sign-in session's private relay topic. */
    public static function remoteSessionTopic(int $tenantId, int $sessionId): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/remote/sessions/{$sessionId}";
    }

    /** The private topic of a computer that prints for a workspace (WHIT-2155). */
    public static function runnerTopic(int $tenantId, int $computerId): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/runners/{$computerId}";
    }

    /** Tell a printing computer to look: a job waits, or what it may do changed. Says nothing more. */
    public function toRunner(int $tenantId, int $computerId): void
    {
        $this->send([self::runnerTopic($tenantId, $computerId)], ['runner' => 'look']);
    }

    /**
     * The token that opens exactly one remote party's topic.
     *
     * @return array{token: string, topic: string, expires_in: int}
     */
    public function remoteSubscription(string $topic): array
    {
        return ['token' => $this->subscriberToken([$topic]), 'topic' => $topic, 'expires_in' => self::TOKEN_SECONDS];
    }

    /**
     * To everyone in the workspace whose token opens this plugin topic: those
     * who hold its permission where the plugin is on (SDK 1.223, #2862).
     * The data says only which topic changed, and of what.
     *
     * @param array<string, int|string> $data
     */
    public function toPluginTopic(int $tenantId, string $pluginSlug, string $topic, array $data): void
    {
        $this->send([self::pluginTopic($tenantId, $pluginSlug, $topic)], $data);
    }

    /**
     * What a person listens to here, and the token that opens it.
     *
     * @param list<array{plugin: string, topic: string}> $pluginTopics the plugin topics this person may hear here ({@see PluginLiveTopics::readableBy()})
     * @param bool $chats whether team chat is for them; without it only the plugin topics
     * @return array{token: string, topics: list<string>, expires_in: int}
     */
    public function subscription(int $tenantId, int $profileId, bool $readsCustomers, array $pluginTopics = [], bool $chats = true): array
    {
        $topics = $chats ? [self::personTopic($tenantId, $profileId)] : [];
        if ($readsCustomers) {
            $topics[] = self::customersTopic($tenantId);
        }
        foreach ($pluginTopics as $pluginTopic) {
            $topics[] = self::pluginTopic($tenantId, $pluginTopic['plugin'], $pluginTopic['topic']);
        }
        if ($topics !== []) {
            $topics[] = self::accessTopic($tenantId, $profileId);
        }

        return ['token' => $this->subscriberToken($topics), 'topics' => $topics, 'expires_in' => self::TOKEN_SECONDS];
    }

    /** @param list<string> $topics */
    private function subscriberToken(array $topics): string
    {
        $now = time();

        return JWT::encode([
            'iss' => self::ISSUER,
            'aud' => self::RESOURCE,
            'iat' => $now,
            'exp' => $now + self::TOKEN_SECONDS,
            'authorization_details' => [[
                'type' => 'https://mercure.rocks/authorization-detail',
                'actions' => ['subscribe'],
                'topics' => array_map(static fn (string $t): array => ['match' => $t], $topics),
            ]],
        ], $this->secret, 'HS256', null, ['typ' => 'at+jwt']);
    }

    /**
     * @param list<string>              $topics
     * @param array<string, int|string> $data
     */
    private function send(array $topics, array $data): void
    {
        if ($data !== self::ENDED) {
            $this->say($topics, $data);
        }
    }

    /**
     * @param list<string>              $topics
     * @param array<string, int|string> $data
     */
    private function say(array $topics, array $data): void
    {
        if ($this->publish === null || $topics === []) {
            return;
        }
        try {
            ($this->publish)($topics, json_encode($data, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            // The change itself is saved; browsers find it on their next poll.
        }
    }

    private static function personTopic(int $tenantId, int $profileId): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/people/{$profileId}";
    }

    /** Only core says anything here, unlike a plugin's topics. */
    private static function accessTopic(int $tenantId, int $profileId): string
    {
        return self::personTopic($tenantId, $profileId) . '/access';
    }

    private static function customersTopic(int $tenantId): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/customers";
    }

    private static function pluginTopic(int $tenantId, string $pluginSlug, string $topic): string
    {
        return self::RESOURCE . "/workspaces/{$tenantId}/plugins/" . rawurlencode($pluginSlug) . '/topics/' . rawurlencode($topic);
    }
}
