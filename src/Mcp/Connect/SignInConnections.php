<?php

declare(strict_types=1);

namespace Whity\Mcp\Connect;

use PDO;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\OAuth\OAuthWorkspacesHandler;

/**
 * Notices an app that connects by signing in (WHIT-1528).
 *
 * An app with an MCP token has a row whose "last used" the connect wizard waits
 * on. An app that signs in (Gemini) leaves no row here: the sign-in server keeps
 * the connection. So each handshake is counted, per person, workspace and app,
 * for an hour, and the wizard waits for the count to move. It is a signal for
 * the screen the person has open, never a record of who is connected.
 *
 * Worker-safe: the counts live in the shared store.
 */
final class SignInConnections
{
    public const TTL_SECONDS = 3600;

    /** An app that does not say which one it is. Any wizard accepts it. */
    public const UNNAMED = 'unnamed';

    /** The apps a wizard can wait for, and the words their client names hold. */
    private const APPS = ['gemini' => ['gemini', 'google']];

    /** Developer tools that also sign in. Never what someone adding Gemini waits for. */
    private const TOOLS = ['gemini-cli', 'claude', 'cursor', 'visual studio code', 'vscode', 'codex', 'windsurf', 'openai', 'chatgpt', 'n8n', 'whity', 'inspector'];

    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly PDO $db,
    ) {}

    public static function knows(string $app): bool
    {
        return isset(self::APPS[$app]);
    }

    /** The app behind an MCP client name, or null for one no wizard waits for. */
    public static function appOf(?string $clientName): ?string
    {
        $name = strtolower(trim((string) $clientName));
        if ($name === '') {
            return self::UNNAMED;
        }
        foreach (self::TOOLS as $tool) {
            if (str_contains($name, $tool)) {
                return null;
            }
        }
        foreach (self::APPS as $app => $words) {
            foreach ($words as $word) {
                if (str_contains($name, $word)) {
                    return $app;
                }
            }
        }

        // A client name this server has not met. Vendors change them, so it may
        // well be the app being waited for.
        return self::UNNAMED;
    }

    public function record(McpPrincipal $principal, ?string $clientName): void
    {
        $app = self::appOf($clientName);
        if ($app !== null) {
            $this->store->increment(self::key($principal->profileId, $principal->tenantId, $app), self::TTL_SECONDS);
        }
    }

    /**
     * How often the app has connected for this person, in each of their workspaces.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    public function of(int $profileId, string $app): array
    {
        return array_map(fn (array $workspace): array => [
            'id'    => $workspace['id'],
            'name'  => $workspace['name'],
            'count' => $this->store->count(self::key($profileId, $workspace['id'], $app))
                + $this->store->count(self::key($profileId, $workspace['id'], self::UNNAMED)),
        ], OAuthWorkspacesHandler::workspacesOf($this->db, $profileId));
    }

    private static function key(int $profileId, int $tenantId, string $app): string
    {
        return "mcp.signin:{$profileId}:{$tenantId}:{$app}";
    }
}
