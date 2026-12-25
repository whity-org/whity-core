<?php

declare(strict_types=1);

namespace Whity\Api;

use Composer\Semver\Comparator;
use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;

/**
 * In-app messages for whity-mobile and whity-desktop (WHIT-1605, table
 * `app_messages`, migration 443): a banner or a card with an optional link.
 *
 * READING. `GET /api/v1/app-messages?app_id=&platform=&app_version=&workspace=`
 * is public, like `GET /api/v1/branding`: the apps ask before and after
 * sign-in. The workspace is `workspace` (a handle), else the caller's session
 * or token, else the host, else the instance. It answers the operator's
 * messages for that workspace's plan and the workspace's own, live now, for
 * this build (app id, platform, version range). Messages are public text, the
 * same for anyone asking about that workspace, so the answer is
 * `public, max-age=300` with an ETag.
 *
 * WHY ITS OWN ENDPOINT, NOT PART OF BRANDING. Branding is the same for every
 * build and changes when somebody saves it, so the apps keep it and revalidate
 * with an ETag. Messages depend on the build asking (platform, app id,
 * version) and come and go on their own dates, so they would split branding's
 * ETag per build and make it change on a timer. Counting shown and tapped
 * needs routes of its own anyway.
 *
 * COUNTING. `POST /api/v1/app-messages/{id}/shown` and `/tapped` add one to
 * a total. No person, device or address is kept with it. Only a live message
 * counts, and one address counts so many times an hour (the limiter holds a
 * hash of the address for that hour).
 *
 * WRITING. `settings:write` in a workspace manages its own messages for its
 * own apps (`/api/v1/app-messages/manage`). In the system workspace they are
 * the operator's, for every workspace, and only there can a message target
 * plans.
 *
 * Holds no request state; safe for a FrankenPHP worker.
 */
final class AppMessagesApiHandler
{
    public const PLATFORMS = AppVersionsApiHandler::PLATFORMS;
    public const STYLES = ['banner', 'card'];

    private const SYSTEM_TENANT_ID = 0;
    private const APP_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,159}$/';
    private const PLAN_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';
    private const LANGUAGE_PATTERN = '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/';
    private const TITLE_MAX = 120;
    private const BODY_MAX = 600;
    private const LABEL_MAX = 40;
    private const LIST_MAX = 50;

    /**
     * @param \Closure(Request): (int|null) $tenantFor the workspace a public request is about; null for an unknown handle
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly \Closure $tenantFor,
        private readonly ?AuditLogger $audit = null,
        private readonly ?\Closure $clock = null,
        private readonly ?SharedStoreInterface $store = null,
    ) {
    }

    /** GET /api/app-messages (public). */
    public function check(Request $request): Response
    {
        $query = self::query($request);
        $appId = self::text($query['app_id'] ?? null);
        $platform = self::text($query['platform'] ?? null);
        $version = self::text($query['app_version'] ?? null);
        if ($appId !== '' && preg_match(self::APP_ID_PATTERN, $appId) !== 1) {
            return Response::error('app_id must be a package or bundle id such as com.example.bakery.', 400);
        }
        if ($platform !== '' && !in_array($platform, self::PLATFORMS, true)) {
            return Response::error('platform must be one of: ' . implode(', ', self::PLATFORMS) . '.', 400);
        }
        if ($version !== '' && preg_match(DesktopAppUpdateApiHandler::VERSION_PATTERN, $version) !== 1) {
            return Response::error('app_version must be a version such as 1.4.0.', 400);
        }

        try {
            $tenantId = ($this->tenantFor)($request);
            if ($tenantId === null) {
                return Response::error('There is no workspace with that handle here.', 404);
            }
            $plan = $tenantId > 0 ? $this->planOf($tenantId) : '';
            $now = $this->nowSql();
            $rows = [...$this->live(self::SYSTEM_TENANT_ID, $now)];
            if ($tenantId > 0) {
                $rows = [...$rows, ...$this->live($tenantId, $now)];
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppMessagesApiHandler] check failed', $e);

            return Response::error('The messages could not be read right now.', 500);
        }

        $data = [];
        foreach ($rows as $row) {
            $message = self::present($row);
            if (self::reaches($message, (int) $row['tenant_id'], $plan, $appId, $platform, $version)) {
                $data[] = self::forApp($message, (int) $row['tenant_id']);
            }
        }

        $etag = '"' . substr(hash('sha256', (string) json_encode($data)), 0, 32) . '"';
        $headers = ['ETag' => $etag, 'Cache-Control' => 'public, max-age=300', 'Vary' => 'Cookie, Authorization, Host'];
        if (self::matches($request->getHeader('If-None-Match'), $etag)) {
            return new Response(304, '', $headers);
        }

        return Response::json(['data' => $data], 200)->withHeaders($headers);
    }

    /**
     * POST /api/app-messages/{id}/shown (public).
     *
     * @param array<string, string> $params
     */
    public function shown(Request $request, array $params = []): Response
    {
        return $this->count($request, ['id' => (string) ($params['id'] ?? ''), 'what' => 'shown']);
    }

    /**
     * POST /api/app-messages/{id}/tapped (public).
     *
     * @param array<string, string> $params
     */
    public function tapped(Request $request, array $params = []): Response
    {
        return $this->count($request, ['id' => (string) ($params['id'] ?? ''), 'what' => 'tapped']);
    }

    /**
     * POST /api/app-messages/{id}/shown and /tapped (public): one more, with
     * nobody's name on it.
     *
     * @param array<string, string> $params
     */
    private function count(Request $request, array $params = []): Response
    {
        $id = (int) ($params['id'] ?? 0);
        $what = (string) ($params['what'] ?? '');
        if ($id <= 0 || !in_array($what, ['shown', 'tapped'], true)) {
            return Response::error('Not found', 404);
        }
        $column = $what === 'shown' ? 'shown_count' : 'tapped_count';
        try {
            if ($this->store !== null) {
                $address = ClientIp::countingKey(ClientIp::fromRequest($request)) ?? 'unknown';
                $limited = RateLimits::appMessageCountsPerAddress()->take($this->store, 'app_messages:' . hash('sha256', $address));
                if ($limited !== null) {
                    return $limited;
                }
            }
            $now = $this->nowSql();
            // @tenant-guard-ignore: an anonymous total on one message by its id; nothing is read back
            $stmt = $this->pdo->prepare(
                "UPDATE app_messages SET {$column} = {$column} + 1
                  WHERE id = :id AND starts_at <= :now AND (ends_at IS NULL OR ends_at > :now2)"
            );
            $stmt->execute([':id' => $id, ':now' => $now, ':now2' => $now]);
            $counted = $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppMessagesApiHandler] count failed', $e);

            return Response::error('That could not be counted right now.', 500);
        }

        return $counted ? new Response(204) : Response::error('There is no such message showing now.', 404);
    }

    /** GET /api/app-messages/manage (settings:write): this workspace's messages, with their totals. */
    public function manageList(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM app_messages WHERE tenant_id = :tid ORDER BY starts_at DESC, id DESC');
            $stmt->execute([':tid' => $tenantId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppMessagesApiHandler] list failed', $e);

            return Response::error('The messages could not be listed right now.', 500);
        }

        return Response::json(['data' => array_map(self::present(...), $rows)], 200);
    }

    /** POST /api/app-messages/manage (settings:write). */
    public function create(Request $request): Response
    {
        return $this->save($request, null);
    }

    /**
     * PATCH /api/app-messages/manage/{id} (settings:write): replaces what is sent.
     *
     * @param array<string, string> $params
     */
    public function update(Request $request, array $params = []): Response
    {
        return $this->save($request, (int) ($params['id'] ?? 0));
    }

    /**
     * DELETE /api/app-messages/manage/{id} (settings:write).
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $id = (int) ($params['id'] ?? 0);
        try {
            $stmt = $this->pdo->prepare('DELETE FROM app_messages WHERE tenant_id = :tid AND id = :id');
            $stmt->execute([':tid' => $tenantId, ':id' => $id]);
            $deleted = $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppMessagesApiHandler] delete failed', $e);

            return Response::error('The message could not be removed right now.', 500);
        }
        if (!$deleted) {
            return Response::error('There is no such message.', 404);
        }
        $this->audit?->record('app_message.removed', [
            'tenant_id' => $tenantId,
            'actor_user_id' => self::profileId($request),
            'target_type' => 'app_message',
            'target_id' => $id,
        ]);

        return new Response(204);
    }

    private function save(Request $request, ?int $id): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('Send the message as JSON.', 400);
        }
        $before = null;
        if ($id !== null) {
            $before = $this->find($tenantId, $id);
            if ($before === null) {
                return Response::error('There is no such message.', 404);
            }
            // Fields not sent keep their value.
            $body += self::present($before);
        }

        [$values, $errors] = self::validate($body, $tenantId === self::SYSTEM_TENANT_ID);
        if ($errors !== []) {
            return Response::json(['error' => 'Some values need fixing.', 'fields' => $errors], 422);
        }
        $profileId = self::profileId($request);
        $params = [
            ':tid' => $tenantId,
            ':style' => $values['style'],
            ':title' => self::json($values['title']),
            ':body' => self::json($values['body']),
            ':link_url' => $values['link_url'],
            ':link_label' => self::json($values['link_label']),
            ':plans' => self::json($values['plans']),
            ':platforms' => self::json($values['platforms']),
            ':app_ids' => self::json($values['app_ids']),
            ':min_version' => $values['min_version'],
            ':max_version' => $values['max_version'],
            ':dismissible' => $values['dismissible'] ? 1 : 0,
            ':starts_at' => $values['starts_at'] ?? $this->nowSql(),
            ':ends_at' => $values['ends_at'],
        ];

        try {
            if ($id === null) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO app_messages (tenant_id, style, title, body, link_url, link_label, plans, platforms, app_ids,
                        min_version, max_version, dismissible, starts_at, ends_at, created_by)
                     VALUES (:tid, :style, :title, :body, :link_url, :link_label, :plans, :platforms, :app_ids,
                        :min_version, :max_version, :dismissible, :starts_at, :ends_at, :by)'
                );
                $stmt->bindValue(':by', $profileId, $profileId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE app_messages SET style = :style, title = :title, body = :body, link_url = :link_url,
                        link_label = :link_label, plans = :plans, platforms = :platforms, app_ids = :app_ids,
                        min_version = :min_version, max_version = :max_version, dismissible = :dismissible,
                        starts_at = :starts_at, ends_at = :ends_at, updated_at = CURRENT_TIMESTAMP
                     WHERE tenant_id = :tid AND id = :id'
                );
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            }
            foreach ($params as $key => $value) {
                if ($key === ':dismissible') {
                    $stmt->bindValue($key, (bool) $value, PDO::PARAM_BOOL);
                } elseif ($value === null) {
                    $stmt->bindValue($key, null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($key, $value);
                }
            }
            $stmt->execute();
            $savedId = $id ?? (int) $this->pdo->lastInsertId();
            $row = $this->find($tenantId, $savedId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppMessagesApiHandler] save failed', $e);

            return Response::error('The message could not be saved right now.', 500);
        }

        $this->audit?->record($id === null ? 'app_message.created' : 'app_message.changed', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $profileId,
            'target_type' => 'app_message',
            'target_id' => $savedId,
            'metadata' => [
                'style' => $values['style'],
                'starts_at' => $params[':starts_at'],
                'ends_at' => $values['ends_at'],
                'plans' => $values['plans'],
                'platforms' => $values['platforms'],
                'app_ids' => $values['app_ids'],
            ],
        ]);

        return Response::json(['data' => self::present($row ?? [])], $id === null ? 201 : 200);
    }

    /**
     * @param array<array-key, mixed> $body
     * @return array{0: array{style: string, title: array<string, string>, body: array<string, string>, link_url: string, link_label: array<string, string>, plans: list<string>, platforms: list<string>, app_ids: list<string>, min_version: string, max_version: string, dismissible: bool, starts_at: ?string, ends_at: ?string}, 1: array<string, string>}
     */
    private static function validate(array $body, bool $operator): array
    {
        $errors = [];
        $style = self::text($body['style'] ?? 'banner');
        if (!in_array($style, self::STYLES, true)) {
            $errors['style'] = 'Use banner or card.';
        }
        $title = self::texts($body['title'] ?? [], self::TITLE_MAX);
        if ($title === null || $title === []) {
            $errors['title'] = 'Give the title by language code, such as {"en": "…", "ar": "…"}, up to ' . self::TITLE_MAX . ' characters each.';
        }
        $text = self::texts($body['body'] ?? [], self::BODY_MAX);
        if ($text === null) {
            $errors['body'] = 'Give the text by language code, up to ' . self::BODY_MAX . ' characters each.';
        }
        $link = $body['link'] ?? null;
        $linkUrl = is_array($link) ? self::text($link['url'] ?? null) : self::text($body['link_url'] ?? null);
        $linkLabel = self::texts(is_array($link) ? ($link['label'] ?? []) : ($body['link_label'] ?? []), self::LABEL_MAX);
        if ($linkUrl !== '' && (strlen($linkUrl) > 2048 || preg_match('#^(https://[^\s]+|/(?![/\\\\])[^\s\\\\]*)$#', $linkUrl) !== 1)) {
            $errors['link'] = 'Use a link that starts with https://, or a path on this site that starts with /.';
        }
        if ($linkLabel === null) {
            $errors['link'] = 'Give the link\'s words by language code, up to ' . self::LABEL_MAX . ' characters each.';
        }
        $plans = self::list($body['plans'] ?? [], self::PLAN_PATTERN);
        if ($plans === null) {
            $errors['plans'] = 'Give plan keys, such as ["team", "business"].';
        } elseif ($plans !== [] && !$operator) {
            $errors['plans'] = 'Only the operator targets plans, from the system workspace.';
        }
        $platforms = self::list($body['platforms'] ?? [], null);
        if ($platforms === null || array_diff($platforms, self::PLATFORMS) !== []) {
            $errors['platforms'] = 'Choose from: ' . implode(', ', self::PLATFORMS) . '.';
        }
        $appIds = self::list($body['app_ids'] ?? [], self::APP_ID_PATTERN);
        if ($appIds === null) {
            $errors['app_ids'] = 'Give package or bundle ids, such as ["com.example.bakery"].';
        }
        $min = self::text($body['min_version'] ?? null);
        $max = self::text($body['max_version'] ?? null);
        foreach (['min_version' => $min, 'max_version' => $max] as $field => $version) {
            if ($version !== '' && preg_match(DesktopAppUpdateApiHandler::VERSION_PATTERN, $version) !== 1) {
                $errors[$field] = 'Use a version such as 1.4.0.';
            }
        }
        if (!isset($errors['min_version'], $errors['max_version']) && $min !== '' && $max !== '' && Comparator::greaterThan($min, $max)) {
            $errors['max_version'] = 'The highest version cannot be below the lowest.';
        }
        $starts = self::time($body['starts_at'] ?? null);
        $ends = self::time($body['ends_at'] ?? null);
        if ($starts === false) {
            $errors['starts_at'] = 'Use a date and time such as 2026-12-20T08:00:00Z.';
        }
        if ($ends === false) {
            $errors['ends_at'] = 'Use a date and time such as 2026-12-31T22:00:00Z, or nothing for no end.';
        }
        if (is_string($starts) && is_string($ends) && $ends <= $starts) {
            $errors['ends_at'] = 'The end must be after the start.';
        }
        $dismissible = $body['dismissible'] ?? true;
        if (!is_bool($dismissible)) {
            $errors['dismissible'] = 'Use true or false.';
        }

        return [[
            'style' => $style,
            'title' => $title ?? [],
            'body' => $text ?? [],
            'link_url' => $linkUrl,
            'link_label' => $linkUrl === '' ? [] : ($linkLabel ?? []),
            'plans' => $plans ?? [],
            'platforms' => $platforms ?? [],
            'app_ids' => $appIds ?? [],
            'min_version' => $min,
            'max_version' => $max,
            'dismissible' => $dismissible !== false,
            'starts_at' => is_string($starts) ? $starts : null,
            'ends_at' => is_string($ends) ? $ends : null,
        ], $errors];
    }

    /**
     * Whether this message is for this build of this workspace's app.
     *
     * @param array<string, mixed> $message
     */
    private static function reaches(array $message, int $owner, string $plan, string $appId, string $platform, string $version): bool
    {
        if ($owner === self::SYSTEM_TENANT_ID && $message['plans'] !== [] && !in_array($plan, $message['plans'], true)) {
            return false;
        }
        if ($message['platforms'] !== [] && !in_array($platform, $message['platforms'], true)) {
            return false;
        }
        if ($message['app_ids'] !== [] && !in_array($appId, $message['app_ids'], true)) {
            return false;
        }
        $min = (string) $message['min_version'];
        $max = (string) $message['max_version'];
        if ($min === '' && $max === '') {
            return true;
        }
        if ($version === '') {
            return false;
        }

        return ($min === '' || Comparator::greaterThanOrEqualTo($version, $min))
            && ($max === '' || Comparator::lessThanOrEqualTo($version, $max));
    }

    /**
     * What an app is told: no targeting, no totals.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private static function forApp(array $message, int $owner): array
    {
        return [
            'id' => $message['id'],
            'style' => $message['style'],
            'title' => (object) $message['title'],
            'body' => (object) $message['body'],
            'link' => $message['link'],
            'dismissible' => $message['dismissible'],
            'from' => $owner === self::SYSTEM_TENANT_ID ? 'operator' : 'workspace',
            'starts_at' => $message['starts_at'],
            'ends_at' => $message['ends_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $linkUrl = (string) ($row['link_url'] ?? '');

        return [
            'id' => (int) ($row['id'] ?? 0),
            'style' => (string) ($row['style'] ?? 'banner'),
            'title' => self::decodeMap($row['title'] ?? '{}'),
            'body' => self::decodeMap($row['body'] ?? '{}'),
            'link' => $linkUrl === '' ? null : ['url' => $linkUrl, 'label' => (object) self::decodeMap($row['link_label'] ?? '{}')],
            'plans' => self::decodeList($row['plans'] ?? '[]'),
            'platforms' => self::decodeList($row['platforms'] ?? '[]'),
            'app_ids' => self::decodeList($row['app_ids'] ?? '[]'),
            'min_version' => (string) ($row['min_version'] ?? ''),
            'max_version' => (string) ($row['max_version'] ?? ''),
            'dismissible' => in_array($row['dismissible'] ?? true, [true, 1, '1', 't', 'true'], true),
            'starts_at' => self::iso($row['starts_at'] ?? null),
            'ends_at' => self::iso($row['ends_at'] ?? null),
            'shown_count' => (int) ($row['shown_count'] ?? 0),
            'tapped_count' => (int) ($row['tapped_count'] ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function live(int $tenantId, string $now): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM app_messages
              WHERE tenant_id = :tid AND starts_at <= :now AND (ends_at IS NULL OR ends_at > :now2)
              ORDER BY starts_at DESC, id DESC'
        );
        $stmt->execute([':tid' => $tenantId, ':now' => $now, ':now2' => $now]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /** @return array<string, mixed>|null */
    private function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM app_messages WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** The workspace's plan key, or '' when it has none. */
    private function planOf(int $tenantId): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.plan_key FROM tenant_plan tp JOIN plans p ON p.id = tp.plan_id WHERE tp.tenant_id = :tid'
        );
        $stmt->execute([':tid' => $tenantId]);
        $key = $stmt->fetchColumn();

        return is_string($key) ? $key : '';
    }

    /** @return array<string, string>|null null when it is not a language => text map */
    private static function texts(mixed $value, int $max): ?array
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }
        if ($value === null) {
            return [];
        }
        if (is_string($value)) {
            $value = trim($value) === '' ? [] : ['en' => $value];
        }
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            return null;
        }
        $out = [];
        foreach ($value as $language => $text) {
            if (!is_string($language) || preg_match(self::LANGUAGE_PATTERN, $language) !== 1 || !is_string($text) || mb_strlen(trim($text)) > $max) {
                return null;
            }
            if (trim($text) !== '') {
                $out[$language] = trim($text);
            }
        }
        ksort($out);

        return $out;
    }

    /** @return list<string>|null */
    private static function list(mixed $value, ?string $pattern): ?array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > self::LIST_MAX) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item) || ($pattern !== null && preg_match($pattern, trim($item)) !== 1)) {
                return null;
            }
            $out[] = trim($item);
        }

        return array_values(array_unique($out));
    }

    /** @return string|false|null a UTC database time, null for none, false for one that cannot be read */
    private static function time(mixed $value): string|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        try {
            $at = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return false;
        }

        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return array<string, string> */
    private static function decodeMap(mixed $json): array
    {
        $map = is_string($json) ? json_decode($json, true) : null;

        return is_array($map) ? array_filter($map, static fn (mixed $v, mixed $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** @return list<string> */
    private static function decodeList(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @param array<array-key, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function iso(mixed $at): ?string
    {
        return is_string($at) && $at !== '' ? str_replace(' ', 'T', substr($at, 0, 19)) . 'Z' : null;
    }

    private function nowSql(): string
    {
        return gmdate('Y-m-d H:i:s', $this->clock !== null ? (int) ($this->clock)() : time());
    }

    private static function profileId(Request $request): ?int
    {
        $user = $request->user;

        return is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function matches(?string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === null || trim($ifNoneMatch) === '') {
            return false;
        }
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * The query string: `$_GET` live, the path in tests.
     *
     * @return array<int|string, mixed>
     */
    private static function query(Request $request): array
    {
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $query);

            return $query;
        }

        return $_GET;
    }
}
