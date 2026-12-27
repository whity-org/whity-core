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
        $lead = self::data(SchemaBuilder::ref('CrmLead'));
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
                'responses' => [201 => self::json('The deal', $deal), 200 => self::json('The same external_ref was sent before; only its id, with `repeated`, when the caller can\'t see that deal', $deal)] + $refused + self::auth(),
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
            self::route('GET', '/api/crm/deals/{id:\d+}/timeline', 'deals:read', [
                'summary' => 'A deal\'s timeline',
                'description' => 'Its planned activities (`next`, soonest first) and everything that happened (`items`, newest first): notes, calls, emails, meetings, tasks, stage changes, '
                    . 'and quotes, invoices and bookings for readers who may see them.',
                'tags' => $tags,
                'parameters' => [
                    self::param('only', 'string', 'Comma-separated item types to keep: note, call, email, meeting, task, stage, quote, invoice, booking.'),
                    self::param('before', 'string', 'Only items before this time (ISO 8601), for the next page.'),
                ],
                'responses' => [200 => self::json('The timeline', self::data(SchemaBuilder::ref('CrmTimeline')))] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/contacts/{id:\d+}/timeline', 'deals:read', [
                'summary' => 'A contact\'s timeline',
                'description' => 'As a deal\'s, across the contact\'s deals; a company\'s also includes its people.',
                'tags' => $tags,
                'parameters' => [
                    self::param('only', 'string', 'Comma-separated item types to keep.'),
                    self::param('before', 'string', 'Only items before this time (ISO 8601).'),
                ],
                'responses' => [200 => self::json('The timeline', self::data(SchemaBuilder::ref('CrmTimeline')))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/activities', 'deals:write', [
                'summary' => 'Log or plan an activity',
                'description' => 'A note, call, email, meeting or task on a deal or a contact. With `due_at` it is a planned next step for `assignee_profile_id` (you by default); otherwise it happened at `occurred_at` (now by default). '
                    . 'People in `mentions` are told.',
                'tags' => $tags,
                'request' => 'CrmActivityRequest',
                'responses' => [201 => self::json('The activity', self::data(SchemaBuilder::ref('CrmActivity')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/activities/{id:\d+}', 'deals:write', [
                'summary' => 'Change an activity',
                'description' => 'Its text and details; a planned one\'s time and assignee. Only its author or someone who manages deals.',
                'tags' => $tags,
                'request' => 'CrmActivityUpdateRequest',
                'responses' => [200 => self::json('The activity', self::data(SchemaBuilder::ref('CrmActivity')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/activities/{id:\d+}/done', 'deals:write', [
                'summary' => 'Mark a planned activity done',
                'tags' => $tags,
                'request' => 'CrmActivityDoneRequest',
                'responses' => [200 => self::json('The activity', self::data(SchemaBuilder::ref('CrmActivity')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/crm/activities/{id:\d+}', 'deals:write', [
                'summary' => 'Delete an activity',
                'description' => 'The timeline then says it was deleted. Only its author or someone who manages deals.',
                'tags' => $tags,
                'responses' => [200 => self::json('Deleted', self::data(self::object(['deleted' => self::bool()], ['deleted'])))] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/deals/{id:\d+}/links', 'deals:read', [
                'summary' => 'A deal\'s quotes and invoices',
                'description' => 'Its quotes (null without quotes:read), its invoices including those made from its quotes (null without invoices:read), and `accepted_quote` while the deal is open and the customer accepted one.',
                'tags' => $tags,
                'responses' => [200 => self::json('The links', self::data(SchemaBuilder::ref('CrmDealLinks')))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/quotes', 'deals:write', [
                'summary' => 'Put a quote on a deal',
                'description' => 'Needs quotes:write too. The quote is to the deal\'s customer, its company or someone who works there; every revision follows it.',
                'tags' => $tags,
                'request' => 'CrmDealQuoteRequest',
                'responses' => [200 => self::json('The deal\'s quotes', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealQuote')]], ['data']))] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/crm/deals/{id:\d+}/quotes/{quote_id:\d+}', 'deals:write', [
                'summary' => 'Take a quote off a deal',
                'tags' => $tags,
                'responses' => [200 => self::json('The deal\'s quotes', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealQuote')]], ['data']))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/deals/{id:\d+}/invoices', 'deals:write', [
                'summary' => 'Put an invoice on a deal',
                'description' => 'Needs invoices:write too. A sales invoice or credit note to the deal\'s customer.',
                'tags' => $tags,
                'request' => 'CrmDealInvoiceRequest',
                'responses' => [200 => self::json('The deal\'s invoices', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealInvoice')]], ['data']))] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/crm/deals/{id:\d+}/invoices/{invoice_id:\d+}', 'deals:write', [
                'summary' => 'Take an invoice off a deal',
                'tags' => $tags,
                'responses' => [200 => self::json('The deal\'s invoices', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealInvoice')]], ['data']))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/leads', 'leads:read', [
                'summary' => 'List leads',
                'description' => 'Open leads (new and contacted), newest first, or those with `status`. With own-deals-only on, a person who doesn\'t manage deals sees the leads they own.',
                'tags' => $tags,
                'parameters' => [
                    self::param('status', 'string', 'new, contacted, converted or disqualified.'),
                    self::param('owner', 'string', '`me`, or a profile id.'),
                    self::param('source', 'string', 'Where they came from: manual, form, import, or a plugin\'s key.'),
                    self::param('q', 'string', 'Words in the name, company, email or mobile.'),
                    self::param('limit', 'integer', 'At most this many (50 by default, up to 500).'),
                    self::param('offset', 'integer', 'Skip this many, for the next page.'),
                ],
                'responses' => [200 => self::json('The leads', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmLead')], 'total' => self::int()], ['data', 'total']))] + [422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
            self::route('POST', '/api/crm/leads', 'leads:write', [
                'summary' => 'Add a lead',
                'description' => 'Someone interested who is not a customer yet. Numbers are tidied and the email checked; contacts and open leads with the same email or mobile come back in `duplicates`, never merged. '
                    . 'The same `external_ref` returns the lead made before (200).',
                'tags' => $tags,
                'request' => 'CrmLeadRequest',
                'responses' => [201 => self::json('The lead', $lead), 200 => self::json('The lead made before with this external_ref; only its id, with `repeated`, when the caller can\'t see that lead', $lead)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/crm/leads/{id:\d+}', 'leads:read', [
                'summary' => 'Get a lead',
                'description' => 'With `duplicates`: contacts and open leads with the same email or mobile.',
                'tags' => $tags,
                'responses' => [200 => self::json('The lead', $lead)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/crm/leads/{id:\d+}', 'leads:write', [
                'summary' => 'Change an open lead',
                'description' => 'Its details, its owner (its owner or a manager), or its status between new and contacted.',
                'tags' => $tags,
                'request' => 'CrmLeadUpdateRequest',
                'responses' => [200 => self::json('The lead', $lead)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/leads/{id:\d+}/convert', 'leads:write', [
                'summary' => 'Convert a lead into a contact, a company and a deal',
                'description' => 'In one step: the person (`contact_id`, or a match by email or mobile, or a new contact), the company when there is a company name (`company_id`, or one by name, or a new one), '
                    . 'and a deal unless `create_deal` is false (that needs deals:write too). The lead\'s activities move to the deal and the person. A plugin may refuse (409, `vetoed`).',
                'tags' => $tags,
                'request' => 'CrmLeadConvertRequest',
                'responses' => [200 => self::json('What it became', self::data(self::object([
                    'lead' => SchemaBuilder::ref('CrmLead'), 'contact_id' => self::int(), 'company_id' => self::int(true), 'deal_id' => self::int(true),
                ], ['lead', 'contact_id', 'company_id', 'deal_id'])))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/leads/{id:\d+}/disqualify', 'leads:write', [
                'summary' => 'Mark a lead not a fit',
                'tags' => $tags,
                'request' => 'CrmLeadDisqualifyRequest',
                'responses' => [200 => self::json('The lead', $lead)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/leads/{id:\d+}/timeline', 'leads:read', [
                'summary' => 'A lead\'s timeline',
                'description' => 'Its notes, calls, emails, meetings and tasks: planned ones in `next`, the rest in `items`, newest first.',
                'tags' => $tags,
                'parameters' => [
                    self::param('only', 'string', 'Comma-separated item types to keep.'),
                    self::param('before', 'string', 'Only items before this time (ISO 8601).'),
                ],
                'responses' => [200 => self::json('The timeline', self::data(SchemaBuilder::ref('CrmTimeline')))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/crm/leads/{id:\d+}/activities', 'leads:write', [
                'summary' => 'Log or plan an activity on a lead',
                'description' => 'As on a deal. A call, email or meeting that happened marks a new lead contacted.',
                'tags' => $tags,
                'request' => 'CrmLeadActivityRequest',
                'responses' => [201 => self::json('The activity', self::data(SchemaBuilder::ref('CrmActivity')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/crm/reports/{key:[a-z_]+}', 'deals:read', [
                'summary' => 'A pipeline report',
                'description' => 'One of by_stage, forecast, win_rate, lost_reasons, sales_cycle, stage_conversion, activity and leads (leads also needs leads:read), '
                    . 'worked out from the deals each time: `totals`, `previous` (the period before, for the trend) and `rows`. Amounts are lists per currency, never added across currencies. '
                    . 'Without deals:reports the figures are always your own.',
                'tags' => $tags,
                'parameters' => [
                    self::param('period', 'string', 'this_month (the default), last_month, last_3_months, last_6_months or last_12_months, in the workspace\'s time zone.'),
                    self::param('from', 'string', 'The first day (YYYY-MM-DD), instead of period; with to. At most two years.'),
                    self::param('to', 'string', 'The last day (YYYY-MM-DD), included.'),
                    self::param('pipeline_id', 'integer', 'Only this pipeline; by_stage and stage_conversion use the default pipeline without it.'),
                    self::param('owner', 'string', '`me`, or a profile id: only that person\'s deals. Someone else\'s needs deals:reports.'),
                    self::param('by', 'string', 'For win_rate: owner (the default), pipeline or source.'),
                    self::param('format', 'string', '`csv` for a spreadsheet instead of JSON.'),
                    self::param('lang', 'string', 'The spreadsheet\'s language: en (the default) or ar.'),
                ],
                'responses' => [200 => self::json('The report', self::data(SchemaBuilder::ref('CrmReport')))] + [403 => self::error('Someone else\'s figures without deals:reports')] + $notFound + [422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
            self::route('GET', '/api/crm/dashboard-card', 'deals:read', [
                'summary' => 'The Sales pipeline dashboard card',
                'description' => 'Open value and weighted value per currency, won this month against last month, and how many deals are going quiet or have no next step. '
                    . 'Your own figures without deals:reports when the workspace shows people only their own deals.',
                'tags' => $tags,
                'parameters' => [self::param('owner', 'string', '`me`, or a profile id; someone else\'s needs deals:reports.')],
                'responses' => [200 => self::json('The card', self::data(SchemaBuilder::ref('CrmDashboardCard')))] + [403 => self::error('Someone else\'s figures without deals:reports')] + self::auth(),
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
        $moneyLine = self::object([
            'currency' => self::str(), 'count' => self::int(), 'value_minor' => self::int(), 'weighted_minor' => self::int(),
        ], ['currency', 'count', 'value_minor', 'weighted_minor']);
        $leadFields = [
            'name' => self::str() + ['maxLength' => 200, 'description' => 'Who they are.'],
            'company_name' => self::str() + ['maxLength' => 200, 'description' => 'Where they work, if they said.'],
            'email' => self::str() + ['maxLength' => 320, 'description' => 'Their email address.'],
            'mobile' => self::str() + ['maxLength' => 40, 'description' => 'Their mobile number; tidied.'],
            'phone' => self::str() + ['maxLength' => 40, 'description' => 'Another number; tidied.'],
            'interest' => self::str() + ['maxLength' => 1000, 'description' => 'What they asked about.'],
            'estimated_value_minor' => self::int() + ['description' => 'A guess at its worth, in the currency\'s smallest unit.'],
            'currency' => self::str() + ['description' => 'A three-letter code; the workspace\'s by default.'],
            'owner_profile_id' => self::int(true) + ['description' => 'Who follows it up; you by default.'],
        ];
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
                'win_pending' => self::bool() + ['description' => 'A win waiting for the crm.deal_won route\'s approval; the deal stays open meanwhile.'],
                'win_route_id' => self::int(true) + ['description' => 'The route a pending win is waiting on.'],
                'win_value_minor' => self::int(true) + ['description' => 'The value the pending win was put forward with.'],
                'created_at' => self::str(), 'updated_at' => self::str(),
                'people' => ['type' => 'array', 'items' => self::object([
                    'contact_id' => self::int(), 'name' => self::str(), 'kind' => self::str(), 'job_title' => self::str(),
                    'email' => self::str(), 'mobile' => self::str(), 'role' => self::str(),
                ], ['contact_id', 'name', 'role'])],
                'moves' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmDealMove'), 'description' => 'Every stage and status change, newest first.'],
            ], ['id', 'number', 'title', 'pipeline_id', 'stage_id', 'status', 'value_minor', 'currency', 'probability', 'weighted_minor', 'source', 'created_at', 'updated_at']),
            'CrmActivity' => self::object([
                'id' => self::int(),
                'kind' => self::str() + ['description' => '`note`, `call`, `email`, `meeting`, `task`, or a plugin\'s `plugin.kind`.'],
                'deal_id' => self::int(true), 'deal_title' => self::str(true),
                'contact_id' => self::int(true), 'contact_name' => self::str(true),
                'subject' => self::str(), 'body' => self::str(),
                'outcome' => self::str() + ['description' => 'For a call: `reached`, `no_answer`, `left_message` or `busy`.'],
                'direction' => self::str() + ['description' => '`in` or `out`, for calls and emails.'],
                'duration_minutes' => self::int(true),
                'occurred_at' => self::str(true), 'due_at' => self::str(true), 'done_at' => self::str(true),
                'planned' => self::bool() + ['description' => 'A next step: due, not done yet.'],
                'assignee_profile_id' => self::int(true), 'assignee_name' => self::str(true),
                'booking_id' => self::int(true), 'taskaat_task_ref' => self::str(true),
                'mentions' => ['type' => 'array', 'items' => self::int()],
                'created_by_profile_id' => self::int(true), 'author_name' => self::str(true),
                'agent_id' => self::int(true), 'on_behalf_of_profile_id' => self::int(true), 'owner_plugin' => self::str(true),
                'edited_at' => self::str(true), 'deleted_at' => self::str(true), 'created_at' => self::str(),
            ], ['id', 'kind', 'subject', 'body', 'planned', 'created_at']),
            'CrmActivityRequest' => self::object([
                'kind' => self::str() + ['description' => '`note` (the default), `call`, `email`, `meeting` or `task`.'],
                'deal_id' => self::int(true) + ['description' => 'The deal it is about. Its customer is the contact unless `contact_id` says otherwise.'],
                'contact_id' => self::int(true) + ['description' => 'The contact it is about, when not on a deal.'],
                'subject' => self::str() + ['maxLength' => 200, 'description' => 'A short line, such as "Call about the tasting".'],
                'body' => self::str() + ['maxLength' => 10000, 'description' => 'The note, or what was said.'],
                'outcome' => self::str() + ['description' => 'For a call: reached, no_answer, left_message or busy.'],
                'direction' => self::str() + ['description' => 'in or out, for calls and emails.'],
                'duration_minutes' => self::int(true) + ['description' => 'How long it took, 0 to 1440.'],
                'occurred_at' => self::str(true) + ['description' => 'When it happened (ISO 8601); now by default.'],
                'due_at' => self::str(true) + ['description' => 'When it is due (ISO 8601): makes it a planned next step.'],
                'done' => self::bool() + ['description' => 'True to log it as done even with a due_at.'],
                'assignee_profile_id' => self::int(true) + ['description' => 'Who does a planned one; you by default.'],
                'booking_id' => self::int(true) + ['description' => 'The calendar booking of a meeting.'],
                'taskaat_task_ref' => self::str(true) + ['description' => 'The Taskaat task of a task.'],
                'mentions' => ['type' => 'array', 'items' => self::int(), 'description' => 'Profile ids of the people the text mentions; they are told.'],
            ], []),
            'CrmActivityUpdateRequest' => self::object([
                'subject' => self::str() + ['description' => 'A short line.'],
                'body' => self::str() + ['description' => 'The text.'],
                'outcome' => self::str() + ['description' => 'For a call.'],
                'direction' => self::str() + ['description' => 'in or out.'],
                'duration_minutes' => self::int(true) + ['description' => 'How long it took.'],
                'due_at' => self::str(true) + ['description' => 'A planned one\'s new time.'],
                'assignee_profile_id' => self::int(true) + ['description' => 'A planned one\'s new assignee.'],
                'mentions' => ['type' => 'array', 'items' => self::int(), 'description' => 'Profile ids the text mentions.'],
            ], []),
            'CrmActivityDoneRequest' => self::object([
                'outcome' => self::str() + ['description' => 'How it went, for a call.'],
                'body' => self::str() + ['description' => 'A line added to its text.'],
                'duration_minutes' => self::int(true) + ['description' => 'How long it took.'],
            ], []),
            'CrmTimeline' => self::object([
                'next' => ['type' => 'array', 'items' => SchemaBuilder::ref('CrmActivity'), 'description' => 'Planned activities, soonest first.'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true], 'description' => 'Newest first: `type` (an activity kind, `stage`, `quote`, `invoice`, `booking`), `at`, `id`, and the item\'s own fields (`activity` for stored ones).'],
            ], ['next', 'items']),
            'CrmDealQuote' => self::object([
                'id' => self::int(), 'number' => self::str(true), 'revision' => self::int(), 'status' => self::str(),
                'total_minor' => self::int(), 'currency' => self::str(), 'valid_until' => self::str(), 'sent_at' => self::str(true), 'decided_at' => self::str(true),
            ], ['id', 'revision', 'status', 'total_minor', 'currency']),
            'CrmDealInvoice' => self::object([
                'id' => self::int(), 'kind' => self::str(), 'number' => self::str(true), 'status' => self::str(),
                'total_minor' => self::int(), 'paid_minor' => self::int(), 'currency' => self::str(), 'issue_date' => self::str(true), 'due_date' => self::str(true),
            ], ['id', 'kind', 'status', 'total_minor', 'paid_minor', 'currency']),
            'CrmDealLinks' => self::object([
                'quotes' => ['type' => 'array', 'nullable' => true, 'items' => SchemaBuilder::ref('CrmDealQuote')],
                'invoices' => ['type' => 'array', 'nullable' => true, 'items' => SchemaBuilder::ref('CrmDealInvoice')],
                'accepted_quote' => ['type' => 'object', 'nullable' => true, 'properties' => [
                    'id' => self::int(), 'number' => self::str(true), 'total_minor' => self::int(), 'currency' => self::str(), 'decided_at' => self::str(true),
                    'proposal_id' => self::int(true) + ['description' => 'The proposal the quote is a phase of.'], 'proposal_number' => self::str(true),
                ]],
            ], []),
            'CrmDealQuoteRequest' => self::object(['quote_id' => self::int() + ['description' => 'The quote to put on the deal.']], ['quote_id']),
            'CrmDealInvoiceRequest' => self::object(['invoice_id' => self::int() + ['description' => 'The sales invoice or credit note to put on the deal.']], ['invoice_id']),
            'CrmLead' => self::object([
                'id' => self::int(), 'name' => self::str(), 'company_name' => self::str(), 'email' => self::str(), 'mobile' => self::str(), 'phone' => self::str(),
                'interest' => self::str() + ['description' => 'What they asked about.'],
                'estimated_value_minor' => self::int() + ['description' => 'A guess at its worth, in the currency\'s smallest unit.'],
                'currency' => self::str(),
                'source' => self::str() + ['description' => 'Where it came from: manual, form, import, or a plugin\'s key.'],
                'source_ref' => self::str(true) + ['description' => 'What it came from, such as a form submission or a conversation.'],
                'status' => self::str() + ['description' => '`new`, `contacted`, `converted` or `disqualified`.'],
                'owner_profile_id' => self::int(true), 'owner_name' => self::str(true),
                'disqualify_reason' => self::str(),
                'contact_id' => self::int(true) + ['description' => 'Once converted: the person it became.'],
                'deal_id' => self::int(true) + ['description' => 'Once converted: its deal, if one was made.'],
                'converted_at' => self::str(true),
                'created_by_profile_id' => self::int(true), 'agent_id' => self::int(true), 'on_behalf_of_profile_id' => self::int(true),
                'external_ref' => self::str(true), 'owner_plugin' => self::str(true),
                'created_at' => self::str(), 'updated_at' => self::str(),
                'duplicates' => ['type' => 'array', 'description' => 'Contacts and open leads with the same email or mobile (on a single lead).', 'items' => self::object([
                    'type' => self::str() + ['description' => '`contact` or `lead`.'], 'id' => self::int(), 'name' => self::str(),
                    'match' => self::str() + ['description' => '`email` or `mobile`.'],
                ], ['type', 'id', 'name', 'match'])],
            ], ['id', 'name', 'company_name', 'email', 'mobile', 'phone', 'interest', 'estimated_value_minor', 'currency', 'source', 'source_ref', 'status', 'owner_profile_id', 'owner_name', 'disqualify_reason', 'contact_id', 'deal_id', 'converted_at', 'created_at', 'updated_at']),
            'CrmLeadRequest' => self::object($leadFields + [
                'source' => self::str() + ['description' => 'Where it came from: manual (the default), form, import, or a plugin\'s key.'],
                'source_ref' => self::str(true) + ['maxLength' => 128, 'description' => 'What it came from, such as a form submission.'],
                'external_ref' => self::str(true) + ['maxLength' => 128, 'description' => 'Your own reference: the same one returns the lead made before.'],
            ], ['name']),
            'CrmLeadUpdateRequest' => self::object($leadFields + [
                'status' => self::str() + ['description' => '`new` or `contacted`. Convert it, or mark it not a fit, with their own calls.'],
            ], []),
            'CrmLeadConvertRequest' => self::object([
                'contact_id' => self::int(true) + ['description' => 'The person it is; otherwise a contact with its email or mobile, or a new one.'],
                'company_id' => self::int(true) + ['description' => 'The company; otherwise one with its company name, or a new one.'],
                'create_deal' => self::bool() + ['description' => 'False to convert without a deal. True by default.'],
                'deal' => self::object([
                    'title' => self::str() + ['description' => 'The deal\'s title; the lead\'s interest by default.'],
                    'pipeline_id' => self::int(true) + ['description' => 'The pipeline; the first one by default.'],
                    'stage_id' => self::int(true) + ['description' => 'The stage; the pipeline\'s first by default.'],
                    'value_minor' => self::int() + ['description' => 'Its value; the lead\'s estimate by default.'],
                    'currency' => self::str() + ['description' => 'Its currency; the lead\'s by default.'],
                    'expected_close_on' => self::str(true) + ['description' => 'When it should close (YYYY-MM-DD).'],
                    'owner_profile_id' => self::int(true) + ['description' => 'Its owner; the lead\'s by default.'],
                ], []) + ['description' => 'The deal to make, when one is made; every field has a default.'],
            ], []),
            'CrmLeadDisqualifyRequest' => self::object(['reason' => self::str() + ['maxLength' => 500, 'description' => 'Why it is not a fit, in a few words.']], ['reason']),
            'CrmLeadActivityRequest' => self::object([
                'kind' => self::str() + ['description' => '`note` (the default), `call`, `email`, `meeting` or `task`.'],
                'subject' => self::str() + ['maxLength' => 200, 'description' => 'A short line, such as "Called back".'],
                'body' => self::str() + ['maxLength' => 10000, 'description' => 'The note, or what was said.'],
                'outcome' => self::str() + ['description' => 'For a call: reached, no_answer, left_message or busy.'],
                'direction' => self::str() + ['description' => 'in or out, for calls and emails.'],
                'duration_minutes' => self::int(true) + ['description' => 'How long it took, 0 to 1440.'],
                'occurred_at' => self::str(true) + ['description' => 'When it happened (ISO 8601); now by default.'],
                'due_at' => self::str(true) + ['description' => 'When it is due (ISO 8601): makes it a planned next step.'],
                'assignee_profile_id' => self::int(true) + ['description' => 'Who does a planned one; you by default.'],
                'mentions' => ['type' => 'array', 'items' => self::int(), 'description' => 'Profile ids of the people the text mentions; they are told.'],
            ], []),
            'CrmReport' => self::object([
                'key' => self::str(),
                'from' => self::str() + ['description' => 'The period\'s start, UTC.'],
                'to' => self::str() + ['description' => 'Its end (not included), UTC.'],
                'previous_from' => self::str() + ['description' => 'The start of the period before, as long as this one.'],
                'owner_profile_id' => self::int(true),
                'pipeline_id' => self::int(true),
                'own' => self::bool() + ['description' => 'True: these are only your own figures.'],
                'by' => self::str() + ['description' => 'win_rate: what the rows are by.'],
                'totals' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'The whole period, in the report\'s own fields.'],
                'previous' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'The period before, for the trend; null where it means nothing (by_stage, forecast).'],
                'overdue' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'forecast: open deals whose expected close has passed.'],
                'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true], 'description' => 'One per stage, month, person, reason or source: `key`, `label` (text or {en, ar}) and the report\'s figures; amounts as `money`, one line per currency.'],
            ], ['key', 'from', 'to', 'previous_from', 'totals', 'rows']),
            'CrmDashboardCard' => self::object([
                'open' => ['type' => 'array', 'items' => $moneyLine, 'description' => 'Open deals per currency.'],
                'won' => ['type' => 'array', 'items' => $moneyLine, 'description' => 'Won this month per currency.'],
                'won_previous' => ['type' => 'array', 'items' => $moneyLine, 'description' => 'Won last month per currency.'],
                'going_quiet' => self::int() + ['description' => 'Open deals quiet for longer than their stage allows.'],
                'no_next_step' => self::int() + ['description' => 'Open deals with nothing planned.'],
                'owner_profile_id' => self::int(true),
                'own' => self::bool() + ['description' => 'True: these are only your own figures.'],
            ], ['open', 'won', 'won_previous', 'going_quiet', 'no_next_step', 'own']),
            'CrmSettings' => self::object([
                'own_deals_only' => self::bool() + ['description' => 'True: people who don\'t manage deals see and change only their own.'],
                'won_route_template_id' => self::int() + ['description' => 'The route a win travels before it counts (crm.deal_won), or 0 for none.'],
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
