<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Printing\LabelSettings;
use Whity\Core\Printing\PrintAccess;
use Whity\Core\Printing\PrintComputers;
use Whity\Core\Printing\Printers;
use Whity\Core\Printing\PrintJobs;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceClosedException;
use Whity\Http\CredentialRefusal;
use Whity\Http\JsonBody;

/**
 * Printing from the browser, the computer's side (WHIT-2155, whity-desktop ADR
 * 0011): what Whity Runner calls. No person is signed in; the computer's own
 * credential is checked on every call, names the workspace, and opens these
 * addresses only.
 *
 *   POST /api/runner/pair                 a code becomes a credential, given once
 *   GET  /api/runner/me                   approved or not, and the printers it may use
 *   PUT  /api/runner/printers             which printers it has
 *   POST /api/runner/jobs/next            take the next job, if any
 *   GET  /api/runner/jobs/{id}/document   the document of a job it took
 *   POST /api/runner/jobs/{id}/result     how it went
 *   GET  /api/runner/live                 where to hear that a job waits
 *
 * @phpstan-import-type Computer from PrintComputers
 */
final class RunnerApiHandler
{
    private const PLATFORMS = ['windows', 'linux'];

    /**
     * @param \Closure(string): ?int                      $workspaceOf    the workspace with this handle
     * @param \Closure(int): string                       $workspaceName
     * @param \Closure(Request, int, bool): ?Response     $paymentRefusal {@see \Whity\Http\Middleware\PaymentWall::refusalFor()}
     */
    public function __construct(
        private readonly PrintComputers $computers,
        private readonly Printers $printers,
        private readonly PrintJobs $jobs,
        private readonly PrintAccess $access,
        private readonly SharedStoreInterface $limits,
        private readonly \Closure $workspaceOf,
        private readonly \Closure $workspaceName,
        private readonly \Closure $paymentRefusal,
        private readonly ?RealtimeHub $hub = null,
        private readonly string $hubUrl = '/.well-known/mercure',
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly bool $allowLocalHttp = false,
    ) {
    }

    public function pair(Request $request): Response
    {
        if (!FeedAccess::isHttps($request, $this->allowLocalHttp)) {
            return self::httpsOnly();
        }
        $body = JsonBody::parsed($request);
        $handle = self::text($body['workspace'] ?? null, 100);
        $code = self::text($body['code'] ?? null, 40);
        $name = self::text($body['name'] ?? null, 80);
        $platform = $body['platform'] ?? null;
        $version = self::text($body['version'] ?? null, 40);
        if ($handle === null || $code === null || $name === null || $version === null || !in_array($platform, self::PLATFORMS, true)) {
            return Response::error('Send the workspace, the code, and the computer\'s name, platform and version.', 422);
        }

        $tenantId = ($this->workspaceOf)($handle);
        $counted = [
            [RateLimits::runnerCodePerAddress(), 'runner:code:ip:' . (ClientIp::limitKey($request) ?? 'unknown')],
            [RateLimits::runnerCodeAltogether(), 'runner:code:all'],
        ];
        if ($tenantId !== null) {
            $counted[] = [RateLimits::runnerCodePerWorkspace(), 'runner:code:t:' . $tenantId];
        }
        foreach ($counted as [$rule, $key]) {
            $blocked = $rule->blocked($this->limits, $key);
            if ($blocked !== null) {
                return $blocked;
            }
        }
        $paired = null;
        if ($tenantId !== null) {
            try {
                TenantContext::setTenantId($tenantId);
                if ($this->access->isOn($tenantId)) {
                    $paired = $this->computers->pair($tenantId, $code, $name, (string) $platform, $version);
                }
            } catch (WorkspaceClosedException) {
                // A workspace that is closing answers like one that isn't there.
            }
        }
        if ($paired === null) {
            foreach ($counted as [$rule, $key]) {
                $rule->record($this->limits, $key);
            }

            // The same words whatever was wrong, so nobody learns which workspaces print.
            return Response::error('This code doesn\'t work here. Check the address and the code, or make a new code in Whity.', 422, ['code' => 'code_refused']);
        }
        $computer = $paired['computer'];
        $this->audit?->record('printing.computer_paired', [
            'tenant_id' => $computer['tenant_id'],
            'actor_user_id' => null,
            'target_type' => 'print_computer',
            'target_id' => $computer['id'],
            'metadata' => ['name' => $computer['name'], 'platform' => $computer['platform']],
        ]);

        return self::private(Response::json(['data' => [
            'credential' => $paired['credential'],
            'computer_id' => $computer['id'],
            'workspace' => ($this->workspaceName)($computer['tenant_id']),
            'check_number' => $computer['check_number'],
        ]], 201));
    }

    public function me(Request $request): Response
    {
        return $this->as($request, false, function (array $computer): Response {
            $printers = [];
            $on = $computer['approved_at'] !== null && $this->access->isOn($computer['tenant_id']);
            foreach ($on ? $this->printers->ofComputer($computer['tenant_id'], $computer['id']) : [] as $printer) {
                if ($printer['allowed_at'] !== null) {
                    $printers[] = ['id' => $printer['id'], 'key' => $printer['system_key'], 'kind' => $printer['kind']]
                        + ($printer['kind'] === Printers::LABEL ? ['label' => LabelSettings::of($printer['settings'])] : []);
                }
            }

            return Response::json(['data' => [
                'computer_id' => $computer['id'],
                'name' => $computer['name'],
                'workspace' => ($this->workspaceName)($computer['tenant_id']),
                'approved' => $computer['approved_at'] !== null,
                'printing' => $on,
                'printers' => $printers,
            ]]);
        });
    }

    public function report(Request $request): Response
    {
        return $this->approved($request, function (array $computer) use ($request): Response {
            $given = JsonBody::parsed($request)['printers'] ?? null;
            if (!is_array($given) || !array_is_list($given) || count($given) > Printers::MAX_PER_COMPUTER) {
                return Response::error(sprintf('Send the printers as a list of up to %d.', Printers::MAX_PER_COMPUTER), 422, ['field' => 'printers']);
            }
            $seen = [];
            foreach ($given as $printer) {
                // As it is: the computer finds its printer by it again.
                $key = is_array($printer) ? self::exact($printer['key'] ?? null, 200) : null;
                $name = is_array($printer) ? self::text($printer['name'] ?? null, 200) : null;
                $language = is_array($printer) ? ($printer['language'] ?? null) : null;
                $kind = is_array($printer) ? ($printer['kind'] ?? Printers::DOCUMENT) : null;
                if ($key === null || $name === null || !in_array($kind, Printers::KINDS, true)
                    || ($language !== null && (!is_string($language) || preg_match('/^[a-z0-9]{1,20}$/D', $language) !== 1))) {
                    return Response::error('Each printer needs a key and a name.', 422, ['field' => 'printers']);
                }
                $seen[$key] = ['key' => $key, 'name' => $name, 'language' => $language, 'kind' => (string) $kind];
            }
            $this->printers->report($computer['tenant_id'], $computer['id'], array_values($seen));

            return new Response(204, '');
        });
    }

    public function next(Request $request): Response
    {
        return $this->approved($request, function (array $computer): Response {
            $job = $this->jobs->take($computer['tenant_id'], $computer['id']);
            if ($job === null) {
                return Response::json(['data' => null]);
            }

            return Response::json(['data' => [
                'id' => $job['id'],
                'printer_id' => $job['printer_id'],
                'kind' => $job['kind'],
                'copies' => $job['copies'],
                'document' => $job['document_type'] === null ? null : ['type' => $job['document_type'], 'sha256' => $job['document_sha256']],
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function document(Request $request, array $params): Response
    {
        return $this->approved($request, function (array $computer) use ($params): Response {
            $document = $this->jobs->document($computer['tenant_id'], $computer['id'], (int) ($params['id'] ?? 0));

            return $document === null
                ? Response::error('Not found', 404)
                : new Response(200, $document['bytes'], [
                    'Content-Type' => $document['type'],
                    'Content-Length' => (string) strlen($document['bytes']),
                    'X-Content-Type-Options' => 'nosniff',
                ]);
        });
    }

    /** @param array<string, string> $params */
    public function result(Request $request, array $params): Response
    {
        // Heard even where printing was turned off meanwhile: it says what already happened.
        return $this->approved($request, function (array $computer) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $state = $body['state'] ?? null;
            if (!is_string($state) || !in_array($state, PrintJobs::RESULTS, true)) {
                return Response::error('The state is sent, failed or unknown.', 422, ['field' => 'state']);
            }
            $reason = $body['reason'] ?? null;

            return $this->jobs->answer($computer['tenant_id'], $computer['id'], (int) ($params['id'] ?? 0), $state, is_string($reason) ? $reason : null)
                ? new Response(204, '')
                : Response::error('This computer has no such job to answer for.', 409, ['code' => 'not_its_job']);
        });
    }

    public function live(Request $request): Response
    {
        return $this->as($request, false, function (array $computer): Response {
            if ($this->hub === null || !$this->hub->available()) {
                return Response::json(['data' => null]);
            }
            $topic = RealtimeHub::runnerTopic($computer['tenant_id'], $computer['id']);

            return Response::json(['data' => ['url' => $this->hubUrl] + $this->hub->remoteSubscription($topic)]);
        });
    }

    // ── The caller ───────────────────────────────────────────────────────

    /** @param \Closure(Computer): Response $do */
    private function approved(Request $request, \Closure $do): Response
    {
        return $this->as($request, true, $do);
    }

    /** @param \Closure(Computer): Response $do */
    private function as(Request $request, bool $needsApproval, \Closure $do): Response
    {
        if (!FeedAccess::isHttps($request, $this->allowLocalHttp)) {
            return self::httpsOnly();
        }
        $header = (string) $request->getHeader('Authorization');
        $computer = preg_match('/^Bearer +(\S+)$/Di', trim($header), $m) === 1 ? $this->computers->byCredential($m[1]) : null;
        if ($computer === null) {
            return CredentialRefusal::error('This computer isn\'t connected to Whity any more. Pair it again.', ['code' => 'not_connected'])
                ->withHeaders(['WWW-Authenticate' => 'Bearer']);
        }
        // The credential names the workspace. A closed one refuses here.
        TenantContext::setTenantId($computer['tenant_id']);
        $refused = ($this->paymentRefusal)($request, $computer['tenant_id'], !in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true));
        if ($refused !== null) {
            return $refused;
        }
        $this->computers->seen($computer, self::text($request->getHeader('X-Whity-Runner-Version'), 40) ?? $computer['version']);
        if ($needsApproval && $computer['approved_at'] === null) {
            return Response::error('An admin has to approve this computer in Whity first.', 403, ['code' => 'not_approved']);
        }

        return self::private($do($computer));
    }

    private static function private(Response $response): Response
    {
        return $response->withHeaders(['Cache-Control' => 'no-store']);
    }

    private static function httpsOnly(): Response
    {
        return Response::error('Use the https:// address of Whity.', 403, ['code' => 'https_required']);
    }

    /** A name of the computer's own, unchanged; null when a database can't keep it. */
    private static function exact(mixed $value, int $most): ?string
    {
        return is_string($value) && trim($value) !== '' && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= $most && !str_contains($value, "\0")
            ? $value
            : null;
    }

    /** A line of text of at most this many characters, or null. */
    private static function text(mixed $value, int $most): ?string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));

        return $clean === '' || mb_strlen($clean) > $most ? null : $clean;
    }
}
