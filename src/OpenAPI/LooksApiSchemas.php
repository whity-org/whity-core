<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * API documentation for comparing two looks (WHIT-1819, design section 55).
 * Kept apart from CoreApiSchemas and merged into it. None of it is offered to
 * agents: a person decides how the product looks.
 */
final class LooksApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const DAY = ['type' => 'string', 'format' => 'date'];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $comparison = self::data(SchemaBuilder::ref('LookComparison'));
        $ended = [404 => self::error('No such comparison'), 409 => self::error('Not possible in the state it is in')];
        $refused = [422 => self::error('Values that need fixing: `fields` says which')];

        return [
            self::route('POST', '/api/me/look', null, [
                'summary' => 'Try the other look, or go back to your first',
                'description' => 'Only while the operator compares looks and you take part. `GET /api/v1/branding` answers `look` then.',
                'request' => 'LookChangeRequest',
                'responses' => [200 => self::json('Your look', self::data(SchemaBuilder::ref('Look'))), 404 => self::error('There is no other look to try')] + $refused,
            ]),
            self::route('GET', '/api/look-comparisons', 'settings:manage', [
                'summary' => 'List the comparisons of looks',
                'description' => 'Newest first. From the system workspace only.',
                'responses' => [200 => self::json('The comparisons', self::data(self::list(SchemaBuilder::ref('LookComparison'))))],
            ]),
            self::route('POST', '/api/look-comparisons', 'settings:manage', [
                'summary' => 'Start comparing looks',
                'description' => 'One at a time. From the first day each person of staff is given one look, spread evenly in each workspace, and keeps it. A workspace with a brand or look of its own never takes part. The installation needs a skin: its name and logos stay for everybody.',
                'request' => 'LookComparisonRequest',
                'responses' => [201 => self::json('The comparison', $comparison), 409 => self::error('One is running already, the installation has no skin, or nobody would take part')] + $refused,
            ]),
            self::route('POST', '/api/look-comparisons/preview', 'settings:manage', [
                'summary' => 'See who would take part',
                'description' => 'Before the start: how many workspaces and people, and which workspaces are left out and why. Changes nothing.',
                'request' => 'LookPreviewRequest',
                'responses' => [200 => self::json('Who would take part', self::data(SchemaBuilder::ref('LookPreview')))] + $refused,
            ]),
            self::route('POST', '/api/look-comparisons/{id:\d+}/stop', 'settings:manage', [
                'summary' => 'Stop a comparison now',
                'description' => 'Everybody has the installation\'s look again from their next page.',
                'responses' => [200 => self::json('The comparison', $comparison)] + $ended,
            ]),
            self::route('POST', '/api/look-comparisons/{id:\d+}/choose', 'settings:manage', [
                'summary' => 'Make one of the looks the normal one',
                'description' => 'It becomes the installation\'s skin and the comparison ends.',
                'request' => 'LookChoiceRequest',
                'responses' => [200 => self::json('The comparison', $comparison)] + $ended + $refused,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $look = self::object(['skin' => self::STR + ['description' => 'The skin\'s id.'], 'share' => self::INT + ['minimum' => 1, 'maximum' => 99, 'description' => 'Of every 100 people.']]);
        $tenants = self::list(self::INT) + ['nullable' => true, 'description' => 'The workspaces that take part; null for every one.'];

        return [
            'Look' => self::object([
                'shown' => self::STR + ['description' => 'The skin the person sees now.'],
                'given' => self::STR + ['description' => 'The skin they were given first.'],
                'looks' => self::list(self::STR) + ['description' => 'The skins compared.'],
            ]),
            'LookChangeRequest' => self::object(['to' => self::STR + ['enum' => ['other', 'first']]]),
            'LookComparison' => self::object([
                'id' => self::INT,
                'status' => self::STR + ['enum' => ['running', 'stopped', 'chosen']],
                'looks' => self::list(self::object(['skin' => self::STR, 'share' => self::INT, 'name' => ['type' => 'object', 'additionalProperties' => self::STR]])),
                'tenant_ids' => $tenants,
                'starts_on' => self::DAY,
                'ends_on' => self::DAY + ['description' => 'The last day somebody new is given a look. After it everybody keeps theirs until the comparison is stopped or a look is chosen.'],
                'chosen_skin' => self::STR + ['nullable' => true],
                'created_at' => self::STR,
                'closed_at' => self::STR + ['nullable' => true],
            ]),
            'LookComparisonRequest' => self::object([
                'looks' => self::list($look) + ['description' => 'Two to four, whose shares add up to 100.'],
                'tenant_ids' => $tenants,
                'starts_on' => self::DAY + ['description' => 'Today when left out.'],
                'ends_on' => self::DAY,
            ], ['looks', 'ends_on']),
            'LookPreviewRequest' => self::object(['tenant_ids' => $tenants], []),
            'LookPreview' => self::object([
                'workspaces' => self::INT + ['description' => 'Workspaces that take part.'],
                'people' => self::INT + ['description' => 'People who work in them. Somebody in two counts once.'],
                'left_out' => self::list(self::object([
                    'id' => self::INT,
                    'name' => self::STR,
                    'own' => self::list(self::STR + ['enum' => ['name', 'logo', 'look', 'theme', 'colour']]) + ['description' => 'What the workspace set itself. Empty when nobody works in it.'],
                    'people' => self::INT,
                ])),
            ]),
            'LookChoiceRequest' => self::object(['skin' => self::STR]),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, ?string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['looks'], 'mcp' => ['expose' => false]] + $schema];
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

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function data(array $item): array
    {
        return self::object(['data' => $item]);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function list(array $item): array
    {
        return ['type' => 'array', 'items' => $item];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string>|null $required every one when left out
     * @return array<string, mixed>
     */
    private static function object(array $properties, ?array $required = null): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required ?? array_keys($properties)];
    }
}
