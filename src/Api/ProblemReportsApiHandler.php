<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\ProblemReports\PassedOnReport;
use Whity\Core\ProblemReports\ProblemReportNotices;
use Whity\Core\ProblemReports\ProblemReports;
use Whity\Core\ProblemReports\ReportFacts;
use Whity\Core\ProblemReports\ReportPicture;
use Whity\Core\ProblemReports\ReportRefused;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * "Report a problem" for people who are signed in (WHIT-2180).
 *
 * Three readers, kept apart:
 *
 * - THE PERSON, `/api/me/problem-reports`: sends a report, and reads, answers,
 *   closes and deletes their own. Somebody else's is a 404, as is one that
 *   never was.
 * - THE WORKSPACE'S ADMINS, `/api/problem-reports`, with
 *   `problem_reports:manage`: their workspace's reports only.
 * - THE PLATFORM ADMINISTRATORS, `/api/passed-on-problem-reports`, with
 *   `settings:manage` in the system workspace: what an admin passed on to
 *   them, read only, as {@see PassedOnReport} says it.
 *
 * Reports hold personal details and a person's own words, so they are for
 * people: no agent, AI app or API key gets through here, and no route is
 * offered as a tool.
 *
 * @phpstan-import-type Report from ProblemReports
 */
final class ProblemReportsApiHandler
{
    private const PAGE = 25;
    private const MAX_PAGE = 100;

    public function __construct(
        private readonly PDO $db,
        private readonly ProblemReports $reports,
        private readonly ReportFacts $facts,
        private readonly ProblemReportNotices $notices,
        private readonly RoleChecker $roles,
        private readonly SharedStoreInterface $limits,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    // ── The person ───────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function send(Request $request, array $params = []): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $me) use ($request): Response {
            if (($limited = $this->limited($tenantId, $me)) !== null) {
                return $limited;
            }
            [$given, $picture] = self::sent($request);
            $facts = $this->facts->from($given, $request->getHeader('User-Agent'), $request->getLanguage());
            $report = $this->reports->add($tenantId, $me, null, $facts, $picture === null ? null : ReportPicture::redraw($picture));
            $this->notices->received($tenantId, $report['number'], $me);

            return self::data($this->own($report), 201);
        });
    }

    /** @param array<string, string> $params */
    public function mine(Request $request, array $params): Response
    {
        return $this->withOwn($request, $params, fn (array $report): Response => self::data($this->own($report)));
    }

    /** @param array<string, string> $params */
    public function myPicture(Request $request, array $params): Response
    {
        return $this->withOwn($request, $params, fn (array $report): Response => $this->picture($report));
    }

    /**
     * Writing back on a closed report opens it again: otherwise nobody would look.
     *
     * @param array<string, string> $params
     */
    public function writeBack(Request $request, array $params): Response
    {
        return $this->withOwn($request, $params, function (array $report, int $me) use ($request): Response {
            if (($limited = $this->limited($report['tenant_id'], $me)) !== null) {
                return $limited;
            }
            $this->reports->answer($report, $me, false, ReportFacts::words(JsonBody::parsed($request)['body'] ?? null, true));
            if ($report['status'] === ProblemReports::CLOSED) {
                $this->reports->setStatus($report['tenant_id'], $report['number'], ProblemReports::NEW);
            }
            $this->notices->writtenBack($report['tenant_id'], $report['number'], $me);

            return self::data($this->own($this->again($report)), 201);
        });
    }

    /**
     * "It works now".
     *
     * @param array<string, string> $params
     */
    public function worksNow(Request $request, array $params): Response
    {
        return $this->withOwn($request, $params, function (array $report): Response {
            $this->reports->setStatus($report['tenant_id'], $report['number'], ProblemReports::CLOSED);

            return self::data($this->own($this->again($report)));
        });
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        return $this->withOwn($request, $params, function (array $report): Response {
            $this->reports->delete($report);

            return new Response(204, '');
        });
    }

    // ── The workspace's admins ───────────────────────────────────────────

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->asAdmin($request, function (int $tenantId) use ($request): Response {
            $query = self::query($request);
            $show = $query['status'] ?? 'open';
            if (!in_array($show, ['open', 'closed'], true)) {
                throw new ReportRefused('Show the open reports or the closed ones.', 422, 'status_unknown');
            }
            [$page, $size] = self::paging($query);
            $counts = $this->reports->counts($tenantId);
            $reports = $this->reports->page($tenantId, $show === 'closed', $size, ($page - 1) * $size);
            $names = $this->names($tenantId, array_column($reports, 'reporter_profile_id'));

            return Response::json([
                'data' => array_map(fn (array $r): array => $this->summary($r, $names), $reports),
                'counts' => $counts,
                'page' => $page,
                'per_page' => $size,
                'total' => $counts[$show],
            ])->withHeaders(self::PRIVATE);
        });
    }

    /**
     * For the number beside the menu: reports nobody looked at yet.
     *
     * @param array<string, string> $params
     */
    public function count(Request $request, array $params = []): Response
    {
        return $this->asAdmin($request, fn (int $tenantId): Response => self::data($this->reports->counts($tenantId)));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, fn (array $report): Response => self::data($this->full($report)));
    }

    /** @param array<string, string> $params */
    public function showPicture(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, fn (array $report): Response => $this->picture($report));
    }

    /** @param array<string, string> $params */
    public function change(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, function (array $report, int $me) use ($request): Response {
            $status = JsonBody::parsed($request)['status'] ?? null;
            if (!is_string($status) || !in_array($status, ProblemReports::STATUSES, true)) {
                throw new ReportRefused('Choose new, looking or closed.', 422, 'status_unknown');
            }
            if ($this->reports->setStatus($report['tenant_id'], $report['number'], $status)) {
                $this->record('problem_report.status_changed', $report, $me, ['from' => $report['status'], 'to' => $status]);
            }

            return self::data($this->full($this->again($report)));
        });
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, function (array $report, int $me) use ($request): Response {
            $body = ReportFacts::words(JsonBody::parsed($request)['body'] ?? null, true);
            $person = $report['reporter_profile_id'];
            if ($person === null && $report['reporter_email'] === null) {
                throw new ReportRefused('Nobody can read an answer here: the person gave no email address.', 409, 'no_way_to_answer');
            }
            $this->reports->answer($report, $me, true, $body);
            $this->record('problem_report.answered', $report, $me, []);
            if ($person !== null) {
                $this->notices->answeredPerson($report['tenant_id'], $report['number'], $person);
                $emailed = null;
            } else {
                $emailed = $this->notices->answeredVisitor($report['tenant_id'], $report['number'], (string) $report['reporter_email'], $report['language'], $body);
            }

            return Response::json(['data' => $this->full($this->again($report)), 'emailed' => $emailed], 201)->withHeaders(self::PRIVATE);
        });
    }

    /**
     * What the platform administrators would read, before it is passed on; or
     * what they do read, after.
     *
     * @param array<string, string> $params
     */
    public function previewPassingOn(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, function (array $report, int $me) use ($request): Response {
            return self::data($report['passed_on_at'] !== null
                ? $this->passedOn($report)
                : PassedOnReport::of(
                    $report,
                    (self::query($request)['picture'] ?? 'true') !== 'false',
                    $this->workspaceName($report['tenant_id']),
                    $this->person($me, $this->names($report['tenant_id'], [$me])),
                    $this->reports->at(),
                ));
        });
    }

    /** @param array<string, string> $params */
    public function passOn(Request $request, array $params): Response
    {
        return $this->withReport($request, $params, function (array $report, int $me) use ($request): Response {
            $picture = JsonBody::parsed($request)['picture'] ?? null;
            if (!is_bool($picture)) {
                throw new ReportRefused('Say whether the picture goes along.', 422, 'picture_choice_missing');
            }
            $picture = $picture && $report['picture_file_id'] !== null;
            if ($this->reports->passOn($report['tenant_id'], $report['number'], $me, $picture)) {
                $this->record('problem_report.passed_on', $report, $me, ['picture' => $picture]);
                $this->notices->passedOn($report['id'], $this->workspaceName($report['tenant_id']));
            }

            return self::data($this->full($this->again($report)));
        });
    }

    // ── The platform administrators ──────────────────────────────────────

    /** @param array<string, string> $params */
    public function listPassedOn(Request $request, array $params = []): Response
    {
        return $this->asPlatformAdministrator($request, function () use ($request): Response {
            [$page, $size] = self::paging(self::query($request));
            $found = $this->reports->passedOnPage($size, ($page - 1) * $size);

            return Response::json([
                'data' => array_map(fn (array $r): array => ['id' => $r['id']] + $this->passedOn($r), $found['items']),
                'page' => $page,
                'per_page' => $size,
                'total' => $found['total'],
            ])->withHeaders(self::PRIVATE);
        });
    }

    /** @param array<string, string> $params */
    public function showPassedOn(Request $request, array $params): Response
    {
        return $this->asPlatformAdministrator($request, function () use ($params): Response {
            $report = $this->reports->findPassedOn((int) ($params['id'] ?? 0));

            return $report === null ? self::gone() : self::data(['id' => $report['id']] + $this->passedOn($report));
        });
    }

    /** @param array<string, string> $params */
    public function showPassedOnPicture(Request $request, array $params): Response
    {
        return $this->asPlatformAdministrator($request, function () use ($params): Response {
            $report = $this->reports->findPassedOn((int) ($params['id'] ?? 0));

            return $report === null || $this->passedOn($report)['picture'] !== true ? self::gone() : $this->picture($report);
        });
    }

    // ── What each reads ──────────────────────────────────────────────────

    /**
     * @param Report $report
     * @return array<string, mixed>
     */
    private function own(array $report): array
    {
        $answers = $this->reports->answers($report);
        // A customer and a private person don't get the names of the team.
        $named = !PrivatePeople::includes($this->db, (int) $report['reporter_profile_id'], $report['tenant_id'])
            && $this->kind((int) $report['reporter_profile_id'], $report['tenant_id']) === 'member';
        $names = $this->names($report['tenant_id'], array_column($answers, 'author_profile_id'));

        return [
            'number' => $report['number'],
            'label' => ProblemReports::label($report['number']),
            'status' => $report['status'],
            'words' => $report['words'],
            'picture' => $report['picture_file_id'] !== null,
            'answers' => array_map(fn (array $a): array => [
                'id' => $a['id'],
                'from_team' => $a['from_team'],
                'by' => $a['from_team'] && !$named ? null : $this->person($a['author_profile_id'], $names),
                'body' => $a['body'],
                'at' => $a['at'],
            ], $answers),
            'sent_at' => $report['created_at'],
            'closed_at' => $report['closed_at'],
            'passed_on_at' => $report['passed_on_at'],
            'goes_at' => ProblemReports::goesAt($report),
        ];
    }

    /**
     * @param Report $report
     * @param array<int, string> $names
     * @return array<string, mixed>
     */
    private function summary(array $report, array $names): array
    {
        return [
            'number' => $report['number'],
            'label' => ProblemReports::label($report['number']),
            'status' => $report['status'],
            'words' => $report['words'],
            'picture' => $report['picture_file_id'] !== null,
            'reporter' => $report['reporter_profile_id'] === null
                ? ['kind' => 'visitor', 'profile_id' => null, 'name' => null, 'email' => $report['reporter_email']]
                : ['kind' => $this->kind($report['reporter_profile_id'], $report['tenant_id'])] + $this->person($report['reporter_profile_id'], $names)
                    + ['email' => $this->address($report['reporter_profile_id'], $report['tenant_id'])],
            'page' => $report['page'],
            'sent_at' => $report['created_at'],
            'closed_at' => $report['closed_at'],
        ];
    }

    /**
     * @param Report $report
     * @return array<string, mixed>
     */
    private function full(array $report): array
    {
        $answers = $this->reports->answers($report);
        $names = $this->names($report['tenant_id'], [$report['reporter_profile_id'], $report['passed_on_by'], ...array_column($answers, 'author_profile_id')]);

        return $this->summary($report, $names) + PassedOnReport::facts($report) + [
            'answers' => array_map(fn (array $a): array => [
                'id' => $a['id'], 'from_team' => $a['from_team'], 'by' => $this->person($a['author_profile_id'], $names), 'body' => $a['body'], 'at' => $a['at'],
            ], $answers),
            'can_answer' => $report['reporter_profile_id'] !== null || $report['reporter_email'] !== null,
            'passed_on' => $report['passed_on_at'] === null ? null : [
                'by' => $this->person($report['passed_on_by'], $names), 'at' => $report['passed_on_at'], 'picture' => $report['passed_on_picture'],
            ],
            'goes_at' => ProblemReports::goesAt($report),
        ];
    }

    /**
     * @param Report $report one that was passed on
     * @return array<string, mixed>
     */
    private function passedOn(array $report): array
    {
        return PassedOnReport::of(
            $report,
            $report['passed_on_picture'],
            $this->workspaceName($report['tenant_id']),
            $this->person($report['passed_on_by'], $this->names($report['tenant_id'], [$report['passed_on_by']])),
            (string) $report['passed_on_at'],
        );
    }

    /** @param Report $report */
    private function picture(array $report): Response
    {
        $picture = $this->reports->picture($report);

        return $picture === null ? self::gone() : new Response(200, $picture['bytes'], [
            'Content-Type' => $picture['type'],
            'Content-Length' => (string) strlen($picture['bytes']),
            'Content-Disposition' => 'inline; filename="' . ProblemReports::label($report['number']) . ($picture['type'] === 'image/png' ? '.png' : '.jpg') . '"',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ] + self::PRIVATE);
    }

    // ── People ───────────────────────────────────────────────────────────

    /**
     * @param list<int|null> $ids
     * @return array<int, string>
     */
    private function names(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, is_int(...))));
        if ($ids === []) {
            return [];
        }
        // profiles is a GLOBAL table; the ids come from this workspace's report.
        $stmt = $this->db->prepare('SELECT id, display_name FROM profiles WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(int) $row['id']] = (string) $row['display_name'];
        }

        return PrivatePeople::names($this->db, $names, $tenantId);
    }

    /**
     * @param array<int, string> $names
     * @return array{profile_id: ?int, name: string}
     */
    private function person(?int $id, array $names): array
    {
        return ['profile_id' => $id, 'name' => $id === null ? '' : ($names[$id] ?? '')];
    }

    private function kind(int $profileId, int $tenantId): string
    {
        $stmt = $this->db->prepare("SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile AND kind = 'customer'");
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId]);

        return $stmt->fetchColumn() === false ? 'member' : 'customer';
    }

    private function address(int $profileId, int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT COALESCE(m.contact_email, pe.email) FROM memberships m
               LEFT JOIN profile_emails pe ON pe.profile_id = m.profile_id AND pe.is_primary = TRUE
              WHERE m.tenant_id = :tenant_id AND m.profile_id = :profile LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile' => $profileId]);
        $email = $stmt->fetchColumn();

        return is_string($email) && $email !== '' ? $email : null;
    }

    private function workspaceName(int $tenantId): string
    {
        $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);

        return (string) $stmt->fetchColumn();
    }

    // ── Who may ──────────────────────────────────────────────────────────

    /** @param \Closure(int, int): Response $do the workspace, and the person */
    private function asPerson(Request $request, \Closure $do): Response
    {
        $actor = $request->user;
        $tenantId = TenantContext::getTenantId();
        $me = is_object($actor) && is_int($actor->profile_id ?? null) ? $actor->profile_id : null;
        if ($tenantId === null || $me === null) {
            return Response::error('Unauthenticated', 401);
        }
        if (McpCallerScope::active() !== null || $request->isAgent() || ActiveApiKey::current() !== null
            || ($actor->type ?? null) === 'mcp' || ($actor->principal_kind ?? null) === McpPrincipal::KIND_AGENT) {
            return Response::error('Problem reports are for people. An agent, an AI app or an API key can\'t use them.', 403, ['code' => 'people_only']);
        }
        try {
            return $do($tenantId, $me);
        } catch (ReportRefused $e) {
            return self::refused($e);
        }
    }

    /**
     * @param array<string, string> $params
     * @param \Closure(Report, int): Response $do
     */
    private function withOwn(Request $request, array $params, \Closure $do): Response
    {
        return $this->asPerson($request, function (int $tenantId, int $me) use ($params, $do): Response {
            $report = $this->reports->findOwn($tenantId, (int) ($params['number'] ?? 0), $me);

            return $report === null ? self::gone() : $do($report, $me);
        });
    }

    /** @param \Closure(int, int): Response $do */
    private function asAdmin(Request $request, \Closure $do): Response
    {
        return $this->asPerson($request, fn (int $tenantId, int $me): Response => $this->roles->hasPermissionForProfile($me, CorePermissions::PROBLEM_REPORTS_MANAGE, $tenantId)
            ? $do($tenantId, $me)
            : Response::error('Insufficient permissions', 403, ['required' => CorePermissions::PROBLEM_REPORTS_MANAGE]));
    }

    /**
     * @param array<string, string> $params
     * @param \Closure(Report, int): Response $do
     */
    private function withReport(Request $request, array $params, \Closure $do): Response
    {
        return $this->asAdmin($request, function (int $tenantId, int $me) use ($params, $do): Response {
            $report = $this->reports->find($tenantId, (int) ($params['number'] ?? 0));

            return $report === null ? self::gone() : $do($report, $me);
        });
    }

    /** @param \Closure(): Response $do */
    private function asPlatformAdministrator(Request $request, \Closure $do): Response
    {
        return $this->asPerson($request, fn (int $tenantId, int $me): Response => $tenantId === SettingsService::SYSTEM_TENANT_ID
            && $this->roles->hasPermissionForProfile($me, CorePermissions::SETTINGS_MANAGE, $tenantId)
            ? $do()
            : Response::error('Insufficient permissions', 403, ['required' => CorePermissions::SETTINGS_MANAGE]));
    }

    // ── Parts ────────────────────────────────────────────────────────────

    private const PRIVATE = ['Cache-Control' => 'private, no-store'];

    /**
     * The report as sent: JSON, or a form with the JSON in `report` and the
     * picture in `picture`.
     *
     * @return array{0: array<string, mixed>, 1: ?string}
     *
     * @throws ReportRefused
     */
    public static function sent(Request $request): array
    {
        if (!str_starts_with(strtolower(trim((string) $request->getHeader('Content-Type'))), 'multipart/form-data')) {
            return [JsonBody::parsed($request), null];
        }
        $given = JsonBody::decode(UploadedFilePart::text($request, 'report'));
        try {
            $has = isset($request->getUploadedFiles()['picture']);

            return [$given, $has ? UploadedFilePart::read($request, 'picture')['bytes'] : null];
        } catch (UploadedFilePartException $e) {
            throw $e->status === 422
                ? new ReportRefused('The picture is too large. It can be up to ' . ReportPicture::MAX_MB . ' MB.', 422, 'picture_too_large', ['max_mb' => ReportPicture::MAX_MB])
                : new ReportRefused('The picture could not be read. Try another one.', 422, 'picture_unreadable');
        } catch (\Throwable) {
            throw new ReportRefused('The picture could not be read. Try another one.', 422, 'picture_unreadable');
        }
    }

    /** The sentence was written for the person; no other exception's text gets here. */
    public static function refused(ReportRefused $e): Response
    {
        return Response::error($e->sentence, $e->status, ['code' => $e->reason] + $e->values);
    }

    private function limited(int $tenantId, int $profileId): ?Response
    {
        return RateLimits::problemReportsPerPerson()->take($this->limits, "problem-reports:person:{$tenantId}:{$profileId}");
    }

    /**
     * @param Report $report
     * @param array<string, bool|string> $metadata never what anybody wrote
     */
    private function record(string $action, array $report, int $me, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $report['tenant_id'],
            'actor_user_id' => $me,
            'target_type' => 'problem_report',
            'target_id' => $report['id'],
            'metadata' => ['name' => ProblemReports::label($report['number'])] + $metadata,
        ]);
    }

    /**
     * @param Report $report
     * @return Report
     */
    private function again(array $report): array
    {
        return $this->reports->find($report['tenant_id'], $report['number']) ?? $report;
    }

    private static function data(mixed $data, int $status = 200): Response
    {
        return Response::json(['data' => $data], $status)->withHeaders(self::PRIVATE);
    }

    private static function gone(): Response
    {
        return Response::error('Not found', 404);
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: int, 1: int}
     */
    private static function paging(array $query): array
    {
        $whole = static fn (mixed $n, int $else): int => is_string($n) && ctype_digit($n) && strlen($n) < 7 ? max(1, (int) $n) : $else;

        return [$whole($query['page'] ?? null, 1), min(self::MAX_PAGE, $whole($query['per_page'] ?? null, self::PAGE))];
    }

    /** @return array<string, mixed> $_GET in production, the address in tests */
    private static function query(Request $request): array
    {
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);

        /** @var array<string, mixed> */
        return $_GET + $query;
    }
}
