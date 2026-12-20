<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for KPIs (WHIT-1511, design section 48). Kept
 * apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: reads and making a KPI are tools in the `core.goals` toolset. An agent
 * never types a value, changes a target or shows a number to everyone, so
 * those writes are `agentPolicy` refuse.
 */
final class GoalsApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['goals'];
        $refuse = ['agentPolicy' => 'refuse'];
        $kpi = self::data(SchemaBuilder::ref('KpiRecord'));
        $notFound = [404 => self::error('No such KPI, or a branch\'s you don\'t reach')];
        $invalid = [422 => self::error('A value that doesn\'t look right; `field` says which')];
        $archived = [409 => self::error('Not possible for this KPI: it is archived, or its number comes from elsewhere')];

        return [
            self::route('GET', '/api/kpis', 'goals:read', [
                'summary' => 'List KPIs',
                'description' => 'The workspace\'s KPIs with the last number, the target and the verdict. Without the permission of the data behind a KPI, its amounts are null and `number_visible` is false.',
                'tags' => $tags,
                'parameters' => [['name' => 'archived', 'in' => 'query', 'required' => false, 'description' => '`true` for the archived ones.', 'schema' => ['type' => 'string']]],
                'responses' => [200 => self::json('The KPIs, by name', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('Kpi')],
                    'can' => self::object(['create' => self::bool()], ['create']),
                ], ['data', 'can']))] + self::auth(),
            ]),
            self::route('POST', '/api/kpis', 'goals:manage', [
                'summary' => 'Add a KPI',
                'description' => 'A number to watch, counted by Whity (`metric`), typed by its owner, or sent by another system. A counted one has its first numbers at once. Where its number comes from, its unit, currency and period can\'t be changed later.',
                'tags' => $tags,
                'request' => 'KpiRequest',
                'responses' => [201 => self::json('The KPI', $kpi), 409 => self::error('The workspace has as many KPIs as it can')] + $invalid + self::auth(),
            ]),
            self::route('GET', '/api/kpis/choices', 'goals:manage', [
                'summary' => 'List what a KPI can be made of',
                'description' => 'The numbers Whity and the installed apps can count that you may see, who can own a KPI, the branches you reach and the workspace\'s currency.',
                'tags' => $tags,
                'responses' => [200 => self::json('The choices', self::data(SchemaBuilder::ref('KpiChoices')))] + self::auth(),
            ]),
            self::route('GET', '/api/kpis/{id:\d+}', 'goals:read', [
                'summary' => 'Show a KPI',
                'tags' => $tags,
                'responses' => [200 => self::json('The KPI with all its targets', $kpi)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/kpis/{id:\d+}', 'goals:manage', [
                'summary' => 'Change or archive a KPI',
                'description' => 'Its name, description, owner, who sees its number, and whether it is archived. Only a person who can see the number may show it to everyone, and the audit log keeps that.',
                'tags' => $tags,
                'mcp' => $refuse,
                'request' => 'KpiUpdateRequest',
                'responses' => [200 => self::json('The KPI', $kpi)] + $invalid + $notFound + self::auth(),
            ]),
            self::route('PUT', '/api/kpis/{id:\d+}/targets', 'goals:manage', [
                'summary' => 'Set a KPI\'s targets',
                'description' => 'Replaces them with the list given, each a number to reach by a date.',
                'tags' => $tags,
                'mcp' => $refuse,
                'request' => 'KpiTargetsRequest',
                'responses' => [200 => self::json('The KPI', $kpi)] + $invalid + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/kpis/{id:\d+}/values', 'goals:read', [
                'summary' => 'List a KPI\'s numbers',
                'description' => 'Newest period first, with the numbers that were replaced later. Refused without the permission of the data behind the KPI.',
                'tags' => $tags,
                'responses' => [200 => self::json('The numbers', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('KpiHistoryValue')]], ['data']))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/kpis/{id:\d+}/values', 'kpis:enter', [
                'summary' => 'Type or send a KPI\'s number',
                'description' => 'For the period `date` is in. A typed KPI takes numbers from its owner and the people who manage KPIs; a sent one from an API key. A number already there is replaced and kept in the history.',
                'tags' => $tags,
                'mcp' => $refuse,
                'request' => 'KpiValueRequest',
                'responses' => [201 => self::json('The KPI', $kpi)] + $archived + $invalid + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/kpis/{id:\d+}/count', 'goals:read', [
                'summary' => 'Count a KPI now',
                'description' => 'For its owner and the people who manage KPIs. Whity counts it every night anyway. When it can\'t be counted, `count_failed` is true and the last number stays.',
                'tags' => $tags,
                'mcp' => $refuse,
                'responses' => [200 => self::json('The KPI', $kpi)] + $archived + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/kpis/calendars', 'goals:read', [
                'summary' => 'List period calendars',
                'description' => 'The workspace\'s own calendars, such as terms or fiscal years, each with its periods, earliest first. A KPI with the `period` cadence is counted for each period of one. `plugin` names the app that keeps a calendar in step with its own dates; only that app changes it.',
                'tags' => $tags,
                'responses' => [200 => self::json('The calendars', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('KpiPeriodCalendar')],
                    'can' => self::object(['manage' => self::bool()], ['manage']),
                ], ['data', 'can']))] + self::auth(),
            ]),
            self::route('POST', '/api/kpis/calendars', 'goals:manage', [
                'summary' => 'Add a period calendar',
                'description' => 'A name and its periods, each with a first and last day. Periods never overlap.',
                'tags' => $tags,
                'mcp' => $refuse,
                'request' => 'KpiPeriodCalendarRequest',
                'responses' => [201 => self::json('The calendar', self::data(SchemaBuilder::ref('KpiPeriodCalendar'))), 409 => self::error('The workspace has as many calendars as it can')] + $invalid + self::auth(),
            ]),
            self::route('PUT', '/api/kpis/calendars/{id:\d+}', 'goals:manage', [
                'summary' => 'Change a period calendar',
                'description' => 'Renames it and replaces its periods with the list given: a period sent with its `id` keeps it, one left out is removed. Numbers already counted keep their days.',
                'tags' => $tags,
                'mcp' => $refuse,
                'request' => 'KpiPeriodCalendarRequest',
                'responses' => [200 => self::json('The calendar', self::data(SchemaBuilder::ref('KpiPeriodCalendar'))), 404 => self::error('No such calendar'), 409 => self::error('An app keeps this calendar')] + $invalid + self::auth(),
            ]),
            self::route('DELETE', '/api/kpis/calendars/{id:\d+}', 'goals:manage', [
                'summary' => 'Remove a period calendar',
                'description' => 'Refused while a KPI is counted by it, archived ones included, or when an app keeps it.',
                'tags' => $tags,
                'mcp' => $refuse,
                'responses' => [200 => self::json('Removed', self::data(self::object(['deleted' => self::bool()], ['deleted']))), 404 => self::error('No such calendar'), 409 => self::error('A KPI is counted by it, or an app keeps it')] + self::auth(),
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $names = self::object(['en' => self::str(), 'ar' => self::str()], []);
        $name = ['description' => 'Text, or {"en": …, "ar": …}. Text alone is English.', 'oneOf' => [self::str(), $names]];
        $unit = ['type' => 'string', 'enum' => ['number', 'percent', 'money']];
        $direction = ['type' => 'string', 'enum' => ['up', 'down'], 'description' => 'Whether more (`up`) or less (`down`) is better.'];
        $cadence = ['type' => 'string', 'enum' => ['week', 'month', 'quarter', 'period']];
        $unitRef = ['nullable' => true, 'type' => 'object', 'properties' => ['id' => self::int(true), 'name' => self::str(true)], 'required' => ['id', 'name']];
        $period = self::object([
            'id' => self::int(),
            'key' => self::str(true) + ['description' => 'The app\'s own name for it; null for one made in the settings.'],
            'name' => self::str(),
            'names' => $names,
            'starts_on' => self::date(),
            'ends_on' => self::date(),
        ], ['id', 'key', 'name', 'names', 'starts_on', 'ends_on']);
        $source = ['type' => 'string', 'enum' => ['counted', 'typed', 'sent']];
        $amount = self::str(true) + ['description' => 'A decimal number as text, such as "312.000" or "25.5"; null when you may not see it.'];
        $value = self::nullableRef('KpiValue');
        $targetRequest = ['type' => 'array', 'maxItems' => 24, 'items' => self::object(['by_date' => self::date(), 'value' => self::number()], ['by_date', 'value'])];

        $kpi = [
            'id' => self::int(),
            'name' => self::str(),
            'names' => $names,
            'description' => self::str(),
            'source' => $source,
            'metric' => ['nullable' => true, 'type' => 'object', 'description' => 'What Whity counts; `available` is false when its app is off.', 'properties' => [
                'key' => self::str(), 'label' => ['nullable' => true] + $names, 'available' => self::bool(),
            ], 'required' => ['key', 'available']],
            'unit' => $unit,
            'currency' => self::str(true),
            'direction' => $direction,
            'cadence' => $cadence,
            'period_calendar' => ['nullable' => true, 'type' => 'object', 'description' => 'For the `period` cadence: the calendar whose periods it is counted for.', 'properties' => ['id' => self::int(true), 'name' => self::str(true), 'names' => $names], 'required' => ['id', 'name', 'names']],
            'branch' => ['description' => 'The branch or team it is about; its id is null once the branch was deleted.'] + $unitRef,
            'ou' => ['description' => 'The unit it is about, counted with every unit beneath it; its id is null once the unit was deleted.'] + $unitRef,
            'owner' => ['nullable' => true, 'type' => 'object', 'properties' => ['profile_id' => self::int(), 'name' => self::str()], 'required' => ['profile_id', 'name']],
            'shown_to_all' => self::bool(),
            'archived' => self::bool(),
            'number_visible' => self::bool(),
            'count_failed' => self::bool() + ['description' => 'The last count didn\'t work, so the numbers are from the one before.'],
            'latest' => $value,
            'last_complete' => $value,
            'target' => self::nullableRef('KpiTarget'),
            'verdict' => ['type' => 'string', 'enum' => ['no_target', 'not_counted', 'reached', 'not_yet', 'missed'], 'description' => 'The last complete period against its target. A running period is not judged.'],
            'trend' => ['type' => 'array', 'items' => SchemaBuilder::ref('KpiValue'), 'description' => 'The last 12 periods, oldest first; empty when you may not see the number.'],
            'can' => self::object(['edit' => self::bool(), 'edit_targets' => self::bool(), 'show_to_all' => self::bool(), 'enter' => self::bool(), 'count' => self::bool()], ['edit', 'edit_targets', 'show_to_all', 'enter', 'count']),
        ];
        $kpiRequired = array_keys($kpi);
        $valueFields = [
            'period_from' => self::date(),
            'period_to' => self::date(),
            'period_names' => ['nullable' => true, 'description' => 'For the `period` cadence: the calendar period\'s name, such as 2026/27 Term 1.'] + $names,
            'running' => self::bool() + ['description' => 'The period isn\'t over, or wasn\'t when this was counted.'],
            'value' => $amount,
            'source' => $source,
            'by' => ['nullable' => true, 'type' => 'object', 'properties' => ['profile_id' => self::int(), 'name' => self::str()], 'required' => ['profile_id', 'name']],
            'at' => self::str(true) + ['description' => 'When it was counted, typed or sent, UTC.'],
            'other_currencies' => ['type' => 'array', 'items' => self::str(), 'description' => 'Currencies with amounts this number leaves out.'],
        ];

        return [
            'Kpi' => self::object($kpi, $kpiRequired),
            'KpiRecord' => self::object($kpi + ['targets' => ['type' => 'array', 'items' => SchemaBuilder::ref('KpiTarget')]], [...$kpiRequired, 'targets']),
            'KpiValue' => self::object($valueFields, array_keys($valueFields)),
            'KpiHistoryValue' => self::object([
                'id' => self::int(),
                'replaces_id' => self::int(true),
                'replaced_at' => self::str(true) + ['description' => 'Set when a later number took its place.'],
                'note' => self::str(),
            ] + $valueFields, ['id', 'replaces_id', 'replaced_at', 'note', ...array_keys($valueFields)]),
            'KpiTarget' => self::object(['by_date' => self::date(), 'value' => $amount], ['by_date', 'value']),
            'KpiChoices' => self::object([
                'metrics' => ['type' => 'array', 'items' => self::object([
                    'key' => self::str(), 'label' => $names, 'description' => $names, 'unit' => $unit, 'direction' => $direction,
                    'cadences' => ['type' => 'array', 'items' => $cadence], 'by_branch' => self::bool(),
                    'by_ou' => self::bool() + ['description' => 'It can be counted for a unit and every unit beneath it.'], 'counts_past' => self::bool(),
                ], ['key', 'label', 'description', 'unit', 'direction', 'cadences', 'by_branch', 'by_ou', 'counts_past'])],
                'people' => ['type' => 'array', 'items' => self::object(['profile_id' => self::int(), 'name' => self::str()], ['profile_id', 'name'])],
                'branches' => ['type' => 'array', 'items' => self::object(['id' => self::int(), 'name' => self::str()], ['id', 'name'])],
                'calendars' => ['type' => 'array', 'items' => self::object(['id' => self::int(), 'name' => self::str(), 'names' => $names], ['id', 'name', 'names'])],
                'currency' => self::str(),
            ], ['metrics', 'people', 'branches', 'calendars', 'currency']),
            'KpiPeriod' => $period,
            'KpiPeriodCalendar' => self::object([
                'id' => self::int(),
                'name' => self::str(),
                'names' => $names,
                'plugin' => self::str(true) + ['description' => 'The app that keeps it in step with its own dates; null for one made in the settings.'],
                'kpi_count' => self::int() + ['description' => 'KPIs counted by it, archived ones included.'],
                'periods' => ['type' => 'array', 'items' => SchemaBuilder::ref('KpiPeriod')],
            ], ['id', 'name', 'names', 'plugin', 'kpi_count', 'periods']),
            'KpiPeriodCalendarRequest' => self::object([
                'name' => $name,
                'periods' => ['type' => 'array', 'maxItems' => 500, 'description' => 'Every period, none overlapping another.', 'items' => self::object([
                    'id' => self::int(true) + ['description' => 'To keep a period already there.'],
                    'name' => $name,
                    'starts_on' => self::date() + ['description' => 'Its first day.'],
                    'ends_on' => self::date() + ['description' => 'Its last day, included.'],
                ], ['name', 'starts_on', 'ends_on'])],
            ], ['name']),
            'KpiRequest' => self::object([
                'name' => $name,
                'description' => self::str() + ['description' => 'A sentence on what the number shows.'],
                'source' => $source + ['description' => '`counted` by Whity, `typed` by its owner, or `sent` by another system with an API key.'],
                'metric' => self::str() + ['description' => 'For a counted KPI: a key from GET /api/kpis/choices.'],
                'unit' => $unit + ['description' => 'For a typed or sent KPI.'],
                'currency' => self::str() + ['description' => 'For money: three letters; the workspace\'s by default.'],
                'direction' => $direction,
                'cadence' => $cadence + ['description' => 'How often there is a number: every `week`, `month` or `quarter`, or each `period` of a calendar.'],
                'period_calendar_id' => self::int(true) + ['description' => 'For the `period` cadence: a calendar from GET /api/kpis/calendars.'],
                'branch_id' => self::int(true) + ['description' => 'The branch or team it is about; the whole workspace when null.'],
                'ou_id' => self::int(true) + ['description' => 'A unit it is about, counted with every unit beneath it. Not with `branch_id`.'],
                'owner_profile_id' => self::int(true) + ['description' => 'You, unless given.'],
                'shown_to_all' => self::bool() + ['description' => 'Show the number to everyone who sees KPIs. False by default for a counted KPI.'],
                'targets' => $targetRequest + ['description' => 'Numbers to reach, each by a date.'],
            ], ['name', 'source']),
            'KpiUpdateRequest' => self::object([
                'name' => $name,
                'description' => self::str() + ['description' => 'A sentence on what the number shows.'],
                'direction' => $direction,
                'owner_profile_id' => self::int(true) + ['description' => 'The person who owns it.'],
                'shown_to_all' => self::bool() + ['description' => 'Show the number to everyone who sees KPIs. Only a person who can see the number may turn it on.'],
                'archived' => self::bool() + ['description' => '`true` to archive it, `false` to bring it back.'],
            ], []),
            'KpiTargetsRequest' => self::object(['targets' => $targetRequest + ['description' => 'The whole list of numbers to reach, each by a date; it replaces the list there.']], ['targets']),
            'KpiValueRequest' => self::object([
                'date' => self::date() + ['description' => 'Any day of the period.'],
                'value' => self::number(),
                'note' => self::str() + ['description' => 'Why the number is what it is; kept in the history.'],
            ], ['date', 'value']),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => $schema];
    }

    /** @return array<string, mixed> */
    private static function nullableRef(string $component): array
    {
        return ['nullable' => true, 'allOf' => [SchemaBuilder::ref($component)]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function json(string $description, array $schema): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /** @return array<string, mixed> */
    private static function error(string $description): array
    {
        return self::json($description, SchemaBuilder::ref('Error'));
    }

    /** @return array<int, array<string, mixed>> */
    private static function auth(): array
    {
        return [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function data(array $item): array
    {
        return self::object(['data' => $item], ['data']);
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private static function number(): array
    {
        return ['description' => 'A number, or a decimal as text such as "312.500".', 'oneOf' => [['type' => 'number'], ['type' => 'string']]];
    }

    /** @return array<string, mixed> */
    private static function date(): array
    {
        return ['type' => 'string', 'format' => 'date'];
    }

    /** @return array<string, mixed> */
    private static function int(bool $nullable = false): array
    {
        return $nullable ? ['type' => 'integer', 'nullable' => true] : ['type' => 'integer'];
    }

    /** @return array<string, mixed> */
    private static function str(bool $nullable = false): array
    {
        return $nullable ? ['type' => 'string', 'nullable' => true] : ['type' => 'string'];
    }

    /** @return array<string, mixed> */
    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }
}
