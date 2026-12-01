<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for the sales pipeline (WHIT-1451, design
 * section 42). Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: every route is a tool in the `core.crm` toolset. No write declares an
 * undo, so an agent's change is always a proposal its person approves
 * (CR.28).
 */
final class CrmApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['crm'];
        $deal = self::data(SchemaBuilder::ref('CrmDeal'));
        $pipeline = self::data(SchemaBuilder::ref('CrmPipeline'));
        $reasons = self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmLostReason')]], ['data']);
        $notFound = [404 => self::error('Not found, or not yours to see')];
        $refused = [409 => self::error('Not possible in its state, or a rule refused it'), 422 => self::error('A value that doesn\'t look right')];

        return [
            self::route('GET', '/api/crm/pipelines', 'deals:read', [
                'summary' => 'List pipelines with their stages',
                'description' => 'Each pipeline with its open stages in order. A workspace starts with the Sales pipeline (New, Qualified, Proposal sent, Negotiation).',
                'tags' => $tags,
                'parameters' => [self::param('archived', 'string', '`true` to include archived pipelines.')],
                'responses' => [200 => self::json('The pipelines', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmPipeline')]], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/crm/pipelines', 'deals:manage', [
                'summary' => 'Add a pipeline',
                'description' => 'A name in one or both languages and its stages in order; the Sales stages when `stages` is left out.',
                'tags' => $tags,
                'request' => 'CrmPipelineRequest',
                'responses' => [201 => self::json('The pipeline', $pipeline)] + $refused + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/pipelines/{id:\d+}', 'deals:manage', [
                'summary' => 'Rename a pipeline, change its currency or order, or make it the default',
                'tags' => $tags,
                'request' => 'CrmPipelineUpdateRequest',
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/pipelines/{id:\d+}/archive', 'deals:manage', [
                'summary' => 'Archive a pipeline',
                'description' => 'Only one with no open deals, and never the default.',
                'tags' => $tags,
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/pipelines/{id:\d+}/restore', 'deals:manage', [
                'summary' => 'Bring an archived pipeline back',
                'tags' => $tags,
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/pipelines/{id:\d+}/summary', 'deals:read', [
                'summary' => 'Open deals per stage: count, value and weighted value',
                'description' => 'One line per currency in each stage; nothing is converted. Weighted value is value times the deal\'s chance.',
                'tags' => $tags,
                'parameters' => [self::param('owner', 'string', '`me`, or a person\'s profile id, to count only their deals.')],
                'responses' => [200 => self::json('The summary', self::data(SchemaBuilder::ref('CrmPipelineSummary')))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/pipelines/{id:\d+}/stages', 'deals:manage', [
                'summary' => 'Add a stage to a pipeline',
                'tags' => $tags,
                'request' => 'CrmStageRequest',
                'responses' => [201 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/pipelines/{id:\d+}/stages/order', 'deals:manage', [
                'summary' => 'Put a pipeline\'s stages in a new order',
                'tags' => $tags,
                'request' => 'CrmStageOrderRequest',
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/stages/{id:\d+}', 'deals:manage', [
                'summary' => 'Rename a stage or change its chance or going-quiet days',
                'tags' => $tags,
                'request' => 'CrmStageUpdateRequest',
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/stages/{id:\d+}/archive', 'deals:manage', [
                'summary' => 'Archive a stage',
                'description' => 'Its open deals move to `move_to_stage_id`, each move recorded; without it a stage with open deals is refused (409, `stage_has_deals`, with `open_deals`).',
                'tags' => $tags,
                'request' => 'CrmStageArchiveRequest',
                'responses' => [200 => self::json('The pipeline', $pipeline)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/lost-reasons', 'deals:read', [
                'summary' => 'Why deals are lost: the workspace\'s reasons',
                'tags' => $tags,
                'parameters' => [self::param('archived', 'string', '`true` to include archived reasons.')],
                'responses' => [200 => self::json('The reasons', $reasons)] + self::auth(),
            ]),
            self::route('POST', '/api/crm/lost-reasons', 'deals:manage', [
                'summary' => 'Add a lost reason',
                'tags' => $tags,
                'request' => 'CrmLostReasonRequest',
                'responses' => [201 => self::json('Every reason', $reasons)] + $refused + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/lost-reasons/{id:\d+}', 'deals:manage', [
                'summary' => 'Rename, archive or bring back a lost reason',
                'tags' => $tags,
                'request' => 'CrmLostReasonUpdateRequest',
                'responses' => [200 => self::json('Every reason', $reasons)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/deals', 'deals:read', [
                'summary' => 'List deals',
                'description' => 'Newest change first unless `sort` says otherwise; `sort=board` orders by stage and place in the column. With own-deals-only on, only your own unless you manage deals.',
                'tags' => $tags,
                'parameters' => [
                    self::param('pipeline_id', 'integer', 'Only this pipeline.'),
                    self::param('stage_id', 'integer', 'Only this stage.'),
                    self::param('status', 'string', '`open`, `won` or `lost`.'),
                    self::param('owner', 'string', '`me`, or a person\'s profile id.'),
                    self::param('contact_id', 'integer', 'Deals with this contact: as the main contact, the company, or one of the people.'),
                    self::param('company_id', 'integer', 'Only this company.'),
                    self::param('q', 'string', 'Words in the title, number, contact or company.'),
                    self::param('close_from', 'string', 'Expected to close on or after this date (YYYY-MM-DD).'),
                    self::param('close_to', 'string', 'Expected to close on or before this date (YYYY-MM-DD).'),
                    self::param('sort', 'string', '`updated` (the default), `created`, `value`, `expected_close`, `title` or `board`.'),
                    self::param('direction', 'string', '`asc` or `desc`.'),
                    self::param('archived', 'string', '`true` for archived deals instead.'),
                    self::param('limit', 'integer', 'At most 500. Default 50.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [200 => self::json('Deals, without their people and moves', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDeal')],
                    'total' => self::int() + ['description' => 'How many match, across every page.'],
                ], ['data', 'total']))] + [422 => self::error('A filter that doesn\'t look right')] + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals', 'deals:write', [
                'summary' => 'Add a deal',
                'description' => 'Only a title is needed. It goes into the default pipeline\'s first stage, owned by you, in the pipeline\'s or the workspace\'s currency, and takes its number (`DEAL-0042`).',
                'tags' => $tags,
                'request' => 'CrmDealRequest',
                'responses' => [201 => self::json('The deal', $deal), 200 => self::json('The same external_ref was sent before', $deal)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/crm/deals/{id:\d+}', 'deals:read', [
                'summary' => 'A deal with its people and every stage change',
                'tags' => $tags,
                'responses' => [200 => self::json('The deal', $deal)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/deals/{id:\d+}', 'deals:write', [
                'summary' => 'Change a deal',
                'description' => 'Any field except its stage and status (move, win, lose, reopen). `people` replaces the list. Only the owner or a manager hands a deal to someone else.',
                'tags' => $tags,
                'request' => 'CrmDealUpdateRequest',
                'responses' => [200 => self::json('The deal', $deal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/move', 'deals:write', [
                'summary' => 'Move an open deal to another stage or place',
                'description' => 'To `stage_id` (of its pipeline, or of `pipeline_id`), between the cards `before_id` (just above) and `after_id` (just below); at the end of the column without them. '
                    . 'A plugin may refuse the stage change (409, `vetoed`).',
                'tags' => $tags,
                'request' => 'CrmDealMoveRequest',
                'responses' => [200 => self::json('The deal', $deal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/win', 'deals:write', [
                'summary' => 'Mark a deal won',
                'tags' => $tags,
                'request' => 'CrmDealWinRequest',
                'responses' => [200 => self::json('The deal', $deal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/lose', 'deals:write', [
                'summary' => 'Mark a deal lost, with a reason',
                'tags' => $tags,
                'request' => 'CrmDealLoseRequest',
                'responses' => [200 => self::json('The deal', $deal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/reopen', 'deals:write', [
                'summary' => 'Open a won or lost deal again',
                'description' => 'Back in the stage it was in, or its pipeline\'s first stage when that one is archived.',
                'tags' => $tags,
                'responses' => [200 => self::json('The deal', $deal)] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/archive', 'deals:write', [
                'summary' => 'Hide a deal made by mistake, or bring it back',
                'tags' => $tags,
                'request' => 'CrmDealArchiveRequest',
                'responses' => [200 => self::json('The deal', $deal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/people', 'deals:read', [
                'summary' => 'Who can own a deal',
                'description' => 'The workspace\'s staff, by name, for choosing an owner. Never its customers.',
                'tags' => $tags,
                'responses' => [200 => self::json('The people', self::object(['data' => ['type' => 'array', 'items' => self::object([
                    'id' => self::int(), 'display_name' => self::str(),
                ], ['id', 'display_name'])]], ['data']))] + self::auth(),
            ]),
            self::route('GET', '/api/crm/settings', 'deals:read', [
                'summary' => 'The pipeline settings',
                'tags' => $tags,
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('CrmSettings')))] + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/settings', 'settings:write', [
                'summary' => 'Change the pipeline settings',
                'tags' => $tags,
                'request' => 'CrmSettings',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('CrmSettings')))] + [422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $names = self::object(['en' => self::str(), 'ar' => self::str()], []);
        $name = ['description' => 'Text, or {"en": …, "ar": …}. Text alone sets the English and keeps the Arabic.', 'oneOf' => [self::str(), $names]];
        $stageFields = [
            'name' => $name,
            'probability' => self::int() + ['minimum' => 0, 'maximum' => 100, 'description' => 'The chance a deal in this stage is won, as a whole percentage.'],
            'stale_after_days' => self::int(true) + ['description' => 'Days without activity after which a deal here is "going quiet"; null for never. 14 by default.'],
        ];
        $dealFields = [
            'title' => self::str() + ['maxLength' => 200, 'description' => 'What is being sold, such as "Wedding catering".'],
            'value_minor' => self::int() + ['description' => 'The value in the smallest unit of `currency` (cents, fils), such as 480000 for $4,800.00.'],
            'currency' => self::str() + ['description' => 'Three letters, such as USD or JOD. The pipeline\'s or the workspace\'s when left out.'],
            'probability' => self::int(true) + ['description' => 'The chance it is won, 0 to 100; null follows the stage.'],
            'expected_close_on' => self::str(true) + ['format' => 'date', 'description' => 'The day it is expected to be won or lost, such as 2026-12-20.'],
            'owner_profile_id' => self::int(true) + ['description' => 'The person responsible: someone in the workspace. You, when left out.'],
            'contact_id' => self::int(true) + ['description' => 'The main contact: a person or a company.'],
            'company_id' => self::int(true) + ['description' => 'The company (a contact marked as one). The main contact\'s company when left out.'],
            'people' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealPersonRequest'), 'description' => 'More people on the deal, each with a role; replaces the list on a change.'],
        ];
        $totals = self::object([
            'currency' => self::str(), 'count' => self::int(), 'value_minor' => self::int(),
            'weighted_minor' => self::int() + ['description' => 'Value times each deal\'s chance.'],
        ], ['currency', 'count', 'value_minor', 'weighted_minor']);

        return [
            'CrmStage' => self::object([
                'id' => self::int(), 'pipeline_id' => self::int(), 'name' => self::str(), 'names' => $names, 'position' => self::int(),
                'probability' => self::int(), 'stale_after_days' => self::int(true), 'archived_at' => self::str(true),
            ], ['id', 'pipeline_id', 'name', 'names', 'position', 'probability']),
            'CrmPipeline' => self::object([
                'id' => self::int(), 'name' => self::str(), 'names' => $names, 'position' => self::int(), 'is_default' => self::bool(),
                'currency' => self::str(true), 'owner_plugin' => self::str(true), 'archived_at' => self::str(true),
                'stages' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmStage')],
            ], ['id', 'name', 'names', 'is_default', 'stages']),
            'CrmPipelineRequest' => self::object([
                'name' => $name,
                'currency' => self::str(true) + ['description' => 'The default currency of its deals; null for the workspace\'s.'],
                'stages' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmStageRequest'), 'description' => '1 to 30 stages in order.'],
            ], ['name']),
            'CrmPipelineUpdateRequest' => self::object([
                'name' => $name,
                'currency' => self::str(true) + ['description' => 'The default currency of its new deals, such as USD; null for the workspace\'s.'],
                'position' => self::int() + ['description' => 'Where it sits among the pipelines, from 0.'],
                'is_default' => self::bool() + ['description' => 'True to make it the default; the others stop being it.'],
            ], []),
            'CrmStageRequest' => self::object($stageFields + ['position' => self::int() + ['description' => 'Where it goes, from 0; at the end when left out.']], ['name']),
            'CrmStageUpdateRequest' => self::object($stageFields, []),
            'CrmStageOrderRequest' => self::object(['stage_ids' => ['type' => 'array', 'items' => self::int(), 'description' => 'Every open stage of the pipeline, once, in the new order.']], ['stage_ids']),
            'CrmStageArchiveRequest' => self::object(['move_to_stage_id' => self::int(true) + ['description' => 'Where its open deals go: another open stage of the same pipeline.']], []),
            'CrmLostReason' => self::object([
                'id' => self::int(), 'name' => self::str(), 'names' => $names, 'position' => self::int(), 'archived_at' => self::str(true),
            ], ['id', 'name', 'names', 'position']),
            'CrmLostReasonRequest' => self::object(['name' => $name], ['name']),
            'CrmLostReasonUpdateRequest' => self::object(['name' => $name, 'archived' => self::bool() + ['description' => 'True to archive it, false to bring it back.']], []),
            'CrmPipelineSummary' => self::object([
                'pipeline_id' => self::int(),
                'stages' => ['type' => 'array', 'items' => self::object([
                    'stage_id' => self::int(), 'count' => self::int(), 'totals' => ['type' => 'array', 'items' => $totals],
                ], ['stage_id', 'count', 'totals'])],
            ], ['pipeline_id', 'stages']),
            'CrmDealPersonRequest' => self::object([
                'contact_id' => self::int(),
                'role' => self::str() + ['maxLength' => 100, 'description' => 'Such as "Decision maker" or "Pays".'],
            ], ['contact_id']),
            'CrmDealRequest' => self::object($dealFields + [
                'pipeline_id' => self::int(true) + ['description' => 'The default pipeline when left out.'],
                'stage_id' => self::int(true) + ['description' => 'An open stage of the pipeline; its first stage when left out.'],
                'external_ref' => self::str() + ['maxLength' => 128, 'description' => 'Any unique text; sending it again makes nothing new and answers the first deal.'],
            ], ['title']),
            'CrmDealUpdateRequest' => self::object($dealFields, []),
            'CrmDealMoveRequest' => self::object([
                'stage_id' => self::int(true) + ['description' => 'The stage it moves to.'],
                'pipeline_id' => self::int(true) + ['description' => 'Another pipeline; its first stage unless `stage_id` names one of its stages.'],
                'before_id' => self::int(true) + ['description' => 'The deal just above where it lands, in the same stage.'],
                'after_id' => self::int(true) + ['description' => 'The deal just below where it lands, in the same stage.'],
            ], []),
            'CrmDealWinRequest' => self::object(['value_minor' => self::int() + ['description' => 'The final value, when it changed.']], []),
            'CrmDealLoseRequest' => self::object([
                'lost_reason_id' => self::int() + ['description' => 'One of the workspace\'s lost reasons.'],
                'note' => self::str() + ['maxLength' => 1000, 'description' => 'What happened, in a few words.'],
            ], ['lost_reason_id']),
            'CrmDealArchiveRequest' => self::object(['archived' => self::bool() + ['description' => 'True to hide it (the default), false to bring it back.']], []),
            'CrmDealMove' => self::object([
                'id' => self::int(), 'from_pipeline_id' => self::int(true), 'to_pipeline_id' => self::int(true),
                'from_stage_id' => self::int(true), 'from_stage_names' => ['type' => 'object', 'nullable' => true, 'properties' => ['en' => self::str(), 'ar' => self::str()]],
                'to_stage_id' => self::int(true), 'to_stage_names' => ['type' => 'object', 'nullable' => true, 'properties' => ['en' => self::str(), 'ar' => self::str()]],
                'from_status' => self::str(true), 'to_status' => self::str(), 'value_minor' => self::int(), 'currency' => self::str(),
                'lost_reason_id' => self::int(true), 'moved_by_profile_id' => self::int(true), 'moved_by_name' => self::str(true),
                'agent_id' => self::int(true), 'on_behalf_of_profile_id' => self::int(true), 'moved_at' => self::str(),
            ], ['id', 'to_status', 'value_minor', 'currency', 'moved_at']),
            'CrmDeal' => self::object([
                'id' => self::int(),
                'number' => self::str() + ['description' => 'Such as DEAL-0042.'],
                'title' => self::str(),
                'pipeline_id' => self::int(), 'pipeline_name' => self::str(), 'pipeline_names' => $names,
                'stage_id' => self::int(), 'stage_name' => self::str(), 'stage_names' => $names,
                'status' => self::str() + ['enum' => ['open', 'won', 'lost']],
                'value_minor' => self::int(), 'currency' => self::str(),
                'probability' => self::int() + ['description' => 'The chance it is won, the deal\'s own or its stage\'s.'],
                'probability_set' => self::bool() + ['description' => 'True when the deal has its own chance rather than the stage\'s.'],
                'weighted_minor' => self::int() + ['description' => 'Value times chance.'],
                'expected_close_on' => self::str(true),
                'is_overdue' => self::bool() + ['description' => 'Open and past its expected close.'],
                'owner_profile_id' => self::int(true), 'owner_name' => self::str(true),
                'contact_id' => self::int(true), 'contact_name' => self::str(true), 'contact_kind' => self::str(true),
                'company_id' => self::int(true), 'company_name' => self::str(true),
                'lead_id' => self::int(true),
                'source' => self::str() + ['description' => '`manual`, `lead`, `form`, `chat`, `import`, `agent`, or a plugin\'s key.'],
                'lost_reason_id' => self::int(true), 'lost_note' => self::str(),
                'closed_at' => self::str(true), 'closed_by_profile_id' => self::int(true),
                'stage_entered_at' => self::str(), 'last_activity_at' => self::str(true), 'next_activity_at' => self::str(true),
                'quiet_days' => self::int() + ['description' => 'Days since its last activity or stage change.'],
                'is_stale' => self::bool() + ['description' => 'Open and quiet for longer than its stage allows.'],
                'rank' => self::str(),
                'created_by_profile_id' => self::int(true), 'agent_id' => self::int(true), 'on_behalf_of_profile_id' => self::int(true),
                'external_ref' => self::str(true), 'owner_plugin' => self::str(true), 'archived_at' => self::str(true),
                'created_at' => self::str(), 'updated_at' => self::str(),
                'people' => ['type' => 'array', 'items' => self::object([
                    'contact_id' => self::int(), 'name' => self::str(), 'kind' => self::str(), 'job_title' => self::str(),
                    'email' => self::str(), 'mobile' => self::str(), 'role' => self::str(),
                ], ['contact_id', 'name', 'role'])],
                'moves' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealMove'), 'description' => 'Every stage and status change, newest first.'],
            ], ['id', 'number', 'title', 'pipeline_id', 'stage_id', 'status', 'value_minor', 'currency', 'probability', 'weighted_minor', 'source', 'created_at', 'updated_at']),
            'CrmSettings' => self::object([
                'own_deals_only' => self::bool() + ['description' => 'True: people who don\'t manage deals see and change only their own.'],
            ], []),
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
    private static function param(string $name, string $type, string $description): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => ['type' => $type]];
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
        return ['description' => $description, 'content' => ['application/json' => ['schema' => SchemaBuilder::ref('Error')]]];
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
