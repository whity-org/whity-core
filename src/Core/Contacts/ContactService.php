<?php

declare(strict_types=1);

namespace Whity\Core\Contacts;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\CustomFields\CustomFieldService;
use Whity\Core\Db\DbBool;

/**
 * Customers and suppliers (WHIT-953, design 3.3 A8): validation, tags, the
 * link to a person's profile, and the shape the API answers with.
 *
 * A contact is a customer, a supplier or both; it needs a name and at least
 * one of the two. When it has no `profile_id` and its email is the verified
 * email of someone in the workspace, it is linked to that person, so the
 * contact page can show their messages and bookings (which keep their own
 * `customer_profile_id`; nothing is moved).
 *
 * The linked person sees that customer's quotes, orders and bills in the
 * customer area: {@see ContactLinks} says who may be linked, and the audit log
 * says who did it.
 *
 * The workspace's own fields (WHIT-954) come back under `fields` and are
 * written from `fields` in the same call, in one transaction with the rest.
 */
final class ContactService
{
    public const MAX_TAGS = 20;

    public const RECORD_TYPE = 'contact';

    public function __construct(
        private readonly ContactRepository $contacts,
        private readonly ContactTags $tags,
        private readonly ?CustomFieldService $customFields = null,
        private readonly ?ContactEvents $events = null,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @param (callable(string): bool)|null $hasPermission the caller's permissions, for fields that need their own
     * @return array<string, mixed> the new contact, API shape
     */
    public function create(int $tenantId, array $input, ?int $actor, ?callable $hasPermission = null): array
    {
        $fields = $this->validate($tenantId, $input, null);
        if (!array_key_exists('name', $fields) || $fields['name'] === '') {
            throw new ContactRejectedException('A contact needs a name', 422, ['field' => 'name', 'code' => 'contact_no_name']);
        }
        $fields += ['is_customer' => true, 'is_supplier' => false];
        if (!$fields['is_customer'] && !$fields['is_supplier']) {
            throw new ContactRejectedException('A contact is a customer, a supplier, or both', 422, ['field' => 'is_customer', 'code' => 'contact_no_kind']);
        }
        if (($fields['profile_id'] ?? null) !== null && $fields['profile_id'] === $actor && !ContactLinks::mayReadAll($hasPermission)) {
            throw ContactLinks::refusal('You can’t link a contact to yourself.', $hasPermission, 'profile_id');
        }
        if (($fields['profile_id'] ?? null) === null) {
            $fields['profile_id'] = $this->contacts->memberProfileByEmail($tenantId, (string) ($fields['email'] ?? ''));
        }
        $id = $this->contacts->transaction(function () use ($tenantId, $fields, $actor, $input, $hasPermission): int {
            $id = $this->contacts->insert($tenantId, $fields, $actor);
            if (isset($input['tags'])) {
                $this->tags->replace($tenantId, $id, self::tagNames($input['tags']));
            }
            $this->customFields?->write($tenantId, self::RECORD_TYPE, $id, $input['fields'] ?? [], $hasPermission ?? static fn (): bool => false, true);

            return $id;
        });
        $this->events?->created($tenantId, $id, $actor);
        if ($fields['profile_id'] !== null) {
            $this->audit?->record('contact.linked', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $actor,
                'target_type' => 'contact',
                'target_id' => $id,
                'metadata' => ['profile_id' => $fields['profile_id'], 'previous_profile_id' => null],
            ]);
        }

        return $this->show($tenantId, $id);
    }

    /**
     * @param array<string, mixed> $input
     * @param (callable(string): bool)|null $hasPermission the caller's permissions, for fields that need their own
     * @return array<string, mixed> the contact, API shape
     */
    public function update(int $tenantId, int $id, array $input, ?callable $hasPermission = null, ?int $actor = null): array
    {
        $row = $this->contacts->find($tenantId, $id) ?? throw ContactRejectedException::notFound('Contact');
        $fields = $this->validate($tenantId, $input, $row);
        if (array_key_exists('name', $fields) && $fields['name'] === '') {
            throw new ContactRejectedException('A contact needs a name', 422, ['field' => 'name', 'code' => 'contact_no_name']);
        }
        $was = $row['profile_id'] === null ? null : (int) $row['profile_id'];
        $mayReadAll = ContactLinks::mayReadAll($hasPermission);
        $asked = array_key_exists('profile_id', $fields) ? $fields['profile_id'] : $was;
        if ($asked !== $was && $asked !== null && !$mayReadAll) {
            if ($asked === $actor) {
                throw ContactLinks::refusal('You can’t link a contact to yourself.', $hasPermission, 'profile_id');
            }
            if ($this->contacts->hasPapers($tenantId, $id)) {
                throw ContactLinks::refusal('This contact already has quotes, orders, proposals or bills, and the link opens them.', $hasPermission, 'profile_id');
            }
        }
        $confirms = ($input['link_confirmed'] ?? false) === true;
        // A waiting address is confirmed by somebody else, whoever typed it.
        if ($row['link_waits_since'] !== null && $actor !== null && ($confirms || ($asked === $actor && $asked !== $was))
            && ($asked === $actor || $this->contacts->profileHasEmail($actor, (string) ($fields['email'] ?? $row['email'])))) {
            throw new ContactRejectedException('This address is your own, so a colleague has to confirm it.', 422, ['field' => $confirms ? 'link_confirmed' : 'profile_id', 'code' => 'contact_own_address']);
        }
        if ($confirms) {
            if (!$mayReadAll) {
                throw ContactLinks::refusal('This contact already has quotes, orders, proposals or bills, and the address opens them.', $hasPermission, 'link_confirmed');
            }
            $fields['link_confirmed'] = true;
        }
        $customer = DbBool::of($fields['is_customer'] ?? $row['is_customer']);
        $supplier = DbBool::of($fields['is_supplier'] ?? $row['is_supplier']);
        if (!$customer && !$supplier) {
            throw new ContactRejectedException('A contact is a customer, a supplier, or both', 422, ['field' => 'is_customer', 'code' => 'contact_no_kind']);
        }
        $this->contacts->transaction(function () use ($tenantId, $id, $fields, $input, $hasPermission, $mayReadAll): int {
            $this->contacts->update($tenantId, $id, $fields, $mayReadAll);
            if (isset($input['tags'])) {
                $this->tags->replace($tenantId, $id, self::tagNames($input['tags']));
            }
            if (array_key_exists('fields', $input)) {
                $this->customFields?->write($tenantId, self::RECORD_TYPE, $id, $input['fields'], $hasPermission ?? static fn (): bool => false, false);
            }

            return $id;
        });
        $this->events?->updated($tenantId, $id, $actor);
        $linked = $this->contacts->find($tenantId, $id)['profile_id'] ?? null;
        $linked = $linked === null ? null : (int) $linked;
        if (isset($fields['link_confirmed']) && $row['link_waits_since'] !== null) {
            $this->audit?->record('contact.address_confirmed', [
                'tenant_id' => $tenantId, 'actor_user_id' => $actor, 'target_type' => 'contact', 'target_id' => $id,
            ]);
        }
        if ($linked !== $was) {
            $this->audit?->record($linked === null ? 'contact.unlinked' : 'contact.linked', [
                'tenant_id' => $tenantId,
                'actor_user_id' => $actor,
                'target_type' => 'contact',
                'target_id' => $id,
                'metadata' => ['profile_id' => $linked, 'previous_profile_id' => $was],
            ]);
        }

        return $this->show($tenantId, $id);
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $id): array
    {
        $row = $this->contacts->find($tenantId, $id) ?? throw ContactRejectedException::notFound('Contact');
        $tags = $this->contacts->tagsFor($tenantId, [$id]);
        $api = self::toApi($row, $tags[$id] ?? []);
        $profileId = $row['profile_id'] === null ? null : (int) $row['profile_id'];
        $api['profile'] = $profileId === null ? null : ['id' => $profileId, 'display_name' => $this->contacts->profileName($profileId) ?? ''];
        $api['company_name'] = $api['company_id'] === null ? null : ($this->contacts->namesFor($tenantId, [$api['company_id']])[$api['company_id']] ?? null);
        $api['owner'] = $api['owner_profile_id'] === null ? null : ['id' => $api['owner_profile_id'], 'display_name' => $this->contacts->profileName($api['owner_profile_id']) ?? ''];
        $api['people'] = $api['kind'] === 'company' ? $this->contacts->peopleAt($tenantId, $id) : [];

        $api['fields'] = $this->customFields?->values($tenantId, self::RECORD_TYPE, [$id])[$id] ?? (object) [];

        return $api;
    }

    /**
     * `$fieldFilters` are field key => value, from `field[<key>]=value` in the query string.
     *
     * @param array{kind?: ?string, company_id?: ?int, tag_id?: ?int, q?: ?string, archived?: bool, ids?: ?list<int>, extra?: list<array{0: string, 1: array<string, mixed>}>} $filter
     * @param array<string, string> $fieldFilters
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, array $filter, int $limit, int $offset, array $fieldFilters = []): array
    {
        if ($fieldFilters !== []) {
            if ($this->customFields === null) {
                throw new ContactRejectedException('Filtering on fields is not available here', 422);
            }
            $filter['extra'] = $this->customFields->filters($tenantId, self::RECORD_TYPE, 'c', $fieldFilters);
        }
        $rows = $this->contacts->list($tenantId, $filter, $limit, $offset);
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $tags = $this->contacts->tagsFor($tenantId, $ids);
        $values = $this->customFields?->values($tenantId, self::RECORD_TYPE, $ids) ?? [];
        $companies = $this->contacts->namesFor($tenantId, array_map(static fn (array $r): int => (int) ($r['company_id'] ?? 0), $rows));
        $data = [];
        foreach ($rows as $row) {
            $api = self::toApi($row, $tags[(int) $row['id']] ?? []);
            $api['company_name'] = $api['company_id'] === null ? null : ($companies[$api['company_id']] ?? null);
            $api['fields'] = $values[(int) $row['id']] ?? (object) [];
            $data[] = $api;
        }

        return ['data' => $data, 'total' => $this->contacts->count($tenantId, $filter)];
    }

    /** @return array<string, mixed> */
    public function archive(int $tenantId, int $id, bool $archived, ?int $actor = null): array
    {
        if (!$this->contacts->setArchived($tenantId, $id, $archived)) {
            throw ContactRejectedException::notFound('Contact');
        }
        $this->events?->updated($tenantId, $id, $actor);

        return $this->show($tenantId, $id);
    }

    /**
     * Checks and tidies what a caller sent. Only the keys present are returned.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    public function validate(int $tenantId, array $input, ?array $current, ?string $countryCode = null): array
    {
        $fields = [];
        foreach (ContactRepository::TEXT_FIELDS as $field => $max) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            if ($value === null) {
                $value = '';
            }
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new ContactRejectedException($field . ' must be text', 422, ['field' => $field]);
            }
            $value = trim((string) $value);
            if (mb_strlen($value) > $max) {
                throw new ContactRejectedException($field . ' is too long; the limit is ' . $max . ' characters', 422, ['field' => $field, 'code' => 'contact_long', 'max' => $max]);
            }
            $fields[$field] = $value;
        }
        if (isset($fields['email']) && $fields['email'] !== '' && filter_var($fields['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new ContactRejectedException('That email address doesn\'t look right', 422, ['field' => 'email', 'code' => 'contact_email_wrong']);
        }
        foreach (['mobile', 'phone'] as $field) {
            if (!isset($fields[$field])) {
                continue;
            }
            $tidy = PhoneNumber::tidy($fields[$field], $countryCode);
            if ($tidy === null) {
                throw new ContactRejectedException('That ' . $field . ' number doesn\'t look right', 422, ['field' => $field, 'code' => 'contact_number_wrong']);
            }
            $fields[$field] = $tidy['value'];
        }
        foreach (['is_customer', 'is_supplier'] as $flag) {
            if (array_key_exists($flag, $input)) {
                if (!is_bool($input[$flag])) {
                    throw new ContactRejectedException($flag . ' must be true or false', 422, ['field' => $flag]);
                }
                $fields[$flag] = $input[$flag];
            }
        }
        if (array_key_exists('profile_id', $input)) {
            $profileId = $input['profile_id'];
            if ($profileId === null) {
                $fields['profile_id'] = null;
            } elseif (!is_int($profileId) || $profileId <= 0 || !$this->contacts->isMemberProfile($tenantId, $profileId)) {
                throw new ContactRejectedException('That person is not in this workspace', 422, ['field' => 'profile_id', 'code' => 'contact_person_gone']);
            } else {
                $fields['profile_id'] = $profileId;
            }
        }
        // Companies inside contacts (WHIT-1451, design section 42 §4.3, CR.6).
        // `customer` and `supplier` are the list filter's words for is_customer
        // and is_supplier; a body carrying them was always accepted and the
        // word ignored, so it still is.
        if (array_key_exists('kind', $input) && !in_array($input['kind'], ['customer', 'supplier'], true)) {
            if (!in_array($input['kind'], ContactRepository::KINDS, true)) {
                throw new ContactRejectedException('kind is person or company', 422, ['field' => 'kind']);
            }
            $fields['kind'] = $input['kind'];
            if ($current !== null && $current['kind'] === 'company' && $input['kind'] === 'person') {
                $people = $this->contacts->countPeopleAt($tenantId, (int) $current['id']);
                if ($people > 0) {
                    throw new ContactRejectedException("{$people} people work at this company. Move them first.", 409, ['field' => 'kind', 'code' => 'contact_has_people', 'people' => $people]);
                }
            }
        }
        if (array_key_exists('company_id', $input)) {
            $companyId = $input['company_id'];
            if ($companyId === null) {
                $fields['company_id'] = null;
            } else {
                $company = is_int($companyId) && $companyId > 0 ? $this->contacts->find($tenantId, $companyId) : null;
                if ($company === null || $company['kind'] !== 'company' || ($current !== null && (int) $current['id'] === $companyId)) {
                    throw new ContactRejectedException('Choose a company in this workspace', 422, ['field' => 'company_id', 'code' => 'contact_company_gone']);
                }
                $fields['company_id'] = $companyId;
            }
        }
        if (array_key_exists('owner_profile_id', $input)) {
            $owner = $input['owner_profile_id'];
            if ($owner === null) {
                $fields['owner_profile_id'] = null;
            } elseif (!is_int($owner) || $owner <= 0 || !$this->contacts->isMemberProfile($tenantId, $owner)) {
                throw new ContactRejectedException('That person is not in this workspace', 422, ['field' => 'owner_profile_id', 'code' => 'contact_person_gone']);
            } else {
                $fields['owner_profile_id'] = $owner;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    public static function tagNames(mixed $tags): array
    {
        if (!is_array($tags) || !array_is_list($tags)) {
            throw new ContactRejectedException('tags must be a list of names', 422, ['field' => 'tags']);
        }
        if (count($tags) > self::MAX_TAGS) {
            throw new ContactRejectedException('A contact can have at most ' . self::MAX_TAGS . ' tags', 422, ['field' => 'tags', 'code' => 'contact_tags_many', 'max' => self::MAX_TAGS]);
        }
        $names = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                throw new ContactRejectedException('tags must be a list of names', 422, ['field' => 'tags']);
            }
            $clean = ContactTags::clean($tag);
            $names[mb_strtolower($clean)] ??= $clean;
        }

        return array_values($names);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{id: int, name: string}> $tags
     * @return array<string, mixed>
     */
    public static function toApi(array $row, array $tags): array
    {
        $api = ['id' => (int) $row['id']];
        foreach (array_keys(ContactRepository::TEXT_FIELDS) as $field) {
            $api[$field] = (string) $row[$field];
        }
        $api['is_customer'] = DbBool::of($row['is_customer']);
        $api['is_supplier'] = DbBool::of($row['is_supplier']);
        $api['profile_id'] = $row['profile_id'] === null ? null : (int) $row['profile_id'];
        $api['kind'] = (string) ($row['kind'] ?? 'person');
        $api['company_id'] = ($row['company_id'] ?? null) === null ? null : (int) $row['company_id'];
        $api['owner_profile_id'] = ($row['owner_profile_id'] ?? null) === null ? null : (int) $row['owner_profile_id'];
        $api['link_waits'] = ($row['link_waits_since'] ?? null) !== null;
        $api['tags'] = $tags;
        $api['archived'] = $row['archived_at'] !== null;
        $api['created_at'] = (string) $row['created_at'];
        $api['updated_at'] = (string) $row['updated_at'];

        return $api;
    }

}
