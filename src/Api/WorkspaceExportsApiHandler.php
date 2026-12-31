<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\Export\ExportRefused;
use Whity\Core\Tenant\Export\WorkspaceExportJob;
use Whity\Core\Tenant\Export\WorkspaceExportNotifier;
use Whity\Core\Tenant\Export\WorkspaceExports;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Http\JsonBody;
use Whity\Sdk\Http\StreamedResponse;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Storage\StreamingStorage;
use Whity\Storage\TenantRoutingStorageDriver;

/**
 * "Download everything" (WHIT-1367, design section 36, MW.5), for the owners
 * of the workspace the path names:
 *
 *   GET  /api/v1/me/workspaces/{workspaceId}/export                → the newest copy, and when the next may be asked for
 *   POST /api/v1/me/workspaces/{workspaceId}/export/identity-check → start "Confirm it's you"
 *   POST /api/v1/me/workspaces/{workspaceId}/export                → { code }: ask for one
 *   GET  /api/v1/me/workspaces/{workspaceId}/export/{id}/file      → the ZIP
 *
 * All of them count as reading: a workspace that is read-only until it is paid
 * still belongs to its owner, who may take what is in it.
 *
 * Asking and downloading are in the audit log, and the other owners are told.
 */
final class WorkspaceExportsApiHandler
{
    public const AUDIT_REQUESTED = 'workspace.export_requested';
    public const AUDIT_DOWNLOADED = 'workspace.export_downloaded';

    private const CHUNK = 4 * 1024 * 1024;

    public function __construct(
        private readonly PDO $db,
        private readonly WorkspaceFromPath $fromPath,
        private readonly WorkspaceExports $exports,
        private readonly StorageDriverInterface $storage,
        private readonly QueueService $queue,
        private readonly ?GatedApproval $gate = null,
        private readonly ?AuditLogger $audit = null,
        private readonly ?WorkspaceExportNotifier $notifier = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);

        return $caller instanceof Response ? $caller : $this->state($caller[0], 200);
    }

    /** @param array<string, string> $params */
    public function identityCheck(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        try {
            $this->exports->check($caller[0]);
        } catch (ExportRefused $e) {
            return self::refused($e);
        }

        return GatedApprovalHttp::start($this->gate, $caller[0], $caller[1], GatedApproval::WORKSPACE_EXPORT, (string) $caller[0]);
    }

    /** @param array<string, string> $params */
    public function request(Request $request, array $params = []): Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        try {
            $this->exports->check($tenantId);
        } catch (ExportRefused $e) {
            return self::refused($e);
        }
        $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $profileId, GatedApproval::WORKSPACE_EXPORT, (string) $tenantId, JsonBody::parsed($request));
        if ($method instanceof Response) {
            return $method;
        }
        try {
            $id = $this->exports->request($tenantId, $profileId);
        } catch (ExportRefused $e) {
            return self::refused($e);
        }
        $this->queue->dispatch(WorkspaceExportJob::NAME, ['tenant_id' => $tenantId, 'export_id' => $id], [
            'tenant_id' => $tenantId,
            'idempotency_key' => 'workspace-export-' . $id,
        ]);
        $this->record($tenantId, $profileId, self::AUDIT_REQUESTED, $id, ['identity_check' => $method]);
        $this->notifier?->asked($tenantId, $id, $profileId);

        return $this->state($tenantId, 202);
    }

    /** @param array<string, string> $params */
    public function file(Request $request, array $params = []): \Whity\Sdk\Http\Response
    {
        $caller = $this->owner($request, $params);
        if ($caller instanceof Response) {
            return $caller;
        }
        [$tenantId, $profileId] = $caller;
        $export = $this->exports->find($tenantId, (int) ($params['id'] ?? 0));
        if ($export === null || !$this->exports->isThere($export)) {
            return Response::error('That copy is no longer there', 404, ['code' => 'export_gone']);
        }
        $storage = $this->storage;
        $key = (string) $export['storage_key'];
        try {
            // Found once: while the file is being sent, the database is not asked.
            $storage = $storage instanceof TenantRoutingStorageDriver ? $storage->placeOf($key) : $storage;
            if (!$storage instanceof StreamingStorage || !$storage->exists($key)) {
                return Response::error('That copy is no longer there', 404, ['code' => 'export_gone']);
            }
        } catch (StorageException) {
            return Response::error('The file storage does not answer. Try again in a few minutes.', 503, ['code' => 'storage_unavailable']);
        }

        // A large file that stopped halfway is picked up where it stopped.
        $size = (int) $export['byte_size'];
        $from = 0;
        $range = $request->getHeader('Range');
        if (is_string($range) && preg_match('/^bytes=(\d+)-$/', $range, $m) === 1 && (int) $m[1] < $size) {
            $from = (int) $m[1];
        }
        if ($from === 0) {
            $this->record($tenantId, $profileId, self::AUDIT_DOWNLOADED, (int) $export['id'], []);
        }
        if ($this->exports->downloaded($tenantId, (int) $export['id'])) {
            $this->notifier?->taken($tenantId, (int) $export['id'], $profileId);
        }

        return new StreamedResponse($from > 0 ? 206 : 200, static function () use ($storage, $key, $from, $size): void {
            // Many gigabytes over a slow line take longer than a page may.
            set_time_limit(0);
            for ($at = $from; $at < $size && connection_aborted() === 0; $at += self::CHUNK) {
                echo $storage->readRange($key, $at, min(self::CHUNK, $size - $at));
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) ($size - $from),
            'Content-Disposition' => 'attachment; filename="' . $this->fileName($tenantId, (string) $export['created_at']) . '"',
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store',
        ] + ($from > 0 ? ['Content-Range' => "bytes {$from}-" . ($size - 1) . "/{$size}"] : []));
    }

    /**
     * @param array<string, string> $params
     * @return array{0: int, 1: int}|Response the workspace and its owner
     */
    private function owner(Request $request, array $params): array|Response
    {
        $caller = $this->fromPath->enter($request, $params, false);
        if ($caller instanceof Response || (new WorkspaceOwners($this->db))->isOwner($caller[0], $caller[1])) {
            return $caller;
        }

        return Response::error('Only an owner can do this', 403, ['code' => 'not_owner']);
    }

    private function state(int $tenantId, int $status): Response
    {
        $export = $this->exports->latest($tenantId);
        $isThere = $export !== null && $this->exports->isThere($export);

        return Response::json(['data' => [
            'export' => $export === null ? null : [
                'id' => $export['id'],
                // Past its week it is gone for the owner, whether or not the sweep has been by.
                'status' => $export['status'] === WorkspaceExports::READY && !$isThere ? WorkspaceExports::EXPIRED : $export['status'],
                'failure' => $export['failure'],
                'requested_by' => $this->person($export['requested_by_profile_id']),
                'requested_at' => self::utc($export['created_at']),
                'finished_at' => self::utc($export['finished_at']),
                'expires_at' => self::utc($export['expires_at']),
                'downloaded_at' => self::utc($export['downloaded_at']),
                'byte_size' => $export['byte_size'],
                'record_count' => $export['record_count'],
                'file_count' => $export['file_count'],
                'missing_files' => count($export['missing_files']),
                'missing_plugins' => $export['missing_plugins'],
            ],
            'next_allowed_at' => self::utc($this->exports->nextAllowedAt($tenantId)),
        ]], $status)->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** @return array{profile_id: int, name: string}|null */
    private function person(?int $profileId): ?array
    {
        if ($profileId === null) {
            return null;
        }
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);

        return ['profile_id' => $profileId, 'name' => (string) $stmt->fetchColumn()];
    }

    private function fileName(int $tenantId, string $createdAt): string
    {
        $stmt = $this->db->prepare('SELECT slug FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);
        $handle = preg_replace('/[^a-z0-9-]/', '', (string) $stmt->fetchColumn());

        return ($handle === '' ? 'workspace' : $handle) . '-' . substr($createdAt, 0, 10) . '.zip';
    }

    /** @param array<string, mixed> $more */
    private function record(int $tenantId, int $profileId, string $action, int $exportId, array $more): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $profileId,
            'target_type' => 'workspace_export',
            'target_id' => $exportId,
            'metadata' => $more,
        ]);
    }

    private static function refused(ExportRefused $e): Response
    {
        return $e->reason === ExportRefused::RUNNING
            ? Response::error('A copy is being made already', 409, ['code' => $e->reason])
            : Response::error('One copy a day', 409, ['code' => $e->reason, 'next_allowed_at' => self::utc($e->nextAt)]);
    }

    private static function utc(mixed $at): ?string
    {
        return is_string($at) && $at !== '' ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC')) : null;
    }
}
