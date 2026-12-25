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
            self::route('POST', '/api/me/look/events', null, [
                'summary' => 'Say a named job started or ended, or something broke',
                'description' => 'For the totals of a comparison of looks. A start answers a token, which its end sends back; outside a comparison the token is null and nothing is counted. Nothing says who it was or what they worked on.',
                'request' => 'LookEventRequest',
                'responses' => [200 => self::json('Counted, if there is something to count', self::data(self::object(['token' => self::STR + ['nullable' => true]])))] + $refused,
            ]),
            self::route('POST', '/api/me/look/answer', null, [
                'summary' => 'Answer the one question about the look',
                'description' => 'When `look.ask` is true. Without `ease` it means "Not now", and it isn\'t asked again.',
                'request' => 'LookAnswerRequest',
                'responses' => [200 => self::json('Kept', self::data(self::object(['kept' => ['type' => 'boolean']]))), 404 => self::error('There is nothing to answer')] + $refused,
            ]),
            self::route('GET', '/api/look-comparisons/{id:\d+}/result', 'settings:manage', [
                'summary' => 'Read what a comparison showed',
                'description' => 'Totals for each look, by the look people were given first. Null stands for a group of one to four people, which is never shown.',
                'responses' => [200 => self::json('The result', self::data(SchemaBuilder::ref('LookResult'))), 404 => self::error('No such comparison')],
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
                'mcp_annotations' => ['readOnlyHint' => true],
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
        $few = self::INT + ['nullable' => true];
        $tenants = self::list(self::INT) + ['nullable' => true, 'description' => 'The workspaces that take part; null for every one.'];

        return [
            'Look' => self::object([
                'shown' => self::STR + ['description' => 'The skin the person sees now.'],
                'given' => self::STR + ['description' => 'The skin they were given first.'],
                'looks' => self::list(self::STR) + ['description' => 'The skins compared.'],
                'ask' => ['type' => 'boolean', 'description' => 'They have had their look for two weeks and weren\'t asked about it yet.'],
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
                'in_several' => self::INT + ['description' => 'People who work in more than one of them.'],
                'taking_part' => self::list(self::object(['id' => self::INT, 'name' => self::STR, 'people' => self::INT])),
                'left_out' => self::list(self::object([
                    'id' => self::INT,
                    'name' => self::STR,
                    'own' => self::list(self::STR + ['enum' => ['name', 'logo', 'look', 'theme', 'colour']]) + ['description' => 'What the workspace set itself. Empty when nobody works in it.'],
                    'people' => self::INT,
                ])),
            ]),
            'LookEventRequest' => self::object([
                'event' => self::STR + ['enum' => ['start', 'finish', 'error']],
                'job' => self::STR + ['description' => 'For a start: `Plugin:job-id`.'],
                'token' => self::STR + ['description' => 'For an end: what the start answered.'],
            ], ['event']),
            'LookAnswerRequest' => self::object([
                'ease' => self::INT + ['minimum' => 1, 'maximum' => 5, 'nullable' => true, 'description' => '1 hard to 5 easy. Null or left out: "Not now".'],
                'note' => self::STR + ['maxLength' => 1000],
            ], []),
            'LookResult' => self::object([
                'people' => $few + ['description' => 'People who were given a look.'],
                'tried' => $few + ['description' => 'Of them, those who tried another one.'],
                'verdict' => self::STR + ['description' => '`too_few`: under 30 for each look who tried both. `no_difference`: it could be chance. Otherwise the skin more people keep.'],
                'more_kept' => self::STR + ['nullable' => true, 'description' => 'The skin most of those who tried both use now, however few they are.'],
                'looks' => self::list(self::object([
                    'skin' => self::STR,
                    'people' => $few,
                    'tried' => $few + ['description' => 'People given this look who tried another.'],
                    'kept' => $few + ['description' => 'People who tried both and use this one now.'],
                    'range' => self::list(['type' => 'number']) + ['nullable' => true, 'description' => 'Where the real share of `kept` is, in percent, 95 times of 100.'],
                    'answers' => $few,
                    'not_now' => $few,
                    'ease' => ['type' => 'number', 'nullable' => true, 'description' => 'The average, 1 to 5.'],
                    'eases' => self::list(self::INT) + ['nullable' => true, 'description' => 'How many chose 1, 2, 3, 4 and 5.'],
                    'notes' => self::list(self::STR) + ['nullable' => true, 'description' => 'What people wrote, once five of them did.'],
                    'days' => $few + ['description' => 'Days of use: a person on one day counts one.'],
                    'errors' => ['type' => 'number', 'nullable' => true, 'description' => 'Errors in the browser for each 100 days of use.'],
                    'jobs' => self::list(self::object(['job' => self::STR, 'started' => self::INT, 'finished' => self::INT, 'seconds' => self::INT + ['nullable' => true, 'description' => 'The usual time.']])),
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
