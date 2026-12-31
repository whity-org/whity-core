<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Import\SkippedRowWords;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\OptionImports;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Importing proposal options from a spreadsheet (WHIT-1475, design section 44
 * §4.2), under `/api/proposals/imports/options`, in the shape the shared
 * import screen calls. The router gates every route on `proposals:catalog`,
 * as changing an option by hand does (IM.7).
 */
final class ProposalImportApiHandler
{
    public function __construct(private readonly OptionImports $imports, private readonly ?SkippedRowWords $skippedWords = null)
    {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->imports->recent($tenantId)]));
    }

    public function upload(Request $request): Response
    {
        return $this->run($request, function (int $tenantId, ?int $actor) use ($request): Response {
            [$fileName, $bytes] = self::file($request);

            return Response::json(['data' => $this->imports->upload($tenantId, $actor, $fileName, $bytes)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->imports->show($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function check(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->imports->check($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function runImport(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->imports->run($tenantId, (int) $params['id'], $actor)]));
    }

    /** @param array<string, string> $params */
    public function undo(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->imports->undo($tenantId, (int) $params['id'], $actor)]));
    }

    /** @param array<string, string> $params */
    public function skippedCsv(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => new Response(200, $this->imports->skippedCsv($tenantId, (int) $params['id'], $this->skippedWords), [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="import-' . (int) $params['id'] . '-skipped.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]));
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for proposals', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (ProposalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ProposalImportApiHandler] import failed', $e);

            return Response::error('Something went wrong with the import. Try again.', 500);
        }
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
                throw new ProposalsRejectedException('The uploaded file could not be read', 400);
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
                throw ProposalsRejectedException::field('content_base64', 'content_base64 is not base64');
            }

            return [$name, $bytes];
        }

        throw ProposalsRejectedException::field('file', 'Send the spreadsheet as a file, as text or as content_base64');
    }
}
