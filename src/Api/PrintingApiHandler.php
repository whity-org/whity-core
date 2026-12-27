<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Identity\AssignableRole;
use Whity\Core\Printing\LabelDocument;
use Whity\Core\Printing\LabelSettings;
use Whity\Core\Printing\LabelsForPrinter;
use Whity\Core\Printing\PagesForPrinter;
use Whity\Core\Printing\PrintAccess;
use Whity\Core\Printing\PrintComputers;
use Whity\Core\Printing\Printers;
use Whity\Core\Printing\PrintJobs;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Printing from the browser, people's side (WHIT-2155, whity-desktop ADR 0011).
 * The computer's side is {@see RunnerApiHandler}.
 *
 * With `printers:manage`:
 *   GET    /api/printing                          on or off, the computers, their printers, the last jobs
 *   PATCH  /api/printing                          turn it on or off
 *   POST   /api/printing/codes                    a code for a new computer, shown once
 *   POST   /api/printing/computers/{id}/approve
 *   DELETE /api/printing/computers/{id}           ends its access now
 *   PATCH  /api/printing/printers/{id}            its name, what it prints, who may use it, on or off
 *   POST   /api/printing/printers/{id}/test       print a test page
 *
 * With `printers:print`:
 *   GET    /api/printing/printers                 the ones this person may use
 *   POST   /api/printing/labels                   print labels from a description
 *   POST   /api/documents/{id}/print              print a finished document they may read
 *   GET    /api/printing/jobs/{id}                one of their own jobs
 *   DELETE /api/printing/jobs/{id}                take it back while it waits
 *
 * People only: an agent or an API key reaches none of this.
 *
 * @phpstan-import-type Computer from PrintComputers
 * @phpstan-import-type Printer from Printers
 * @phpstan-import-type Job from PrintJobs
 */
final class PrintingApiHandler
{
    /** Why a job wasn't made: the status and the words. */
    private const REFUSALS = [
        PrintAccess::OFF => [409, 'Printing is turned off in this workspace.'],
        PrintAccess::NO_PERMISSION => [403, 'You can\'t print here. Ask an admin.'],
        PrintAccess::PRINTER_OFF => [409, 'This printer is turned off.'],
        PrintAccess::ROLE => [403, 'Your role can\'t use this printer. Ask an admin.'],
        PrintAccess::PLUGIN => [403, 'This plugin can\'t use this printer. Ask an admin.'],
        'key_reused' => [409, 'This key was already used for a different print. Use a new one for each print.'],
        'wrong_kind' => [422, 'This printer is for something else.'],
        'too_many_copies' => [422, 'That is more copies than this printer allows in one go.'],
        'bad_document' => [422, 'This document can\'t be printed.'],
        'not_a_receipt' => [422, 'This document is wider than a receipt. Choose an office printer.'],
        'too_long' => [422, 'This document is too long to print here. Download it and print it from your computer.'],
        'renderer_outdated' => [503, 'The print service needs an update. Ask an admin.'],
        'renderer_away' => [503, 'The print service isn\'t answering. Try again in a minute.'],
        'wrong_label_size' => [422, 'These labels are not the size this printer is set up for.'],
        'outside_print_area' => [422, 'Part of this label is where the printer can\'t print. Leave more room at the edges, or ask an admin to check the printer\'s position.'],
        'line_full' => [409, 'Too many prints are waiting for this printer. Check the computer it is connected to.'],
    ];

    /**
     * @param \Closure(): string                 $origin the address of this Whity, without a slash at the end
     * @param \Closure(int): ?string             $handleOf a workspace's handle
     * @param (\Closure(int, int): void)|null    $nudge  tells a computer (workspace, computer) to look
     * @param (\Closure(Request, array<string, string>): (string|Response))|null $pdfOf the finished PDF of a document this person may read
     * @param (\Closure(int): list<array{key: string, name: array{en: string, ar: string}}>)|null $pluginsOf the plugins on in a workspace that print
     */
    public function __construct(
        private readonly PrintComputers $computers,
        private readonly Printers $printers,
        private readonly PrintJobs $jobs,
        private readonly PrintAccess $access,
        private readonly RoleChecker $roles,
        private readonly AssignableRole $assignable,
        private readonly SettingsService $settings,
        private readonly \Closure $origin,
        private readonly \Closure $handleOf,
        private readonly ?SharedStoreInterface $limits = null,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $nudge = null,
        private readonly ?PagesForPrinter $pages = null,
        private readonly ?\Closure $pdfOf = null,
        private readonly ?\Closure $pluginsOf = null,
    ) {
    }

    // ── Managing ─────────────────────────────────────────────────────────

    public function overview(Request $request): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId] = $who;
        $this->jobs->settle($tenantId);
        $byComputer = [];
        foreach ($this->printers->all($tenantId) as $printer) {
            $byComputer[$printer['computer_id']][] = $this->managed($printer);
        }

        return Response::json(['data' => [
            'on' => $this->access->isOn($tenantId),
            'computers' => array_map(
                fn (array $c): array => $this->computer($c) + ['printers' => $byComputer[$c['id']] ?? []],
                $this->computers->list($tenantId)
            ),
            'jobs' => array_map(self::job(...), $this->jobs->recent($tenantId)),
            'roles' => $this->rolesHere($tenantId),
            'plugins' => $this->pluginsHere($tenantId),
        ]]);
    }

    public function change(Request $request): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $on = JsonBody::parsed($request)['on'] ?? null;
        if (!is_bool($on)) {
            return Response::error('Say whether printing is on: true or false.', 422, ['field' => 'on']);
        }
        if ($on !== $this->access->isOn($tenantId)) {
            $this->settings->setTenant($tenantId, SettingsRegistry::PRINTING_ENABLED, $on ? 'true' : 'false');
            $this->record($on ? 'printing.turned_on' : 'printing.turned_off', $tenantId, $profileId, 'tenant', $tenantId, []);
        }
        if (!$on) {
            $this->jobs->cancelForWorkspace($tenantId);
        }
        foreach ($this->computers->list($tenantId) as $computer) {
            $this->tell($tenantId, $computer['id']);
        }

        return Response::json(['data' => ['on' => $on]]);
    }

    public function makeCode(Request $request): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        if (!$this->access->isOn($tenantId)) {
            return $this->refused(PrintAccess::OFF);
        }
        if (!$this->computers->hasRoom($tenantId)) {
            return Response::error(sprintf('A workspace can connect %d computers. Remove one first.', PrintComputers::MAX_COMPUTERS), 409, ['code' => 'too_many_computers']);
        }
        $handle = ($this->handleOf)($tenantId);
        if ($handle === null) {
            return Response::error('This workspace needs an address first. Choose one in Settings.', 409, ['code' => 'no_handle']);
        }
        $code = $this->computers->makeCode($tenantId, $profileId);
        $this->record('printing.code_made', $tenantId, $profileId, 'tenant', $tenantId, []);

        return Response::json(['data' => [
            'code' => $code['code'],
            'expires_at' => self::iso($code['expires_at']),
            'address' => ($this->origin)() . '/@' . $handle,
        ]], 201)->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $id = (int) ($params['id'] ?? 0);
        $computer = $this->computers->find($tenantId, $id);
        if ($computer === null) {
            return self::gone();
        }
        if ($computer['approved_at'] === null) {
            if (!$this->computers->approve($tenantId, $id, $profileId)) {
                return Response::error('This computer waited too long. Add it again with a new code.', 409, ['code' => 'waited_too_long']);
            }
            $this->record('printing.computer_approved', $tenantId, $profileId, 'print_computer', $id, ['name' => $computer['name']]);
            $this->tell($tenantId, $id);
            $computer = $this->computers->find($tenantId, $id) ?? $computer;
        }

        return Response::json(['data' => $this->computer($computer) + ['printers' => array_map($this->managed(...), $this->printers->ofComputer($tenantId, $id))]]);
    }

    /** @param array<string, string> $params */
    public function remove(Request $request, array $params): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $id = (int) ($params['id'] ?? 0);
        $computer = $this->computers->find($tenantId, $id);
        if ($computer === null || !$this->computers->remove($tenantId, $id)) {
            return self::gone();
        }
        $this->jobs->endForComputer($tenantId, $id);
        $this->record('printing.computer_removed', $tenantId, $profileId, 'print_computer', $id, ['name' => $computer['name']]);
        $this->tell($tenantId, $id);

        return new Response(204, '');
    }

    /** @param array<string, string> $params */
    public function savePrinter(Request $request, array $params): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $printer = $this->printers->find($tenantId, (int) ($params['id'] ?? 0));
        if ($printer === null) {
            return self::gone();
        }
        $body = JsonBody::parsed($request);

        $name = $printer['name'];
        if (array_key_exists('name', $body)) {
            $name = is_string($body['name']) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > Printers::MAX_NAME || preg_match('/[\p{Cc}]/u', $name) !== 0) {
                return Response::error(sprintf('Give the printer a name of up to %d letters.', Printers::MAX_NAME), 422, ['field' => 'name']);
            }
        }
        $kind = $body['kind'] ?? $printer['kind'];
        if (!is_string($kind) || !in_array($kind, Printers::KINDS, true)) {
            return Response::error('Choose what this printer prints.', 422, ['field' => 'kind']);
        }
        $roleIds = $body['role_ids'] ?? $printer['role_ids'];
        if (!is_array($roleIds) || !array_is_list($roleIds) || count($roleIds) > 200) {
            return Response::error('Choose who may use this printer.', 422, ['field' => 'role_ids']);
        }
        $known = $this->assignable->names($tenantId);
        foreach ($roleIds as $roleId) {
            if (!is_int($roleId) || (!isset($known[$roleId]) && !in_array($roleId, $printer['role_ids'], true))) {
                return Response::error('Choose who may use this printer.', 422, ['field' => 'role_ids']);
            }
        }
        /** @var list<int> $roleIds */
        $plugins = $body['plugins'] ?? $printer['plugins'];
        $known = [...array_column($this->pluginsHere($tenantId), 'key'), ...$printer['plugins']];
        if (!is_array($plugins) || !array_is_list($plugins) || array_filter($plugins, static fn (mixed $key): bool => !in_array($key, $known, true)) !== []) {
            return Response::error('Choose the plugins that may use this printer.', 422, ['field' => 'plugins']);
        }
        /** @var list<string> $plugins */
        $settings = $printer['settings'];
        if (array_key_exists('max_copies', $body)) {
            $most = $body['max_copies'];
            if ($most !== null && (!is_int($most) || $most < 1 || $most > Printers::MOST_COPIES)) {
                return Response::error(sprintf('The most copies is a number from 1 to %d.', Printers::MOST_COPIES), 422, ['field' => 'max_copies']);
            }
            unset($settings['max_copies']);
            if ($most !== null && $kind !== Printers::DOCUMENT) {
                $settings['max_copies'] = $most;
            }
        }
        if (array_key_exists('label', $body) && $kind === Printers::LABEL) {
            $label = LabelSettings::read($body['label'], LabelSettings::of($settings));
            if ($label === null) {
                return Response::error('Check the size of the labels and how they are printed.', 422, ['field' => 'label']);
            }
            $settings['label'] = $label;
        }
        $on = $body['on'] ?? $printer['allowed_at'] !== null;
        if (!is_bool($on)) {
            return Response::error('Say whether the printer is on: true or false.', 422, ['field' => 'on']);
        }
        if ($on && $name === null) {
            return Response::error('Give the printer a name first.', 422, ['field' => 'name']);
        }
        if ($on && $roleIds === []) {
            return Response::error('Choose at least one role that may use this printer.', 422, ['field' => 'role_ids']);
        }

        $this->printers->save($tenantId, $printer['id'], $profileId, $name, $kind, $on, $roleIds, $settings, $plugins);
        $wasOn = $printer['allowed_at'] !== null;
        if (!$on) {
            $this->jobs->cancelForPrinter($tenantId, $printer['id']);
        }
        $this->record(
            $on === $wasOn ? 'printing.printer_changed' : ($on ? 'printing.printer_turned_on' : 'printing.printer_turned_off'),
            $tenantId,
            $profileId,
            'printer',
            $printer['id'],
            ['name' => $name ?? $printer['system_name'], 'kind' => $kind, 'role_ids' => $roleIds, 'plugins' => array_values(array_unique($plugins))]
        );
        $this->tell($tenantId, $printer['computer_id']);

        return Response::json(['data' => $this->managed($this->printers->find($tenantId, $printer['id']) ?? $printer)]);
    }

    /** @param array<string, string> $params */
    public function test(Request $request, array $params): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $printer = $this->printers->find($tenantId, (int) ($params['id'] ?? 0));
        if ($printer === null) {
            return self::gone();
        }
        $key = self::key($request);
        if ($key === null) {
            return self::badKey();
        }
        $limited = $this->limited($tenantId, $profileId);
        if ($limited !== null) {
            return $limited;
        }

        return $this->answer($this->jobs->create($tenantId, $profileId, $printer, PrintJobs::TEST, $key));
    }

    // ── Printing ─────────────────────────────────────────────────────────

    public function mine(Request $request): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_PRINT);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $online = [];
        foreach ($this->computers->list($tenantId) as $computer) {
            $online[$computer['id']] = $this->computers->isOnline($computer);
        }
        $out = [];
        foreach ($this->printers->all($tenantId) as $printer) {
            if ($this->access->refusal($tenantId, $profileId, $printer, $printer['kind']) === null) {
                $out[] = [
                    'id' => $printer['id'],
                    'name' => $printer['name'],
                    'kind' => $printer['kind'],
                    'online' => ($online[$printer['computer_id']] ?? false) && $printer['missing_since'] === null,
                    'max_copies' => Printers::maxCopies($printer),
                    'label' => $printer['kind'] === Printers::LABEL ? LabelSettings::of($printer['settings']) : null,
                ];
            }
        }

        return Response::json(['data' => $out]);
    }

    /** Prints labels from our own description of them ({@see LabelDocument}). */
    public function labels(Request $request): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_PRINT);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $body = JsonBody::parsed($request);
        $key = self::key($request);
        if ($key === null) {
            return self::badKey();
        }
        $copies = $body['copies'] ?? 1;
        $printerId = $body['printer_id'] ?? null;
        if (!is_int($copies) || !is_int($printerId)) {
            return Response::error('Send the printer and how many copies.', 422, ['field' => is_int($copies) ? 'printer_id' : 'copies']);
        }
        $printer = $this->printers->find($tenantId, $printerId);
        if ($printer === null) {
            return self::gone();
        }
        $label = LabelDocument::read($body['label'] ?? null);
        if (is_string($label)) {
            return Response::error($label, 422, ['field' => 'label', 'code' => 'bad_label']);
        }
        $limited = $this->limited($tenantId, $profileId);
        if ($limited !== null) {
            return $limited;
        }

        return $this->answer($this->jobs->create($tenantId, $profileId, $printer, Printers::LABEL, $key, $copies, static fn (): array|string => LabelsForPrinter::make($label, $printer, $copies), sha256: hash('sha256', $label->document()['bytes'])));
    }

    /**
     * Prints a finished document, as it is stored: nothing is made anew.
     *
     * @param array<string, string> $params
     */
    public function document(Request $request, array $params): Response
    {
        $who = $this->who($request, CorePermissions::PRINTERS_PRINT);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        if ($this->pages === null || $this->pdfOf === null || !$this->roles->hasPermissionForProfile($profileId, CorePermissions::DOCUMENTS_READ, $tenantId)) {
            return Response::error('Forbidden', 403);
        }
        $body = JsonBody::parsed($request);
        $key = self::key($request);
        if ($key === null) {
            return self::badKey();
        }
        $copies = $body['copies'] ?? 1;
        $printerId = $body['printer_id'] ?? null;
        if (!is_int($copies) || !is_int($printerId)) {
            return Response::error('Send the printer and how many copies.', 422, ['field' => is_int($copies) ? 'printer_id' : 'copies']);
        }
        $printer = $this->printers->find($tenantId, $printerId);
        if ($printer === null) {
            return self::gone();
        }
        $limited = $this->limited($tenantId, $profileId);
        if ($limited !== null) {
            return $limited;
        }
        // Read before anything is said about a job: a document they may not
        // see has none.
        $pdf = ($this->pdfOf)($request, $params);
        if ($pdf instanceof Response) {
            return $pdf;
        }

        return $this->answer($this->jobs->create($tenantId, $profileId, $printer, $printer['kind'], $key, $copies, fn (): array|string => $this->pages->make($pdf, $printer), documentId: (int) ($params['id'] ?? 0)));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $job = $this->ownJob($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        $this->jobs->settle($job['tenant_id']);

        return Response::json(['data' => self::job($this->jobs->find($job['tenant_id'], $job['id']) ?? $job)]);
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        $job = $this->ownJob($request, $params);
        if ($job instanceof Response) {
            return $job;
        }
        if (!$this->jobs->cancel($job['tenant_id'], $job['id'])) {
            return Response::error('The computer already took this one.', 409, ['code' => 'already_taken']);
        }

        return Response::json(['data' => self::job($this->jobs->find($job['tenant_id'], $job['id']) ?? $job)]);
    }

    /**
     * The roles a printer can be given to, and whether each may print at all.
     *
     * @return list<array{id: int, name: string, can_print: bool}>
     */
    private function rolesHere(int $tenantId): array
    {
        $out = [];
        foreach ($this->assignable->names($tenantId) as $id => $name) {
            $out[] = ['id' => $id, 'name' => $name, 'can_print' => in_array(CorePermissions::PRINTERS_PRINT, $this->roles->getEffectivePermissionsForRole($id, $tenantId), true)];
        }

        return $out;
    }

    /** @return list<array{key: string, name: array{en: string, ar: string}}> the plugins a printer can be given to */
    private function pluginsHere(int $tenantId): array
    {
        return $this->pluginsOf === null ? [] : ($this->pluginsOf)($tenantId);
    }

    // ── Parts ────────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $params
     * @return Job|Response
     */
    private function ownJob(Request $request, array $params): array|Response
    {
        // Someone who only manages printers follows the test page they sent.
        $who = $this->who($request, CorePermissions::PRINTERS_PRINT, CorePermissions::PRINTERS_MANAGE);
        if ($who instanceof Response) {
            return $who;
        }
        [$tenantId, $profileId] = $who;
        $job = $this->jobs->find($tenantId, (int) ($params['id'] ?? 0));

        return $job === null || $job['profile_id'] !== $profileId ? self::gone() : $job;
    }

    private static function key(Request $request): ?string
    {
        $key = JsonBody::parsed($request)['key'] ?? null;

        return is_string($key) && preg_match('/^[\x21-\x7E]{8,100}$/D', $key) === 1 ? $key : null;
    }

    private static function badKey(): Response
    {
        return Response::error('Send a key of 8 to 100 letters, digits or symbols, such as a UUID: a new one for each print.', 422, ['field' => 'key']);
    }

    private function limited(int $tenantId, int $profileId): ?Response
    {
        return $this->limits === null ? null : RateLimits::printsPerPerson()->take($this->limits, "printing:person:{$tenantId}:{$profileId}");
    }

    /** @param array{job: Job, new: bool}|string $made */
    private function answer(array|string $made): Response
    {
        return is_string($made) ? $this->refused($made) : Response::json(['data' => self::job($made['job'])], $made['new'] ? 201 : 200);
    }

    private function refused(string $code): Response
    {
        [$status, $words] = self::REFUSALS[$code];

        return Response::error($words, $status, ['code' => $code]);
    }

    private static function gone(): Response
    {
        return Response::error('Not found', 404);
    }

    /**
     * @param Computer $computer
     * @return array<string, mixed>
     */
    private function computer(array $computer): array
    {
        return [
            'id' => $computer['id'],
            'name' => $computer['name'],
            'status' => match (true) {
                $computer['approved_at'] === null => 'waiting',
                $this->computers->isOnline($computer) => 'online',
                default => 'offline',
            },
            // Only useful while someone compares it.
            'check_number' => $computer['approved_at'] === null ? $computer['check_number'] : null,
            'platform' => $computer['platform'],
            'version' => $computer['version'],
            'last_seen_at' => self::iso($computer['last_seen_at']),
            'created_at' => self::iso($computer['created_at']),
        ];
    }

    /**
     * @param Printer $printer
     * @return array<string, mixed>
     */
    private function managed(array $printer): array
    {
        return [
            'id' => $printer['id'],
            'name' => $printer['name'],
            'system_name' => $printer['system_name'],
            'kind' => $printer['kind'],
            'on' => $printer['allowed_at'] !== null,
            'missing' => $printer['missing_since'] !== null,
            'role_ids' => $printer['role_ids'],
            'plugins' => $printer['plugins'],
            'max_copies' => Printers::maxCopies($printer),
            'label' => $printer['kind'] === Printers::LABEL ? LabelSettings::of($printer['settings']) : null,
        ];
    }

    /**
     * @param Job $job
     * @return array<string, mixed>
     */
    private static function job(array $job): array
    {
        return [
            'id' => $job['id'],
            'printer_id' => $job['printer_id'],
            'printer' => $job['printer_name'],
            'computer' => $job['computer_name'],
            'kind' => $job['kind'],
            'copies' => $job['copies'],
            'state' => $job['state'],
            'reason' => $job['reason'],
            'created_at' => self::iso($job['created_at']),
            'ended_at' => self::iso($job['ended_at']),
        ];
    }

    private static function iso(?string $value): ?string
    {
        return $value === null ? null : str_replace(' ', 'T', $value) . 'Z';
    }

    private function tell(int $tenantId, int $computerId): void
    {
        if ($this->nudge !== null) {
            ($this->nudge)($tenantId, $computerId);
        }
    }

    /** @param array<string, mixed> $metadata */
    private function record(string $action, int $tenantId, int $actor, string $type, int $id, array $metadata): void
    {
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => $type, 'target_id' => $id, 'metadata' => $metadata,
        ]);
    }

    /** @return array{0: int, 1: int}|Response workspace, person */
    private function who(Request $request, string ...$anyOf): array|Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $tenantId === 0 || $profileId === null) {
            return Response::error('Authentication required', 401);
        }
        if (\Whity\Mcp\Auth\McpCallerScope::active() !== null || $request->isAgent() || ActiveApiKey::current() !== null
            || in_array($actor->type ?? null, ['mcp', ApiKeyGate::CLAIM_TYPE], true)
            || array_filter($anyOf, fn (string $permission): bool => $this->roles->hasPermissionForProfile($profileId, $permission, $tenantId)) === []) {
            return Response::error('Forbidden', 403);
        }

        return [$tenantId, $profileId];
    }
}
