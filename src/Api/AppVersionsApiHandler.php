<?php

declare(strict_types=1);

namespace Whity\Api;

use Composer\Semver\Comparator;
use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The newest and the oldest supported version of each app build, per platform
 * (WHIT-1606, table `app_versions`, migration 440).
 *
 * `GET /api/v1/app-versions?app_id=&platform=&current_version=` is public: the
 * phone app asks before anyone signs in. With `current_version` it also says
 * what to do: `none`, `available` (below the latest: show "a new version is
 * ready") or `required` (below the minimum: stop at the update screen).
 *
 * The operator sets the versions from the system workspace with
 * `settings:manage`: `GET /api/v1/app-versions/catalog`, and `PUT` or `DELETE`
 * `/api/v1/app-versions/{appId}/{platform}`. A build pipeline uses the same
 * routes with an operator's token.
 *
 * Lined up with `GET /api/v1/desktop-app-updates/latest`
 * ({@see DesktopAppUpdateApiHandler}), not a copy of it: that route still
 * delivers the signed desktop builds; this one is the policy (the notice and
 * the minimum) for every app. Versions are compared the same way (bare semver,
 * Composer's comparator), and the desktop platforms are the operating-system
 * part of its targets (`windows-x86_64` is `windows`).
 *
 * Holds no request state; safe for a FrankenPHP worker.
 */
final class AppVersionsApiHandler
{
    public const PLATFORMS = ['android', 'ios', 'windows', 'macos', 'linux'];

    /** A package or bundle id: `com.example.bakery`. */
    private const APP_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,159}$/';

    /** A language code: `en`, `ar`, `pt-BR`. */
    private const LANGUAGE_PATTERN = '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/';

    private const NOTE_MAX = 4000;

    private const SYSTEM_TENANT_ID = 0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /** GET /api/app-versions?app_id=&platform=&current_version= (public). */
    public function check(Request $request): Response
    {
        $query = self::query($request);
        $appId = self::text($query['app_id'] ?? null);
        $platform = self::text($query['platform'] ?? null);
        $current = self::text($query['current_version'] ?? null);

        if (preg_match(self::APP_ID_PATTERN, $appId) !== 1 || !in_array($platform, self::PLATFORMS, true)) {
            return Response::error('Send the app id and one of these platforms: ' . implode(', ', self::PLATFORMS) . '.', 400);
        }
        if ($current !== '' && preg_match(DesktopAppUpdateApiHandler::VERSION_PATTERN, $current) !== 1) {
            return Response::error('current_version must be a version such as 1.4.0.', 400);
        }

        try {
            $row = $this->find($appId, $platform);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppVersionsApiHandler] check failed', $e);

            return Response::error('The app version could not be checked right now.', 500);
        }
        if ($row === null) {
            return Response::error('No version is published for this app on this platform.', 404);
        }

        $data = self::present($row);
        $data['update'] = $current === '' ? null : self::update($current, $data['latest_version'], $data['minimum_version']);

        return Response::json(['data' => $data], 200)
            ->withHeaders(['Cache-Control' => 'public, max-age=300']);
    }

    /** GET /api/app-versions/catalog (operator). */
    public function catalog(Request $request): Response
    {
        if (($refused = self::refuseOutsideSystem()) !== null) {
            return $refused;
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT app_id, platform, latest_version, minimum_version, store_url, release_notes, updated_at
                 FROM app_versions ORDER BY app_id, platform'
            );
            $stmt->execute();
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppVersionsApiHandler] catalog failed', $e);

            return Response::error('The app versions could not be listed right now.', 500);
        }

        return Response::json(['data' => array_map(self::present(...), $rows)], 200);
    }

    /**
     * PUT /api/app-versions/{appId}/{platform} (operator): set both versions,
     * the store link and the release notes for one build on one platform.
     *
     * @param array<string, string> $params
     */
    public function put(Request $request, array $params = []): Response
    {
        if (($refused = self::refuseOutsideSystem()) !== null) {
            return $refused;
        }
        $appId = (string) ($params['appId'] ?? '');
        $platform = (string) ($params['platform'] ?? '');
        if (preg_match(self::APP_ID_PATTERN, $appId) !== 1 || !in_array($platform, self::PLATFORMS, true)) {
            return Response::error('Use an app id such as com.example.bakery and one of these platforms: ' . implode(', ', self::PLATFORMS) . '.', 400);
        }

        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('Send the versions as JSON.', 400);
        }
        $latest = self::text($body['latest_version'] ?? null);
        $minimum = self::text($body['minimum_version'] ?? null);
        $storeUrl = self::text($body['store_url'] ?? null);
        $notes = $body['release_notes'] ?? [];

        $errors = [];
        if (preg_match(DesktopAppUpdateApiHandler::VERSION_PATTERN, $latest) !== 1) {
            $errors['latest_version'] = 'Use a version such as 1.4.0.';
        }
        if (preg_match(DesktopAppUpdateApiHandler::VERSION_PATTERN, $minimum) !== 1) {
            $errors['minimum_version'] = 'Use a version such as 1.2.0.';
        }
        if ($errors === [] && Comparator::greaterThan($minimum, $latest)) {
            $errors['minimum_version'] = 'The minimum cannot be newer than the latest version.';
        }
        if ($storeUrl !== '' && (strlen($storeUrl) > 2048 || preg_match('#^https://[^\s]+$#', $storeUrl) !== 1)) {
            $errors['store_url'] = 'Use a link that starts with https://.';
        }
        $cleanNotes = self::notes($notes);
        if ($cleanNotes === null) {
            $errors['release_notes'] = 'Give each note by language code, such as {"en": "…", "ar": "…"}, up to ' . self::NOTE_MAX . ' characters each.';
        }
        if ($errors !== []) {
            return Response::json(['error' => 'Some values need fixing.', 'fields' => $errors], 422);
        }

        $profileId = self::profileId($request);
        try {
            $before = $this->find($appId, $platform);
            $notesJson = json_encode((object) $cleanNotes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if ($before === null) {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO app_versions (app_id, platform, latest_version, minimum_version, store_url, release_notes, updated_by)
                     VALUES (:app_id, :platform, :latest, :minimum, :store_url, :notes, :by)'
                );
            } else {
                $stmt = $this->pdo->prepare(
                    'UPDATE app_versions
                     SET latest_version = :latest, minimum_version = :minimum, store_url = :store_url,
                         release_notes = :notes, updated_by = :by, updated_at = CURRENT_TIMESTAMP
                     WHERE app_id = :app_id AND platform = :platform'
                );
            }
            $stmt->execute([
                ':app_id' => $appId,
                ':platform' => $platform,
                ':latest' => $latest,
                ':minimum' => $minimum,
                ':store_url' => $storeUrl,
                ':notes' => $notesJson,
                ':by' => $profileId,
            ]);
            $row = $this->find($appId, $platform);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppVersionsApiHandler] put failed', $e);

            return Response::error('The app version could not be saved right now.', 500);
        }

        $this->audit?->record('app_version.set', [
            'actor_user_id' => $profileId,
            'metadata' => [
                'app_id' => $appId,
                'platform' => $platform,
                'latest_version' => $latest,
                'minimum_version' => $minimum,
                'previous_latest_version' => $before['latest_version'] ?? null,
                'previous_minimum_version' => $before['minimum_version'] ?? null,
            ],
        ]);

        return Response::json(['data' => self::present($row ?? [])], $before === null ? 201 : 200);
    }

    /**
     * DELETE /api/app-versions/{appId}/{platform} (operator).
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params = []): Response
    {
        if (($refused = self::refuseOutsideSystem()) !== null) {
            return $refused;
        }
        $appId = (string) ($params['appId'] ?? '');
        $platform = (string) ($params['platform'] ?? '');
        try {
            $stmt = $this->pdo->prepare('DELETE FROM app_versions WHERE app_id = :app_id AND platform = :platform');
            $stmt->execute([':app_id' => $appId, ':platform' => $platform]);
            $deleted = $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AppVersionsApiHandler] delete failed', $e);

            return Response::error('The app version could not be removed right now.', 500);
        }
        if (!$deleted) {
            return Response::error('No version is published for this app on this platform.', 404);
        }
        $this->audit?->record('app_version.removed', [
            'actor_user_id' => self::profileId($request),
            'metadata' => ['app_id' => $appId, 'platform' => $platform],
        ]);

        return new Response(204);
    }

    /** `none`, `available` or `required` for a build running `$current`. */
    public static function update(string $current, string $latest, string $minimum): string
    {
        if (Comparator::lessThan($current, $minimum)) {
            return 'required';
        }

        return Comparator::lessThan($current, $latest) ? 'available' : 'none';
    }

    /** @return array<string, mixed>|null */
    private function find(string $appId, string $platform): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT app_id, platform, latest_version, minimum_version, store_url, release_notes, updated_at
             FROM app_versions WHERE app_id = :app_id AND platform = :platform'
        );
        $stmt->execute([':app_id' => $appId, ':platform' => $platform]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{app_id: string, platform: string, latest_version: string, minimum_version: string, store_url: ?string, release_notes: array<string, string>, updated_at: ?string}
     */
    private static function present(array $row): array
    {
        $notes = json_decode((string) ($row['release_notes'] ?? '{}'), true);
        $storeUrl = (string) ($row['store_url'] ?? '');

        return [
            'app_id' => (string) ($row['app_id'] ?? ''),
            'platform' => (string) ($row['platform'] ?? ''),
            'latest_version' => (string) ($row['latest_version'] ?? ''),
            'minimum_version' => (string) ($row['minimum_version'] ?? ''),
            'store_url' => $storeUrl === '' ? null : $storeUrl,
            'release_notes' => is_array($notes) ? array_filter($notes, 'is_string') : [],
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /** @return array<string, string>|null null when the notes are not a language => text map */
    private static function notes(mixed $notes): ?array
    {
        if ($notes === null) {
            return [];
        }
        if (!is_array($notes) || array_is_list($notes) && $notes !== []) {
            return null;
        }
        $out = [];
        foreach ($notes as $language => $text) {
            if (!is_string($language) || preg_match(self::LANGUAGE_PATTERN, $language) !== 1 || !is_string($text)
                || mb_strlen($text) > self::NOTE_MAX) {
                return null;
            }
            if (trim($text) !== '') {
                $out[$language] = trim($text);
            }
        }
        ksort($out);

        return $out;
    }

    private static function refuseOutsideSystem(): ?Response
    {
        return TenantContext::getTenantId() === self::SYSTEM_TENANT_ID
            ? null
            : Response::error('App versions are set from the system workspace.', 403);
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

    /**
     * The query string. At runtime it is in `$_GET` (the path has none); in
     * tests it is on the path, as {@see DesktopAppUpdateApiHandler} reads it.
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
