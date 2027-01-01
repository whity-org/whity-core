<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Connectors\ConnectionRefused;
use Whity\Core\Connectors\ConnectionService;
use Whity\Core\Connectors\ConnectionStore;
use Whity\Core\Connectors\Connectors;
use Whity\Core\Connectors\ExternalLinks;
use Whity\Core\Connectors\SendingRecords;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Sdk\Connectors\ApiKeySignIn;
use Whity\Sdk\Connectors\Connector;
use Whity\Sdk\Connectors\FindsRecord;
use Whity\Sdk\Connectors\OAuth2SignIn;
use Whity\Sdk\Connectors\SyncJob;

/**
 * Connected products (WHIT-1583, design section 46 §6.1, §9,
 * docs/design/46-connector-framework.md §6). Every route needs
 * `connections:manage`.
 *
 *   GET    /api/connections/products                 what this workspace can connect, and its connections
 *   POST   /api/connections/products                 connect: with typed values, or the address to sign in at
 *   POST   /api/connections/products/oauth           finish a sign-in: the `state` and `code` the product sent back
 *   GET    /api/connections/products/{id}            one, with its jobs and first-sync preview
 *   GET    /api/connections/products/{id}/log        what it did, newest first (`?before=`)
 *   PATCH  /api/connections/products/{id}            rename it
 *   POST   /api/connections/products/{id}/sign-in    sign in again
 *   POST   /api/connections/products/{id}/accept     accept the first sync
 *   POST   /api/connections/products/{id}/sync       sync now
 *   POST   /api/connections/products/{id}/unsure/{record}/send   send a record a cut-off sync was sending, or a change set aside
 *   POST   /api/connections/products/{id}/unsure/{record}/link   it's already there: link it
 *   POST   /api/connections/products/{id}/unsure/{record}/leave  leave it, don't send
 *   POST   /api/connections/products/{id}/pause, /resume, /disconnect
 *   DELETE /api/connections/products/{id}            a disconnected one, with its links and log
 *
 * Agents may read the state and the log; only people change anything. API keys
 * reach none of this. No answer ever holds a token, a key or a typed value.
 *
 * @phpstan-import-type Connection from ConnectionStore
 */
final class ConnectionsApiHandler
{
    private const LOG_PAGE = 25;
    private const UNSURE_MOST = 100;

    public function __construct(
        private readonly ConnectionService $service,
        private readonly ConnectionStore $store,
        private readonly Connectors $connectors,
        private readonly ExternalLinks $links,
        private readonly RoleChecker $roles,
    ) {
    }

    public function list(Request $request): Response
    {
        $ctx = $this->context($request, false);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId] = $ctx;

        return Response::json([
            'data' => array_map(fn (array $c): array => $this->present($c), $this->store->list($tenantId)),
            'offered' => array_map(self::product(...), $this->connectors->offered($tenantId)),
            'meta' => ['most' => ConnectionService::MOST, 'redirect_uri' => $this->service->redirectUri()],
        ]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->context($request, true);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $body = JsonBody::parsed($request);
        $provider = is_string($body['provider'] ?? null) ? $body['provider'] : '';
        $name = is_string($body['name'] ?? null) ? $body['name'] : null;
        $connector = $this->connectors->usable($tenantId, $provider);
        if ($connector === null) {
            return Response::error('This product can\'t be connected in this workspace. Turn its plugin on first.', 404, ['code' => 'product_off']);
        }

        return $this->attempt(function () use ($connector, $tenantId, $profileId, $provider, $name, $body): Response {
            if ($connector->signIn() instanceof OAuth2SignIn) {
                $started = $this->service->startOAuth($tenantId, $profileId, $provider, null, $name);

                return Response::json(['data' => $this->present($started['connection']), 'authorize_url' => $started['url']], 201);
            }
            $values = is_array($body['values'] ?? null) ? $body['values'] : [];

            return Response::json(['data' => $this->present($this->service->connectWithKey($tenantId, $profileId, $provider, $values, $name))], 201);
        });
    }

    public function finishOAuth(Request $request): Response
    {
        $ctx = $this->context($request, true);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        [$tenantId, $profileId] = $ctx;
        $body = JsonBody::parsed($request);
        $state = $body['state'] ?? null;
        $code = $body['code'] ?? null;
        if (is_string($body['error'] ?? null)) {
            return Response::error('The product didn\'t give Whity access. Nothing was connected.', 400, ['code' => 'access_denied']);
        }
        if (!is_string($state) || $state === '' || !is_string($code) || $code === '' || strlen($code) > 4000 || strlen($state) > 200) {
            return Response::error('This sign-in is incomplete. Start it again from Settings › Connections.', 422, ['code' => 'sign_in_old']);
        }

        return $this->attempt(fn (): Response => Response::json(['data' => $this->present($this->service->finishOAuth($tenantId, $profileId, $state, $code))]));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->with($request, $params, false, function (array $connection, int $profileId) use ($request): Response {
            $tenantId = $connection['tenant_id'];
            $connector = $this->connectors->get($connection['provider']);
            $jobs = [];
            foreach ($this->store->jobs($tenantId, $connection['id']) as $row) {
                $declared = $connector === null ? null : Connectors::job($connector, $row['job']);
                $jobs[] = [
                    'key' => $row['job'],
                    'label' => $declared?->label,
                    'record_type' => $declared?->recordType,
                    'direction' => $declared?->direction,
                    'every_minutes' => $declared?->minutes(),
                    'next_run_at' => self::iso($row['next_run_at']),
                    'last_run_at' => self::iso($row['last_run_at']),
                    'last_success_at' => self::iso($row['last_success_at']),
                    'failures' => $row['failures'],
                    'last_error' => $row['last_error'],
                ];
            }

            return Response::json(['data' => $this->present($connection) + [
                'jobs' => $jobs,
                'links' => $this->links->count($tenantId, $connection['id']),
                'unsure' => $this->waiting($connection, $profileId, $this->isAgent($request), false),
                'not_sent' => $this->waiting($connection, $profileId, $this->isAgent($request), true),
                'log' => array_map(self::logLine(...), $this->store->logPage($tenantId, $connection['id'], self::LOG_PAGE)),
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function log(Request $request, array $params): Response
    {
        return $this->with($request, $params, false, function (array $connection) use ($request): Response {
            parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $inPath);
            $before = $_GET['before'] ?? $inPath['before'] ?? null;
            $rows = $this->store->logPage($connection['tenant_id'], $connection['id'], self::LOG_PAGE, is_string($before) && ctype_digit($before) ? (int) $before : null);

            return Response::json(['data' => array_map(self::logLine(...), $rows)]);
        });
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $connection, int $profileId) use ($request): Response {
            $name = JsonBody::parsed($request)['name'] ?? null;

            return $this->attempt(fn (): Response => Response::json(['data' => $this->present(
                $this->service->rename($connection['tenant_id'], $profileId, $connection['id'], is_string($name) ? $name : '')
            )]));
        });
    }

    /** @param array<string, string> $params */
    public function signIn(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, function (array $connection, int $profileId) use ($request): Response {
            $tenantId = $connection['tenant_id'];
            $connector = $this->connectors->usable($tenantId, $connection['provider']);
            if ($connector === null) {
                return Response::error('This product can\'t be connected in this workspace. Turn its plugin on first.', 404, ['code' => 'product_off']);
            }
            if ($connection['status'] === ConnectionStore::DISCONNECTED) {
                return Response::error('This connection was disconnected. Connect the product again.', 409, ['code' => 'connection_ended']);
            }

            return $this->attempt(function () use ($connector, $connection, $tenantId, $profileId, $request): Response {
                if ($connector->signIn() instanceof OAuth2SignIn) {
                    $started = $this->service->startOAuth($tenantId, $profileId, $connection['provider'], $connection['id'], null);

                    return Response::json(['data' => $this->present($started['connection']), 'authorize_url' => $started['url']]);
                }
                $values = JsonBody::parsed($request)['values'] ?? [];

                return Response::json(['data' => $this->present($this->service->signInWithKey($tenantId, $profileId, $connection['id'], is_array($values) ? $values : []))]);
            });
        });
    }

    /** @param array<string, string> $params */
    public function accept(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->accept($c['tenant_id'], $p, $c['id']));
    }

    /** @param array<string, string> $params */
    public function sync(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c): array => $this->service->syncNow($c['tenant_id'], $c['id']));
    }

    /** @param array<string, string> $params */
    public function sendAgain(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->sendAgain($c['tenant_id'], $p, $c['id'], (int) ($params['record'] ?? 0)));
    }

    /** @param array<string, string> $params */
    public function linkFound(Request $request, array $params): Response
    {
        $external = JsonBody::parsed($request)['found'] ?? null;

        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->linkFound($c['tenant_id'], $p, $c['id'], (int) ($params['record'] ?? 0), is_string($external) ? $external : ''));
    }

    /** @param array<string, string> $params */
    public function leaveRecord(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->leaveRecord($c['tenant_id'], $p, $c['id'], (int) ($params['record'] ?? 0)));
    }

    /** @param array<string, string> $params */
    public function pause(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->pause($c['tenant_id'], $p, $c['id']));
    }

    /** @param array<string, string> $params */
    public function resume(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->resume($c['tenant_id'], $p, $c['id']));
    }

    /** @param array<string, string> $params */
    public function disconnect(Request $request, array $params): Response
    {
        return $this->act($request, $params, fn (array $c, int $p): array => $this->service->disconnect($c['tenant_id'], $p, $c['id']));
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        return $this->with($request, $params, true, fn (array $connection, int $profileId): Response => $this->attempt(function () use ($connection, $profileId): Response {
            $this->service->delete($connection['tenant_id'], $profileId, $connection['id']);

            return Response::json(['data' => ['deleted' => true]]);
        }));
    }

    /**
     * @param array<string, string> $params
     * @param \Closure(Connection, int): Connection $do
     */
    private function act(Request $request, array $params, \Closure $do): Response
    {
        return $this->with($request, $params, true, fn (array $connection, int $profileId): Response => $this->attempt(
            fn (): Response => Response::json(['data' => $this->present($do($connection, $profileId))])
        ));
    }

    /** @param \Closure(): Response $then */
    private function attempt(\Closure $then): Response
    {
        try {
            return $then();
        } catch (ConnectionRefused $e) {
            return Response::error($e->sentence, $e->status, ($e->why === null ? [] : ['code' => $e->why]) + $e->values);
        }
    }

    /**
     * @param array<string, string> $params
     * @param \Closure(Connection, int): Response $then
     */
    private function with(Request $request, array $params, bool $change, \Closure $then): Response
    {
        $ctx = $this->context($request, $change);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        $connection = $this->store->get($ctx[0], (int) ($params['id'] ?? 0));

        return $connection === null ? Response::error('Connection not found', 404, ['code' => 'connection_gone']) : $then($connection, $ctx[1]);
    }

    /** @return array{0: int, 1: int}|Response workspace, person */
    private function context(Request $request, bool $change): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $tenantId === 0 || $profileId === null) {
            return Response::error('Authentication required', 401);
        }
        // Agents look and never touch (section 46 §9); API keys reach none of this.
        $agent = $this->isAgent($request);
        if (ActiveApiKey::current() !== null || ($actor->type ?? null) === ApiKeyGate::CLAIM_TYPE || ($agent && $change)
            || !$this->roles->hasPermissionForProfile($profileId, CorePermissions::CONNECTIONS_MANAGE, $tenantId)) {
            return Response::error('Forbidden', 403);
        }

        return [$tenantId, $profileId];
    }

    private function isAgent(Request $request): bool
    {
        return \Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent() || ($request->user->type ?? null) === 'mcp';
    }

    /**
     * What waits for a person: new records that may or may not have reached the
     * other product, or changes that didn't. The name only for somebody who may see that kind of record.
     *
     * @param Connection $connection
     * @return list<array<string, mixed>>
     */
    private function waiting(array $connection, int $profileId, bool $agent, bool $changes): array
    {
        $tenantId = $connection['tenant_id'];
        $names = !$agent && $this->roles->hasPermissionForProfile($profileId, CorePermissions::CONTACTS_READ, $tenantId);
        $finds = $this->connectors->get($connection['provider']) instanceof FindsRecord;
        $sending = new SendingRecords($this->store->pdo());
        do {
            $found = [];
            $gone = 0;
            $rows = $changes ? $sending->notSent($tenantId, $connection['id'], self::UNSURE_MOST) : $sending->unsure($tenantId, $connection['id'], self::UNSURE_MOST);
            foreach ($rows as $row) {
                $type = $this->connectors->recordType($row['record_type']);
                $record = $type?->find($tenantId, $row['whity_id']);
                if ($type !== null && $record === null) {
                    // Archived in Whity since: nothing to send, and it mustn't hide the others.
                    $sending->become($tenantId, $row['id'], SendingRecords::GONE, gmdate('Y-m-d H:i:s'));
                    $gone++;
                    continue;
                }
                $found[] = [$row, $record];
            }
        } while ($gone > 0 && count($rows) === self::UNSURE_MOST);

        $out = [];
        foreach ($found as [$row, $record]) {
            $name = $record['fields']['name'] ?? null;
            $named = $names && $row['record_type'] === SyncJob::CONTACT;
            $out[] = [
                'id' => $row['id'],
                'record_type' => $row['record_type'],
                'whity_id' => $row['whity_id'],
                'name' => $named && is_string($name) ? $name : null,
                'twice' => $row['state'] === SendingRecords::TWICE,
                // Offered only where the product can be asked whether it still has it.
                'found' => $finds && $row['state'] === SendingRecords::UNSURE && $row['found_id'] !== null ? ['id' => $row['found_id'], 'name' => $named ? $row['found_name'] : null] : null,
                'since' => self::iso($row['created_at']),
            ];
        }

        return $out;
    }

    /**
     * @param Connection $c
     * @return array<string, mixed>
     */
    private function present(array $c): array
    {
        $connector = $this->connectors->get($c['provider']);

        return [
            'id' => $c['id'],
            'provider' => $c['provider'],
            'product' => $connector?->label() ?? ['en' => $c['provider'], 'ar' => $c['provider']],
            'offered' => $this->connectors->isOffered($c['tenant_id'], $c['provider']),
            'name' => $c['name'],
            'status' => $c['status'],
            'sign_in' => $c['auth_kind'],
            'account' => $c['account_label'],
            'scopes' => $c['scopes'],
            'profile_id' => $c['profile_id'],
            'preview' => $c['preview'],
            'last_error' => $c['last_error'],
            'attention_since' => self::iso($c['attention_since']),
            'last_sync_at' => self::iso($c['last_sync_at']),
            'disconnected_at' => self::iso($c['disconnected_at']),
            'created_at' => self::iso($c['created_at']),
        ];
    }

    /** @return array<string, mixed> */
    private static function product(Connector $connector): array
    {
        $signIn = $connector->signIn();

        return [
            'key' => $connector->key(),
            'label' => $connector->label(),
            'sign_in' => $signIn instanceof ApiKeySignIn
                ? ['kind' => 'api_key', 'fields' => array_map(static fn (array $f): array => [
                    'key' => $f['key'], 'label' => $f['label'], 'secret' => (bool) ($f['secret'] ?? false), 'url' => (bool) ($f['url'] ?? false),
                ], $signIn->fields)]
                : ['kind' => 'oauth2', 'scopes' => $signIn->scopes],
            'jobs' => array_map(static fn ($job): array => [
                'key' => $job->key, 'label' => $job->label, 'record_type' => $job->recordType, 'direction' => $job->direction, 'every_minutes' => $job->minutes(),
            ], $connector->syncJobs()),
        ];
    }

    /**
     * @param array{id: int, job: ?string, kind: string, level: string, message: ?string, counts: ?array<string, int>, record_type: ?string, whity_id: ?int, external_id: ?string, created_at: string} $row
     * @return array<string, mixed>
     */
    private static function logLine(array $row): array
    {
        return ['created_at' => self::iso($row['created_at'])] + $row;
    }

    private static function iso(?string $at): ?string
    {
        return $at === null || $at === '' ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC'));
    }
}
