<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources\Writers;

use PDO;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceValues;
use Whity\Core\Import\Sources\SourceWriter;

/**
 * Open deals from HubSpot (WHIT-1585) into the default pipeline, at the stage
 * whose name matches HubSpot's (`Appointment scheduled` or
 * `appointmentscheduled`), else the first. Won and lost deals stay out: the
 * pipeline is for work still going. The company and contact are linked when
 * they are in Whity. Undo archives the deals it made.
 */
final class DealWriter implements SourceWriter
{
    public function __construct(
        private readonly PDO $db,
        private readonly Deals $deals,
        private readonly Pipelines $pipelines,
        /** @var \Closure(int): string the workspace's currency */
        private readonly \Closure $defaultCurrency,
    ) {
    }

    public function entityType(): string
    {
        return Deals::RECORD_TYPE;
    }

    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array
    {
        $title = mb_substr($cells['title'] ?? '', 0, 200);
        if ($title === '') {
            return ['action' => 'skip', 'name' => '', 'reason' => 'No deal name'];
        }
        $stage = self::word($cells['stage'] ?? '');
        if (str_contains($stage, 'won')) {
            return ['action' => 'skip', 'name' => $title, 'reason' => 'Won already; only open deals come in'];
        }
        if (str_contains($stage, 'lost')) {
            return ['action' => 'skip', 'name' => $title, 'reason' => 'Lost already; only open deals come in'];
        }
        if (!isset($memory['pipeline'])) {
            $pipeline = $this->pipelines->get($tenantId, $this->pipelines->defaultId($tenantId));
            $memory['pipeline'] = ['id' => (int) $pipeline['id'], 'currency' => $pipeline['currency'] ?? null, 'stages' => $pipeline['stages']];
        }
        $stageId = null;
        foreach ($memory['pipeline']['stages'] as $s) {
            if ($s['archived_at'] !== null) {
                continue;
            }
            $names = [self::word($s['name'])];
            foreach (is_array($s['names']) ? $s['names'] : [] as $n) {
                $names[] = self::word((string) $n);
            }
            if ($stage !== '' && in_array($stage, $names, true)) {
                $stageId = (int) $s['id'];
                break;
            }
        }

        $currency = strtoupper($cells['currency'] ?? '');
        if ($currency !== '' && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return ['action' => 'skip', 'name' => $title, 'reason' => 'The currency ' . $cells['currency'] . ' isn’t a currency code such as USD'];
        }
        $currency = $currency !== '' ? $currency : (is_string($memory['pipeline']['currency']) ? $memory['pipeline']['currency'] : null);
        $data = ['title' => $title, 'pipeline_id' => $memory['pipeline']['id'], 'stage_id' => $stageId];
        try {
            if (($cells['amount'] ?? '') !== '') {
                $value = SourceValues::amount($cells['amount'], $currency ?? ($this->defaultCurrency)($tenantId));
                if ($value !== null && $value < 0) {
                    return ['action' => 'skip', 'name' => $title, 'reason' => 'The amount is below zero'];
                }
                $data['value_minor'] = $value ?? 0;
            }
            $close = SourceValues::date($cells['close_date'] ?? '', (string) ($options['dates'] ?? 'mdy'));
        } catch (\InvalidArgumentException $e) {
            return ['action' => 'skip', 'name' => $title, 'reason' => $e->getMessage()];
        }
        if ($currency !== null) {
            $data['currency'] = $currency;
        }
        if ($close !== null) {
            $data['expected_close_on'] = $close;
        }
        if (($cells['company'] ?? '') !== '') {
            $data['company_id'] = $this->contact($tenantId, 'name', $cells['company'], 'company');
        }
        if (($cells['contact'] ?? '') !== '') {
            $contact = $cells['contact'];
            $data['contact_id'] = str_contains($contact, '@')
                ? $this->contact($tenantId, 'email', $contact, 'person')
                : $this->contact($tenantId, 'name', $contact, 'person');
        }

        return ['action' => 'create', 'name' => $title, 'data' => $data];
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->deals->row($tenantId, $id) !== null;
    }

    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array
    {
        /** @var array<string, mixed> $data */
        $data = array_filter($row['data'], static fn ($v): bool => $v !== null);
        $deal = $this->deals->create($tenantId, DealViewer::everyone($actor), $actor, $data, ['source' => 'import']);

        return ['entity_id' => (int) $deal['deal']['id'], 'before' => null];
    }

    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void
    {
        if ($action === 'created' && $this->deals->row($tenantId, $entityId) !== null) {
            $this->deals->archive($tenantId, DealViewer::everyone(), $entityId, true);
        }
    }

    private function contact(int $tenantId, string $by, string $value, string $kind): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM contacts WHERE tenant_id = :tenant_id AND archived_at IS NULL AND LOWER(' . ($by === 'email' ? 'email' : 'name') . ') = LOWER(:value)
              ORDER BY CASE WHEN kind = :kind THEN 0 ELSE 1 END, id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':value' => trim($value), ':kind' => $kind]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** `Appointment Scheduled` and `appointmentscheduled` read the same. */
    private static function word(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($s)));
    }
}
