<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources\Writers;

use PDO;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\PhoneNumber;
use Whity\Core\Db\DbBool;
use Whity\Core\Import\ArchivedContacts;
use Whity\Core\Import\ImportJobRepository;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceImportRejectedException;
use Whity\Core\Import\Sources\SourceValues;
use Whity\Core\Import\Sources\SourceWriter;
use Whity\Http\Validation\Field;

/**
 * Contacts from HubSpot (contacts, companies), Odoo (contacts) and QuickBooks
 * (customers, suppliers), WHIT-1585.
 *
 * A row already in Whity, found by email, tax number, mobile or (for a
 * company) its name, is linked and fills only the fields the contact has
 * empty; a blank never empties anything, and a row only ever adds a role
 * (customer, supplier). A person's company is linked when a company of that
 * name is in Whity. A contact that undoing an import archived is brought back
 * the same way ({@see ArchivedContacts}), and archived again by the undo.
 */
final class ContactWriter implements SourceWriter
{
    private const FIELDS = ['name', 'contact_person', 'email', 'mobile', 'phone', 'tax_number', 'payment_terms', 'address', 'notes', 'job_title', 'website'];

    public function __construct(
        private readonly PDO $db,
        private readonly ContactRepository $contacts,
    ) {
    }

    public function entityType(): string
    {
        return 'contact';
    }

    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array
    {
        $first = $cells['first_name'] ?? '';
        $last = $cells['last_name'] ?? '';
        $name = ($cells['name'] ?? '') !== '' ? $cells['name'] : trim($first . ' ' . $last);
        $name = $name !== '' ? $name : ($cells['email'] ?? '');
        if ($name === '') {
            return ['action' => 'skip', 'name' => '', 'reason' => 'No name'];
        }

        $kind = $file->defaults['contact_kind'] ?? null;
        if ($kind === null) {
            $kind = SourceValues::yes($cells['is_company'] ?? '') === true ? 'company' : 'person';
        }
        $role = $file->defaults['role'] ?? null;
        $customer = $role === 'customer';
        $supplier = $role === 'supplier';
        if ($role === null) {
            $customer = SourceValues::yes($cells['customer_rank'] ?? '') === true;
            $supplier = SourceValues::yes($cells['supplier_rank'] ?? '') === true;
            $customer = $customer || !$supplier;
        }

        $fields = ['name' => $name];
        foreach (['contact_person', 'tax_number', 'payment_terms', 'notes', 'job_title', 'website'] as $key) {
            if (($cells[$key] ?? '') !== '') {
                $fields[$key] = $cells[$key];
            }
        }
        $address = implode(', ', array_values(array_filter([$cells['address'] ?? '', $cells['city'] ?? '', $cells['country'] ?? ''], static fn (string $p): bool => $p !== '')));
        if ($address !== '') {
            $fields['address'] = $address;
        }
        if (($cells['email'] ?? '') !== '') {
            $email = mb_strtolower($cells['email']);
            if (!Field::isEmail($email)) {
                return ['action' => 'skip', 'name' => $name, 'reason' => 'The email address doesn’t look right'];
            }
            $fields['email'] = $email;
        }
        $country = is_string($options['country_code'] ?? null) ? $options['country_code'] : null;
        foreach (['mobile' => 'mobile', 'phone' => 'phone'] as $key => $word) {
            if (($cells[$key] ?? '') === '') {
                continue;
            }
            $tidy = PhoneNumber::tidy($cells[$key], $country);
            if ($tidy === null) {
                return ['action' => 'skip', 'name' => $name, 'reason' => 'The ' . $word . ' number doesn’t look right'];
            }
            $fields[$key] = $tidy['value'];
        }
        foreach ($fields as $key => $value) {
            $max = ContactRepository::TEXT_FIELDS[$key];
            if (mb_strlen($value) > $max) {
                return ['action' => 'skip', 'name' => $name, 'reason' => ucfirst(str_replace('_', ' ', $key)) . ' is longer than ' . $max . ' characters'];
            }
        }

        $companyId = null;
        if ($kind === 'person' && ($cells['company'] ?? '') !== '') {
            $companyId = $this->companyNamed($tenantId, $cells['company']);
        }

        $existing = null;
        $key = null;
        foreach (['email', 'tax_number', 'mobile'] as $match) {
            if (isset($fields[$match])) {
                $key ??= $match . ':' . mb_strtolower($fields[$match]);
                $existing ??= $this->contacts->findBy($tenantId, $match, $fields[$match]);
            }
        }
        $byName = $kind === 'company' || $key === null;
        if ($byName) {
            $key ??= 'name:' . mb_strtolower($name);
            $existing ??= $this->contacts->findBy($tenantId, 'name', $name);
        }

        $data = ['fields' => $fields, 'kind' => $kind, 'is_customer' => $customer, 'is_supplier' => $supplier, 'company_id' => $companyId];
        $met = [];
        if ($existing === null) {
            $archivedContacts = $memory['archived_contacts'] ??= new ArchivedContacts($this->db, $this->contacts, $tenantId, $file->key());
            $number = is_string($options['external_id'] ?? null) ? $options['external_id'] : null;
            $archived = $archivedContacts instanceof ArchivedContacts ? $archivedContacts->find($fields, $byName, $number) : null;
            if ($archived !== null) {
                $met['archived'] = $archived;
                if ($archived['result'] === ArchivedContacts::BY_UNDO && ($options['bring_back'] ?? true)) {
                    $existing = $archived['contact'];
                    $met['bring_back'] = true;
                }
            }
        }
        if ($existing === null) {
            return ['action' => 'create', 'name' => $name, 'data' => $data, 'key' => $key] + $met;
        }

        $changes = [];
        foreach ($fields as $field => $value) {
            if (trim((string) ($existing[$field] ?? '')) === '' && $value !== '') {
                $changes[] = $field;
            }
        }
        if ($customer && !DbBool::of($existing['is_customer'])) {
            $changes[] = 'is_customer';
        }
        if ($supplier && !DbBool::of($existing['is_supplier'])) {
            $changes[] = 'is_supplier';
        }
        if ($companyId !== null && $existing['company_id'] === null && (int) $existing['id'] !== $companyId) {
            $changes[] = 'company_id';
        }

        return ['action' => 'update', 'name' => $name, 'entity_id' => (int) $existing['id'], 'data' => $data, 'changes' => $changes, 'key' => $key] + $met;
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->contacts->find($tenantId, $id) !== null;
    }

    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array
    {
        /** @var array{fields: array<string, string>, kind: string, is_customer: bool, is_supplier: bool, company_id: ?int} $data */
        $data = $row['data'];
        if ($row['action'] === 'create') {
            $id = $this->contacts->insert($tenantId, $data['fields'] + [
                'kind' => $data['kind'],
                'is_customer' => $data['is_customer'],
                'is_supplier' => $data['is_supplier'],
                'company_id' => $data['company_id'],
            ], $actor);

            return ['entity_id' => $id, 'before' => null];
        }

        $id = (int) $row['entity_id'];
        $existing = $this->contacts->find($tenantId, $id) ?? throw SourceImportRejectedException::notFound('Contact');
        if ($row['bring_back'] ?? false) {
            $this->contacts->setArchived($tenantId, $id, false);
        }
        $changes = [];
        foreach ($data['fields'] as $field => $value) {
            if (trim((string) ($existing[$field] ?? '')) === '' && $value !== '') {
                $changes[$field] = $value;
            }
        }
        foreach (['is_customer', 'is_supplier'] as $flag) {
            if ($data[$flag] && !DbBool::of($existing[$flag])) {
                $changes[$flag] = true;
            }
        }
        if ($data['company_id'] !== null && $existing['company_id'] === null && $data['company_id'] !== $id) {
            $changes['company_id'] = $data['company_id'];
        }
        $before = [];
        foreach (array_keys($changes) as $field) {
            $before[$field] = in_array($field, ['is_customer', 'is_supplier'], true) ? DbBool::of($existing[$field]) : $existing[$field];
        }
        if ($changes !== []) {
            $this->contacts->update($tenantId, $id, $changes);
        }

        return ['entity_id' => $id, 'before' => $before, 'written' => $this->saved($tenantId, $id, array_keys($changes))];
    }

    /**
     * What the contact holds now, for telling later whether somebody changed it since.
     *
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function saved(int $tenantId, int $id, array $fields): array
    {
        return ImportUndo::contactValues($this->contacts->find($tenantId, $id) ?? [], $fields);
    }

    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void
    {
        $contact = $this->contacts->find($tenantId, $entityId);
        if ($contact === null) {
            return;
        }
        if ($action !== 'created') {
            if ($before !== null && $before !== []) {
                $was = ImportUndo::contactValues($before, [...self::FIELDS, 'is_customer', 'is_supplier', 'company_id']);
                $now = ImportUndo::contactValues($contact, array_keys($was));
                $this->contacts->update($tenantId, $entityId, $undo->restorable((string) $contact['name'], $was, $written, $now, $undo->contactSavedSince($contact)));
            }
            if ($action === ImportJobRepository::RESTORED) {
                $undo->archiveAgain($this->contacts, $contact);
            }

            return;
        }
        foreach ([
            'acc_invoices' => 'is on an invoice',
            'acc_lines' => 'is in the books',
            'loy_accounts' => 'collects stamps or points',
        ] as $table => $where) {
            if ($this->mentions($tenantId, $table, $entityId)) {
                throw new SourceImportRejectedException(
                    'A contact this import made ' . $where . ' now, so the import can no longer be undone. Archive the contacts you don’t need instead.',
                    409,
                    ['code' => 'contact_in_use', 'contact_id' => $entityId],
                );
            }
        }
        $undo->removeContact($this->contacts, $contact);
    }

    private function companyNamed(int $tenantId, string $name): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM contacts WHERE tenant_id = :tenant_id AND archived_at IS NULL AND kind = 'company' AND LOWER(name) = LOWER(:name) ORDER BY id LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':name' => trim($name)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function mentions(int $tenantId, string $table, int $contactId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM ' . $table . ' WHERE tenant_id = :tenant_id AND contact_id = :id LIMIT 1');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $contactId]);

        return $stmt->fetchColumn() !== false;
    }
}
