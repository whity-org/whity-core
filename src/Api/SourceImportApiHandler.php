<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Import\SkippedRowWords;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceImportRejectedException;
use Whity\Core\Import\Sources\SourceImports;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * "Bring in from…" (WHIT-1585): another tool's export under
 * `/api/imports/from/{source}/{file}`, with the endpoints every import kind
 * has. Each export needs what typing its records by hand needs
 * (`contacts:import`, `deals:write`, `inventory:write`,
 * `accounting:settings` or `invoices:write`), checked here because one
 * route pattern serves them all. A supplier bill among the invoices also
 * needs `bills:write`; without it those rows are skipped.
 */
final class SourceImportApiHandler
{
    public function __construct(
        private readonly SourceImports $imports,
        private readonly ?RoleChecker $roleChecker = null,
        private readonly ?SkippedRowWords $skippedWords = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params): Response
    {
        return $this->run($request, $params, fn (int $tenantId, SourceFile $file): Response => Response::json(['data' => $this->imports->recent($tenantId, $file)]));
    }

    /** @param array<string, string> $params */
    public function upload(Request $request, array $params): Response
    {
        return $this->run($request, $params, function (int $tenantId, SourceFile $file, ?int $actor) use ($request): Response {
            [$fileName, $bytes] = self::file($request);

            return Response::json(['data' => $this->imports->upload($tenantId, $file, $actor, $fileName, $bytes)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, $params, fn (int $tenantId, SourceFile $file): Response => Response::json(['data' => $this->imports->show($tenantId, $file, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function check(Request $request, array $params): Response
    {
        return $this->run($request, $params, fn (int $tenantId, SourceFile $file, ?int $actor): Response => Response::json([
            'data' => $this->imports->check($tenantId, $file, (int) $params['id'], JsonBody::parsed($request), $this->mayEnterBills($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function runImport(Request $request, array $params): Response
    {
        return $this->run($request, $params, fn (int $tenantId, SourceFile $file, ?int $actor): Response => Response::json([
            'data' => $this->imports->run($tenantId, $file, (int) $params['id'], $actor, $this->mayEnterBills($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function undo(Request $request, array $params): Response
    {
        return $this->run($request, $params, fn (int $tenantId, SourceFile $file, ?int $actor): Response => Response::json([
            'data' => $this->imports->undo($tenantId, $file, (int) $params['id'], $this->mayEnterBills($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function skippedCsv(Request $request, array $params): Response
    {
        return $this->run($request, $params, function (int $tenantId, SourceFile $file, ?int $actor) use ($params): Response {
            $csv = $this->imports->skippedCsv($tenantId, $file, (int) $params['id'], $this->mayEnterBills($tenantId, $actor), $this->skippedWords);

            return new Response(200, $csv, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="import-' . (int) $params['id'] . '-skipped.csv"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        });
    }

    /**
     * @param array<string, string> $params
     * @param callable(int, SourceFile, ?int): Response $work
     */
    private function run(Request $request, array $params, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed to bring anything in', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
            $file = SourceImports::file((string) ($params['source'] ?? ''), (string) ($params['file'] ?? ''));
            foreach ($file->permissions as $permission) {
                if (!$this->may($tenantId, $actor, $permission)) {
                    return Response::error('You don\'t have access to bring these in', 403);
                }
            }

            return $work($tenantId, $file, $actor);
        } catch (SourceImportRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (ContactRejectedException $e) {
            // The spreadsheet reader answers with this one.
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[SourceImportApiHandler] failed', $e);

            return Response::error('Something went wrong with the import. Try again.', 500);
        }
    }

    private function mayEnterBills(int $tenantId, ?int $actor): bool
    {
        return $this->may($tenantId, $actor, CorePermissions::BILLS_WRITE);
    }

    private function may(int $tenantId, ?int $actor, string $permission): bool
    {
        return $this->roleChecker !== null
            && $actor !== null
            && \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, false)
            && $this->roleChecker->hasPermissionForProfile($actor, $permission, $tenantId);
    }

    /** @return array{0: string, 1: string} the file's name and bytes */
    private static function file(Request $request): array
    {
        try {
            $files = $request->getUploadedFiles();
        } catch (\Throwable) {
            $files = [];
        }
        $file = $files['file'] ?? null;
        if ($file !== null) {
            $path = $file->getStreamPath();
            $bytes = is_file($path) ? file_get_contents($path) : false;
            if ($bytes === false) {
                throw new SourceImportRejectedException('The uploaded file could not be read', 400);
            }

            return [(string) ($file->getClientFilename() ?? 'import'), $bytes];
        }

        $body = JsonBody::parsed($request);
        $name = is_string($body['file_name'] ?? null) ? $body['file_name'] : 'import.csv';
        if (is_string($body['text'] ?? null)) {
            return [$name, $body['text']];
        }
        if (is_string($body['content_base64'] ?? null)) {
            $bytes = base64_decode($body['content_base64'], true);
            if ($bytes === false) {
                throw new SourceImportRejectedException('content_base64 is not base64', 422, ['field' => 'content_base64']);
            }

            return [$name, $bytes];
        }

        throw new SourceImportRejectedException('Send the spreadsheet as a file, as text or as content_base64', 422, ['field' => 'file']);
    }
}
