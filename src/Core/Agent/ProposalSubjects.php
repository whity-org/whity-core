<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;
use PDO;
use Throwable;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;

/**
 * What a proposal acts on, in one plain line (WHIT-1641), such as
 * "INV-2026-0002 · $522.00 · Example Bakery".
 *
 * Approval cards hide raw ids, so two proposals that email different invoices
 * read the same without this. The subject is WORKED OUT ON READ from the
 * operation's route and the proposal's `id` argument, not stored when the
 * proposal is made: it helps every agent's proposals (not only the
 * assistant's), needs no migration, and follows the record if it is renamed.
 *
 * What it knows (the record a route acts on, by the route's path):
 *
 *  - `/api/accounting/invoices/{id}…` and `/api/accounting/bills/{id}…`:
 *    number (a bill without one uses the supplier's), total, contact;
 *  - `/api/accounting/payments/{id}…`: number, amount, contact.
 *
 * Anything else, a record that is gone, or one in another workspace has no
 * subject (null), and the card shows what it showed before.
 *
 * MONEY (CU.1–CU.4): the row's own currency with its own decimals, by
 * {@see Currency::display()}: "$522.00", "JOD 49.000", Western digits in both
 * languages. The line holds no words, so it reads the same in English and
 * Arabic; a client isolates it (dir="ltr") inside Arabic text.
 *
 * TENANCY: every read carries `tenant_id = :tenant_id` for the caller's
 * workspace, the contact join included, so an id copied from another
 * workspace names nothing.
 */
final class ProposalSubjects
{
    public const SEPARATOR = ' · ';

    /** @var array<string, array{table: string, total: string}> */
    private const RECORDS = [
        'invoice' => ['table' => 'acc_invoices', 'total' => 'total_minor'],
        'payment' => ['table' => 'acc_payments', 'total' => 'amount_minor'],
    ];

    /** Path prefix (with `{id}` already normalised) => the record it acts on. */
    private const ROUTES = [
        '/api/accounting/invoices/{id}' => 'invoice',
        '/api/accounting/bills/{id}'    => 'invoice',
        '/api/accounting/payments/{id}' => 'payment',
    ];

    /**
     * @param Closure(string): ?string $routeOf tool name => the path of the route it runs, or null
     */
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $routeOf,
        private readonly ?BranchedInvoices $invoices = null,
    ) {
    }

    /**
     * The subject of each proposal that has one, by proposal id.
     *
     * Never throws: a lookup that fails leaves the cards as they were rather
     * than blanking the list.
     *
     * @param list<array<string, mixed>> $proposals rows as AgentProposalRepository answers them
     * @return array<int, string>
     */
    public function for(int $tenantId, array $proposals): array
    {
        try {
            return $this->resolve($tenantId, $proposals);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure("[ProposalSubjects] tenant {$tenantId}", $e);

            return [];
        }
    }

    /**
     * The subject of one proposal, or null.
     *
     * @param array<string, mixed> $proposal
     */
    public function one(int $tenantId, array $proposal): ?string
    {
        return $this->for($tenantId, [$proposal])[(int) ($proposal['id'] ?? 0)] ?? null;
    }

    /**
     * The record a route path acts on, or null. Takes a path as registered
     * (`/api/v1/accounting/invoices/{id:\d+}/send`) or plain.
     */
    public static function recordFor(string $path): ?string
    {
        $plain = self::plainPath($path);
        foreach (self::ROUTES as $prefix => $record) {
            if ($plain === $prefix || str_starts_with($plain, $prefix . '/')) {
                return $record;
            }
        }

        return null;
    }

    /** `/api/v1/accounting/invoices/{id:\d+}/send` as `/api/accounting/invoices/{id}/send`. */
    public static function plainPath(string $path): string
    {
        return (string) preg_replace(['#^/api/v\d+/#', '#\{(\w+):[^}]*\}#'], ['/api/', '{$1}'], $path);
    }

    /**
     * @param list<array<string, mixed>> $proposals
     * @return array<int, string>
     */
    private function resolve(int $tenantId, array $proposals): array
    {
        $routes = [];
        $wanted = [];
        foreach ($proposals as $proposal) {
            $tool = (string) ($proposal['tool'] ?? '');
            if (!array_key_exists($tool, $routes)) {
                $path = ($this->routeOf)($tool);
                $routes[$tool] = is_string($path) ? self::recordFor($path) : null;
            }
            $record = $routes[$tool];
            $recordId = self::idOf($proposal['arguments'] ?? null);
            if ($record !== null && $recordId !== null) {
                $reader = (int) ($proposal['on_behalf_of_profile_id'] ?? 0);
                if ($record === 'invoice' && $reader > 0 && $this->invoices?->hidden($tenantId, $reader, 'invoice', $recordId) === true) {
                    continue; // another branch's: the card goes without its line
                }
                $wanted[$record][(int) $proposal['id']] = $recordId;
            }
        }

        $subjects = [];
        foreach ($wanted as $record => $byProposal) {
            $lines = $this->lines($tenantId, $record, array_values(array_unique($byProposal)));
            foreach ($byProposal as $proposalId => $recordId) {
                if (isset($lines[$recordId])) {
                    $subjects[$proposalId] = $lines[$recordId];
                }
            }
        }

        return $subjects;
    }

    /**
     * One line per record found in the workspace.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function lines(int $tenantId, string $record, array $ids): array
    {
        $spec = self::RECORDS[$record];
        $marks = [];
        $params = [':tenant_id' => $tenantId];
        foreach ($ids as $i => $id) {
            $marks[] = ":id{$i}";
            $params[":id{$i}"] = $id;
        }
        $number = $record === 'invoice' ? 'COALESCE(r.number, r.supplier_number)' : 'r.number';
        $stmt = $this->db->prepare(
            "SELECT r.id, {$number} AS number, r.{$spec['total']} AS amount, r.currency, c.name AS contact
               FROM {$spec['table']} r
               LEFT JOIN contacts c ON c.id = r.contact_id AND c.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.id IN (" . implode(', ', $marks) . ')'
        );
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $line = self::line($row['number'] ?? null, $row['amount'] ?? null, $row['currency'] ?? null, $row['contact'] ?? null);
            if ($line !== null) {
                $out[(int) $row['id']] = $line;
            }
        }

        return $out;
    }

    /** "INV-2026-0002 · $522.00 · Example Bakery", leaving out any part it doesn't have. */
    public static function line(mixed $number, mixed $amountMinor, mixed $currency, mixed $contact): ?string
    {
        $parts = [];
        if (is_string($number) && trim($number) !== '') {
            $parts[] = trim($number);
        }
        if (is_numeric($amountMinor) && is_string($currency) && $currency !== '') {
            try {
                $parts[] = Currency::display((int) $amountMinor, $currency);
            } catch (Throwable) {
                // A malformed currency code: the line goes without its amount.
            }
        }
        if (is_string($contact) && trim($contact) !== '') {
            $parts[] = trim($contact);
        }

        return $parts === [] ? null : implode(self::SEPARATOR, $parts);
    }

    /** The number of the record a call is about, when it names one. */
    public static function idOf(mixed $arguments): ?int
    {
        $id = is_array($arguments) ? ($arguments['id'] ?? null) : null;
        if (is_int($id)) {
            return $id > 0 ? $id : null;
        }

        return is_string($id) && ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }
}
