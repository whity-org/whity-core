<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for proposals (WHIT-1472, WHIT-1479, design
 * section 44): proposals, the hourly rate, the option catalog and the provider
 * price book. Kept apart from
 * {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: every route is a tool in the `core.proposals` toolset (tag
 * `proposals`). No write declares an undo, so an agent's change is always a
 * proposal its person approves (section 44 §12).
 */
final class ProposalsApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['proposals'];
        $catalog = self::data(SchemaBuilder::ref('ProposalCatalog'));
        $option = self::data(SchemaBuilder::ref('ProposalOption'));
        $entry = self::data(SchemaBuilder::ref('ProposalPriceEntry'));
        $notFound = [404 => self::error('Not found in this workspace')];
        $refused = [409 => self::error('Not possible in its state: a key already used, no draft, needs in a circle'), 422 => self::error('A value that doesn\'t look right')];
        $import = self::data(SchemaBuilder::ref('ProposalOptionImport'));
        $imports = '/api/proposals/imports/options';
        $read = 'proposals:read';
        $write = 'proposals:catalog';

        return array_merge(self::proposalRoutes(), self::rateRoutes(), self::setupRoutes(), self::publicRoutes(), [
            self::route('GET', '/api/proposals/catalogs', $read, [
                'summary' => 'List proposal catalogs',
                'description' => 'What the business offers in proposals, one catalog per line of business, with its currency, pricing rules and how many options it has.',
                'tags' => $tags,
                'parameters' => [self::param('archived', 'string', '`true` to include archived catalogs.')],
                'responses' => [200 => self::json('The catalogs', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalCatalog')]], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs', $write, [
                'summary' => 'Add a proposal catalog',
                'description' => 'A name, its currency (the workspace\'s by default) and its pricing rules.',
                'tags' => $tags,
                'request' => 'ProposalCatalogRequest',
                'responses' => [201 => self::json('The catalog', $catalog)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/proposals/catalogs/{id:\d+}', $read, [
                'summary' => 'Get a catalog with its groups, options and templates',
                'description' => 'Each option comes with its current published version (what new proposals use) and its draft, if one waits.',
                'tags' => $tags,
                'parameters' => [self::param('archived', 'string', '`true` to include archived groups and options.')],
                'responses' => [200 => self::json('The catalog', $catalog)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/catalogs/{id:\d+}', $write, [
                'summary' => 'Rename a catalog, change its pricing rules or archive it',
                'description' => 'The currency stays. New rules apply to proposals priced afterwards.',
                'tags' => $tags,
                'request' => 'ProposalCatalogUpdateRequest',
                'responses' => [200 => self::json('The catalog', $catalog)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/groups', $write, [
                'summary' => 'Add a phase or a heading to a catalog',
                'description' => 'A phase (`is_phase`) is sold as its own contract; a heading only groups options.',
                'tags' => $tags,
                'request' => 'ProposalGroupRequest',
                'responses' => [201 => self::json('The group', self::data(SchemaBuilder::ref('ProposalGroup')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/groups/{id:\d+}', $write, [
                'summary' => 'Change or archive a group',
                'description' => 'A group with options in it can\'t be archived until they move.',
                'tags' => $tags,
                'request' => 'ProposalGroupUpdateRequest',
                'responses' => [200 => self::json('The group', self::data(SchemaBuilder::ref('ProposalGroup')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/options', $write, [
                'summary' => 'Add an option, as a first draft',
                'description' => 'A stable key, its group, and its first draft: what it includes, excludes and its accepted limits in English and Arabic, its hours or fixed price, what it needs. Publish it to use it.',
                'tags' => $tags,
                'request' => 'ProposalOptionRequest',
                'responses' => [201 => self::json('The option', $option)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/options/{id:\d+}', $read, [
                'summary' => 'Get an option with its draft and versions',
                'description' => 'Every published version newest first (they never change) and the draft, if one waits.',
                'tags' => $tags,
                'responses' => [200 => self::json('The option', $option)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/options/{id:\d+}', $write, [
                'summary' => 'Move an option or archive it',
                'description' => 'Its group, its place, or archived. What it says changes through its draft.',
                'tags' => $tags,
                'request' => 'ProposalOptionUpdateRequest',
                'responses' => [200 => self::json('The option', $option)] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/options/{id:\d+}/draft', $write, [
                'summary' => 'Write an option\'s draft',
                'description' => 'Makes a draft from the current version when there is none, then sets what is given. Published versions never change.',
                'tags' => $tags,
                'request' => 'ProposalDraftRequest',
                'responses' => [200 => self::json('The option', $option)] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/proposals/options/{id:\d+}/draft', $write, [
                'summary' => 'Throw away an option\'s draft',
                'description' => 'Only for an option that has a published version; archive one that never had.',
                'tags' => $tags,
                'responses' => [200 => self::json('The option', $option)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/options/{id:\d+}/publish', $write, [
                'summary' => 'Publish an option\'s draft',
                'description' => 'It becomes the version new proposals use and never changes again. Needs English and Arabic wherever there is text, the default hours (or the fixed price), and no needs going round in a circle.',
                'tags' => $tags,
                'request' => 'ProposalPublishRequest',
                'responses' => [200 => self::json('The option', $option)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/publish', $write, [
                'summary' => 'Publish every draft that is ready',
                'description' => 'Each after the options it needs. Says what the others still wait for, such as Arabic text or an option that is not published. Published versions never change.',
                'tags' => $tags,
                'request' => 'ProposalPublishRequest',
                'responses' => [200 => self::json('What was published and what waits', self::data(self::object([
                    'published' => ['type' => 'array', 'items' => self::object(['option_id' => self::int(), 'key' => self::str()], ['option_id', 'key'])],
                    'waiting' => ['type' => 'array', 'items' => self::object(['option_id' => self::int(), 'key' => self::str(), 'reason' => self::str()], ['option_id', 'key', 'reason'])],
                ], ['published', 'waiting'])))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/versions/{id:\d+}', $read, [
                'summary' => 'Get one option version',
                'description' => 'What a proposal item points at: the frozen text, hours, needs and running costs.',
                'tags' => $tags,
                'responses' => [200 => self::json('The version', self::data(SchemaBuilder::ref('ProposalOptionVersion')))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/templates', $write, [
                'summary' => 'Add a proposal template',
                'description' => 'A starting point: the options picked (by key, with hours if different), the terms, the payment terms and how many days it is valid.',
                'tags' => $tags,
                'request' => 'ProposalTemplateRequest',
                'responses' => [201 => self::json('The template', self::data(SchemaBuilder::ref('ProposalTemplate')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/templates/{id:\d+}', $write, [
                'summary' => 'Change or archive a template',
                'tags' => $tags,
                'request' => 'ProposalTemplateUpdateRequest',
                'responses' => [200 => self::json('The template', self::data(SchemaBuilder::ref('ProposalTemplate')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/price-book', $read, [
                'summary' => 'List the provider price book',
                'description' => 'Outside providers\' prices with where they came from and when they were checked. `stale` marks one checked more than 90 days ago (or never); `missing_price` one with no price yet, for a person to fill in.',
                'tags' => $tags,
                'parameters' => [
                    self::param('q', 'string', 'Words in the provider or the item.'),
                    self::param('stale', 'string', '`true` for only stale entries and missing prices.'),
                    self::param('archived', 'string', '`true` to include archived entries.'),
                ],
                'responses' => [200 => self::json('The entries', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalPriceEntry')],
                    'stale' => self::int() + ['description' => 'How many of these are stale.'],
                    'missing' => self::int() + ['description' => 'How many have no price yet.'],
                ], ['data', 'stale', 'missing']))] + self::auth(),
            ]),
            self::route('POST', '/api/proposals/price-book', $write, [
                'summary' => 'Add a provider price',
                'description' => 'The provider, the item, its unit and price (null when not known yet), free tier, renewal price, the web address it was read from and the day it was checked.',
                'tags' => $tags,
                'request' => 'ProposalPriceEntryRequest',
                'responses' => [201 => self::json('The entry', $entry)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/proposals/price-book/{id:\d+}', $read, [
                'summary' => 'Get a provider price',
                'tags' => $tags,
                'responses' => [200 => self::json('The entry', $entry)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/price-book/{id:\d+}', $write, [
                'summary' => 'Change a provider price or archive it',
                'description' => 'A new price, renewal price, source or checked day is recorded as a check by you.',
                'tags' => $tags,
                'request' => 'ProposalPriceEntryUpdateRequest',
                'responses' => [200 => self::json('The entry', $entry)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/price-book/{id:\d+}/checks', $read, [
                'summary' => 'List the checks of a provider price',
                'description' => 'Every price, renewal price, source and day it was checked, newest first. They never change.',
                'tags' => $tags,
                'responses' => [200 => self::json('The checks', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalPriceCheck')]], ['data']))] + $notFound + self::auth(),
            ]),
            self::route('GET', $imports, $write, [
                'summary' => 'Recent imports of proposal options',
                'tags' => $tags,
                'responses' => [200 => self::json('The last 20, newest first', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalOptionImportListItem')]], ['data']))] + self::auth(),
            ]),
            self::route('POST', $imports, $write, [
                'summary' => 'Upload a spreadsheet of proposal options',
                'description' => 'CSV or Excel, as a `file` upload or as `text` or `content_base64` with `file_name`. Up to 5,000 rows. Answers the import with each column, its examples and its suggested target. Nothing changes yet.',
                'tags' => $tags,
                'request' => 'InventoryImportUploadRequest',
                'responses' => [201 => self::json('The import', $import)] + $refused + self::auth(),
            ]),
            self::route('GET', $imports . '/{id:\d+}', $write, [
                'summary' => 'An import of proposal options',
                'tags' => $tags,
                'responses' => [200 => self::json('The import', $import)] + $notFound + self::auth(),
            ]),
            self::route('POST', $imports . '/{id:\d+}/check', $write, [
                'summary' => 'Work out what an import of proposal options will do',
                'description' => 'With the columns matched, every row makes an option, changes the draft of the one with its key, or is skipped with a reason. Nothing changes.',
                'tags' => $tags,
                'request' => 'ProposalOptionImportCheckRequest',
                'responses' => [200 => self::json('The import with its summary', $import)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $imports . '/{id:\d+}/run', $write, [
                'summary' => 'Run a checked import of proposal options',
                'description' => 'Works the plan out again against the catalog as it is now and applies it in one transaction. Only drafts are written: publish them to use them. It can be undone for 24 hours.',
                'tags' => $tags,
                'responses' => [200 => self::json('The import', $import)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $imports . '/{id:\d+}/undo', $write, [
                'summary' => 'Undo an import of proposal options, within 24 hours',
                'description' => 'Options it made are removed (archived once published) and drafts it changed are put back. Refused (409) when an option it changed was published since.',
                'tags' => $tags,
                'responses' => [200 => self::json('The import', $import)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', $imports . '/{id:\d+}/skipped.csv', $write, [
                'summary' => 'The skipped rows of an import of proposal options as a CSV, with their reasons',
                'tags' => $tags,
                'responses' => [200 => ['description' => 'A CSV file', 'content' => ['text/csv' => ['schema' => ['type' => 'string']]]]] + $refused + $notFound + self::auth(),
            ]),
        ]);
    }

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    private static function proposalRoutes(): array
    {
        $tags = ['proposals'];
        $read = 'proposals:read';
        $write = 'proposals:write';
        $one = '/api/proposals/{id:\d+}';
        $proposal = self::data(SchemaBuilder::ref('Proposal'));
        $names = ['type' => 'array', 'items' => self::str()];
        $picked = self::object(['data' => SchemaBuilder::ref('Proposal'), 'added' => $names + ['description' => 'The options that came in, by name.'], 'removed' => $names + ['description' => 'The options that went out, by name.']], ['data', 'added', 'removed']);
        $notFound = [404 => self::error('Not found in this workspace')];
        $refused = [409 => self::error('Not possible in its state; `code` says why'), 422 => self::error('A value that doesn\'t look right, or something still missing')];

        return [
            self::route('GET', '/api/proposals', $read, [
                'summary' => 'List proposals to customers',
                'description' => 'Newest first, with the customer, the total with tax and how many of its phases are accepted. These are offers to customers, not the suggestions agents make.',
                'tags' => $tags,
                'parameters' => [
                    self::param('status', 'string', '`draft`, `waiting_approval`, `sent`, `partly_accepted`, `accepted`, `declined`, `expired` or `cancelled`.'),
                    self::param('contact_id', 'integer', 'Only this customer\'s: the person, or a company and its people.'),
                    self::param('deal_id', 'integer', 'Only this deal\'s.'),
                    self::param('q', 'string', 'Words in the title, the number or the customer\'s name.'),
                    self::param('limit', 'integer', 'Up to 200; 50 by default.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [200 => self::json('The proposals', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalSummary')], 'total' => self::int()], ['data', 'total']))] + self::auth(),
            ]),
            self::route('POST', '/api/proposals', $write, [
                'summary' => 'Start a proposal to a customer',
                'description' => 'A draft from a template, from an earlier proposal (with today\'s rate and option versions) or blank from a catalog. Give the customer, or a deal to take them from. `skipped` names options that are no longer offered.',
                'tags' => $tags,
                'request' => 'ProposalCreateRequest',
                'responses' => [
                    200 => self::json('The draft this idempotency key already made', self::object(['data' => SchemaBuilder::ref('Proposal'), 'skipped' => $names], ['data', 'skipped'])),
                    201 => self::json('The draft', self::object(['data' => SchemaBuilder::ref('Proposal'), 'skipped' => $names], ['data', 'skipped'])),
                ] + $refused + self::auth(),
            ]),
            self::route('GET', $one, $read, [
                'summary' => 'Get a proposal with its options, prices and phases',
                'description' => 'A draft is priced as you look, and says in `problems` what still stops it from going out and in `outdated` whether the rate or an option has a newer version. A sent one is exactly what went out.',
                'tags' => $tags,
                'responses' => [200 => self::json('The proposal', $proposal)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', $one, $write, [
                'summary' => 'Change a draft proposal\'s details',
                'description' => 'Its title, customer, deal, language, valid-until day, terms, tax category, and which providers quote their own price. A sent proposal never changes: start a new one from it.',
                'tags' => $tags,
                'request' => 'ProposalUpdateRequest',
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/items', $write, [
                'summary' => 'Pick an option in a draft proposal',
                'description' => 'What it needs is added with it, and what it can\'t be together with goes out; `added` and `removed` name them.',
                'tags' => $tags,
                'request' => 'ProposalItemRequest',
                'responses' => [200 => self::json('The proposal and what changed', $picked)] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', $one . '/items/{optionId:\d+}', $write, [
                'summary' => 'Change a picked option\'s hours for this customer, or leave out its credit',
                'description' => 'Hours other than the usual ones need a reason. A credit for earlier paid work is worked out by itself; it can be left out with a reason, never added by hand.',
                'tags' => $tags,
                'request' => 'ProposalItemUpdateRequest',
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', $one . '/items/{optionId:\d+}', $write, [
                'summary' => 'Take an option out of a draft proposal',
                'description' => 'When others need it, it answers 409 `needed` with their names; `with_dependents=true` takes them out too.',
                'tags' => $tags,
                'parameters' => [self::param('with_dependents', 'string', '`true` to take out the options that need it as well.')],
                'responses' => [200 => self::json('The proposal and what changed', $picked)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/refresh', $write, [
                'summary' => 'Move a draft proposal to today\'s rate and option versions',
                'description' => 'Both, or one of them. Hours a person adjusted stay as they are.',
                'tags' => $tags,
                'request' => 'ProposalRefreshRequest',
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/send', $write, [
                'summary' => 'Send a proposal to its customer',
                'description' => 'Freezes it, makes one quote per phase and its PDF, and emails the customer their link. When quotes are approved here first, it waits (`sent` is false); send it again once they are. Answers the customer\'s link once. 409 `stale_prices` when provider prices were checked more than 90 days ago: check them, or send with `confirm_stale`.',
                'tags' => $tags,
                'request' => 'ProposalSendRequest',
                'responses' => [200 => self::json('The proposal', self::object(['data' => SchemaBuilder::ref('Proposal'), 'sent' => self::bool(), 'link' => self::str(true), 'document_id' => self::int(true), 'emailed' => self::bool()], ['data', 'sent', 'link', 'document_id', 'emailed']))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/reopen', $write, [
                'summary' => 'Take a proposal back from approval to a draft',
                'description' => 'While its quotes wait for approval or were sent back. They are withdrawn, and the proposal can change again.',
                'tags' => $tags,
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/cancel', $write, [
                'summary' => 'Withdraw a proposal',
                'description' => 'A draft, or every phase the customer has not decided yet. Accepted phases stay.',
                'tags' => $tags,
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/link', $write, [
                'summary' => 'Make a new customer link for a sent proposal',
                'description' => 'The old link stops working.',
                'tags' => $tags,
                'responses' => [200 => self::json('The link', self::data(self::object(['link' => self::str()], ['link'])))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/phases/{phaseId:\d+}/decision', $write, [
                'summary' => 'Record what the customer said about a phase',
                'description' => 'Accepted or declined, when they told you instead of answering on their page. Each phase is its own contract.',
                'tags' => $tags,
                'request' => 'ProposalDecisionRequest',
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/phases/{phaseId:\d+}/paper', $write, [
                'summary' => 'Record a phase signed on paper',
                'description' => 'Accepts the phase with the scan of the signed copy: PDF, JPG or PNG, up to 20 MB.',
                'tags' => $tags,
                'request' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => ['type' => 'object', 'required' => ['file', 'name'], 'properties' => [
                    'file' => ['type' => 'string', 'format' => 'binary'], 'name' => self::str() + ['description' => 'Who signed, by name.'],
                ]]]]],
                'responses' => [200 => self::json('The proposal', $proposal)] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', $one . '/phases/{phaseId:\d+}/evidence', $read, [
                'summary' => 'See what was kept when a phase was accepted',
                'description' => 'The name, the words ticked, the time, hashes of the address, the PDF and the content, and whether the seal still checks.',
                'tags' => $tags,
                'responses' => [200 => self::json('What was kept', self::data(SchemaBuilder::ref('ProposalEvidence')))] + $notFound + self::auth(),
            ]),
            self::route('GET', $one . '/phases/{phaseId:\d+}/scan', $read, [
                'summary' => 'Download the scan of a phase signed on paper',
                'tags' => $tags,
                'responses' => [200 => ['description' => 'The scan', 'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]]]] + $notFound + self::auth(),
            ]),
            self::route('POST', $one . '/print', $read, [
                'summary' => 'Print a proposal',
                'description' => 'The PDF it went out as, or a working copy of a draft. Where this instance can\'t make PDFs, 202 with the document\'s id.',
                'tags' => $tags,
                'responses' => [
                    200 => ['description' => 'The PDF', 'content' => ['application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']]]],
                    202 => self::json('The document, without a PDF', self::data(self::object(['document_id' => self::int(), 'pdf' => self::bool()], ['document_id', 'pdf']))),
                ] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/catalogs/{id:\d+}/rate', $read, [
                'summary' => 'Get a catalog\'s hourly rate and its earlier ones',
                'tags' => $tags,
                'responses' => [200 => self::json('The rates', self::data(self::object([
                    'current' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalRate')], 'description' => 'What new drafts are priced at; null when none is set.'],
                    'proposed' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalRate')], 'description' => 'Worked out by the monthly look, waiting for a person.'],
                    'history' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalRate')],
                ], ['current', 'proposed', 'history'])))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/rate', 'proposals:rates', [
                'summary' => 'Approve a catalog\'s hourly rate',
                'description' => 'New drafts use it. Drafts already started keep theirs until someone moves them, and sent proposals never change.',
                'tags' => $tags,
                'request' => 'ProposalRateRequest',
                'responses' => [201 => self::json('The rate', self::data(SchemaBuilder::ref('ProposalRate')))] + $refused + $notFound + self::auth(),
            ]),
        ];
    }

    /**
     * A template's questions, sent to customers (WHIT-1488).
     *
     * @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}>
     */
    private static function setupRoutes(): array
    {
        $tags = ['proposals'];
        $base = '/api/proposals/setups';
        $one = self::data(SchemaBuilder::ref('ProposalSetup'));
        $sent = self::object(['data' => SchemaBuilder::ref('ProposalSetup'), 'link' => self::str() + ['description' => 'The customer\'s link, shown once.'], 'emailed' => self::bool()], ['data', 'link', 'emailed']);
        $over = [404 => self::error('Not found'), 409 => self::error('The customer has already answered, or it was withdrawn')];

        return [
            self::route('GET', $base, 'proposals:read', [
                'summary' => 'List the questions customers haven\'t answered',
                'description' => 'Newest first. One whose link has expired is here too, for a new link.',
                'tags' => $tags,
                'responses' => [200 => self::json('The questions', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalSetup')]], ['data']))] + self::auth(),
            ]),
            self::route('POST', $base, 'proposals:write', [
                'summary' => 'Send a template\'s questions to a customer',
                'description' => 'Makes a link that works for 14 days without an account, and emails it when the customer has an address. The answers make a draft for you to check; nothing is sent by itself.',
                'tags' => $tags, 'request' => 'ProposalSetupRequest',
                'responses' => [201 => self::json('The questions and their link', $sent), 422 => self::error('The template has no questions, or the customer is missing')] + self::auth(),
            ]),
            self::route('POST', $base . '/{id:\d+}/link', 'proposals:write', [
                'summary' => 'Make a new link to a customer\'s questions',
                'description' => 'Works for 14 days from now; the old link stops working.',
                'tags' => $tags, 'request' => 'ProposalSetupLinkRequest',
                'responses' => [200 => self::json('The questions and their link', $sent)] + $over + self::auth(),
            ]),
            self::route('POST', $base . '/{id:\d+}/withdraw', 'proposals:write', [
                'summary' => 'Withdraw questions sent to a customer',
                'description' => 'Their link stops working.',
                'tags' => $tags,
                'responses' => [200 => self::json('The questions', $one)] + $over + self::auth(),
            ]),
        ];
    }

    /**
     * Working out the rate, and estimated against logged hours (WHIT-1484).
     *
     * @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}>
     */
    private static function rateRoutes(): array
    {
        $tags = ['proposals'];
        $rates = 'proposals:rates';
        $refused = [409 => self::error('Not possible in its state'), 422 => self::error('An input is not right')];
        $notFound = [404 => self::error('Not found')];
        $made = [200 => self::json('The rate', self::data(SchemaBuilder::ref('ProposalRate')))];
        $dismissed = [200 => self::json('Left as it was', self::data(self::object(['dismissed' => self::bool()], ['dismissed'])))];
        $hours = [200 => self::json('The hours', self::data(SchemaBuilder::ref('ProposalHours')))];
        $books = ' It shows salary totals, so it also needs accounting:read.';

        return [
            self::route('GET', '/api/proposals/catalogs/{id:\d+}/rate/working', $rates, [
                'summary' => 'Work out a catalog\'s hourly rate',
                'description' => 'Running costs from the books divided by the billable hours logged, then the margin, rounded up to the step.' . $books,
                'tags' => $tags,
                'parameters' => [
                    self::param('from', 'string', 'The first month, such as 2026-06; six months by default.'), self::param('to', 'string', 'The last month; the last one that has ended by default.'),
                    self::param('people', 'integer', 'For an estimate instead of the logged hours: how many people work for customers.'), self::param('hours_a_week', 'integer', 'Estimate: the hours each works in a week.'),
                    self::param('weeks', 'integer', 'Estimate: the weeks worked in the period.'), self::param('billable_share_bp', 'integer', 'Estimate: the share of the time customers pay for, 6000 = 60%.'),
                ],
                'responses' => [200 => self::json('How it is made', self::data(SchemaBuilder::ref('ProposalRateWorking')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/catalogs/{id:\d+}/rate/working', $rates, [
                'summary' => 'Approve the worked-out hourly rate',
                'description' => 'New drafts use it, and how it was made is kept. The time logged in its months can\'t change any more.' . $books,
                'tags' => $tags, 'request' => 'ProposalRateWorkingRequest',
                'responses' => [201 => $made[200]] + $refused + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/catalogs/{id:\d+}/rate/setup', $rates, [
                'summary' => 'Change how the hourly rate is worked out',
                'description' => 'The margin, the step and the accounts that count. The rate in use does not change.' . $books,
                'tags' => $tags, 'request' => 'ProposalRateSetupRequest',
                'responses' => [200 => self::json('The setup', self::data(self::object([
                    'margin_bp' => self::int(true), 'step_minor' => self::int(), 'accounts' => ['type' => 'object', 'additionalProperties' => self::bool()],
                ], ['margin_bp', 'step_minor', 'accounts'])))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/rates/{id:\d+}/working', $rates, [
                'summary' => 'See how a rate was made',
                'description' => 'As it was that day, or null for a typed rate.' . $books,
                'tags' => $tags,
                'responses' => [200 => self::json('How it was made', self::data(['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalRateMade')]]))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/rates/{id:\d+}/approve', $rates, [
                'summary' => 'Approve the hourly rate that waits', 'description' => 'The one the monthly look worked out.' . $books, 'tags' => $tags,
                'responses' => $made + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/rates/{id:\d+}/dismiss', $rates, [
                'summary' => 'Turn down the hourly rate that waits', 'description' => 'The rate in use stays.' . $books, 'tags' => $tags,
                'responses' => $dismissed + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/calibration', 'proposals:read', [
                'summary' => 'Compare estimated with logged hours, by option',
                'description' => 'Options with at least three finished items in the last twelve months, and a better default when the median is more than 15% away.',
                'tags' => $tags, 'parameters' => [self::param('catalog_id', 'integer', 'Only this catalog.')],
                'responses' => [200 => self::json('The options', self::data(['type' => 'array', 'items' => SchemaBuilder::ref('ProposalCalibratedOption')]))] + self::auth(),
            ]),
            self::route('POST', '/api/proposals/calibration/{id:\d+}/accept', $rates, [
                'summary' => 'Make the suggested hours an option\'s default',
                'description' => 'Publishes a new version of the option. Proposals already made keep their hours.',
                'tags' => $tags, 'request' => 'ProposalHoursAcceptRequest',
                'responses' => [200 => self::json('The option', self::data(SchemaBuilder::ref('ProposalOption')))] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/calibration/{id:\d+}/dismiss', $rates, [
                'summary' => 'Leave an option\'s default hours as they are', 'description' => 'The suggestion comes back once another project finishes.', 'tags' => $tags,
                'responses' => $dismissed + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/proposals/{id:\d+}/hours', 'proposals:read', [
                'summary' => 'See the work of an accepted proposal', 'description' => 'Its accepted options with estimated and logged hours, their tasks in Taskaat, and the phases delivered and invoiced.', 'tags' => $tags,
                'responses' => $hours + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/proposals/{id:\d+}/hours/{itemId:\d+}', 'proposals:write', [
                'summary' => 'Mark an accepted option\'s work as finished', 'description' => 'Or open it again. A finished one takes no more time and counts in Calibration.', 'tags' => $tags, 'request' => 'ProposalHoursFinishRequest',
                'responses' => $hours + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/{id:\d+}/tasks', 'proposals:write', [
                'summary' => 'Make the tasks of an accepted proposal', 'description' => 'In Taskaat: a project, a section for each accepted phase and a task for each option. Makes only what is missing. Also needs tasks:write.', 'tags' => $tags,
                'responses' => $hours + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/proposals/{id:\d+}/phases/{phaseId:\d+}/delivered', 'proposals:write', [
                'summary' => 'Mark an accepted phase as delivered', 'description' => 'Dates the draft invoice of what is paid on delivery today. Can be taken back while that invoice is a draft.', 'tags' => $tags, 'request' => 'ProposalDeliveredRequest',
                'responses' => $hours + $refused + $notFound + self::auth(),
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private static function person(): array
    {
        return self::object(['profile_id' => self::int(), 'name' => self::str(true), 'billable_minutes' => self::int()], ['profile_id', 'name', 'billable_minutes']);
    }

    /** @return array<string, mixed> */
    private static function estimateFields(): array
    {
        return [
            'people' => self::int() + ['minimum' => 1, 'description' => 'How many people work for customers.'],
            'hours_a_week' => self::int() + ['minimum' => 1, 'maximum' => 100, 'description' => 'The hours each works in a week.'],
            'weeks' => self::int() + ['minimum' => 1, 'maximum' => 110, 'description' => 'The weeks worked in the period.'],
            'billable_share_bp' => self::int() + ['minimum' => 1, 'maximum' => 10000, 'description' => 'The share of the time customers pay for: 6000 = 60%.'],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $names = self::object(['en' => self::str(), 'ar' => self::str()], []);
        $archived = self::bool() + ['description' => 'True to archive it, false to bring it back.'];
        $text = static fn (string $what): array => ['description' => $what . ' Text, or {"en": …, "ar": …}; text alone is English. Publishing needs both.', 'oneOf' => [self::str(), $names]];
        $rules = [
            'round_to_minor' => self::int() + ['description' => 'Prices round to this step, in the currency\'s smallest unit: 5000 rounds JOD to 5.000. 0 for no rounding.'],
            'reuse_share_bp' => self::int() + ['minimum' => 0, 'maximum' => 10000, 'description' => 'What work shared with another picked option still costs, in basis points: 4000 = 40%.'],
            'credit_cap_bp' => self::int() + ['minimum' => 0, 'maximum' => 10000, 'description' => 'The most a credit from earlier paid work may take off an option: 6000 = 60%.'],
            'care_bp' => self::int(true) + ['minimum' => 0, 'maximum' => 10000, 'description' => 'Yearly care as a share of the build price, or null for none.'],
        ];
        $linked = ['type' => 'array', 'items' => self::object(['option_id' => self::int(), 'key' => self::str()], ['option_id', 'key'])];
        $draftFields = [
            'name' => $text('The option\'s name.'),
            'summary' => $text('One or two lines on what it is.'),
            'includes' => $text('What it includes.'),
            'excludes' => $text('What it does not include.'),
            'limits' => $text('Its accepted limits. Anything not written is a change request.'),
            'pricing' => self::str() + ['description' => '`hours` (hours × the rate) or `fixed`.'],
            'default_minutes' => self::int() + ['minimum' => 0, 'description' => 'Its default time in minutes, such as 1800 for 30 hours.'],
            'fixed_price_minor' => self::int(true) + ['description' => 'For a fixed price: the price in the catalog currency\'s smallest unit.'],
            'feature_key' => self::str(true) + ['description' => 'Work shared with other options that have the same key; charged once in a proposal.'],
            'always_included' => self::bool() + ['description' => 'True when every proposal from this catalog has it.'],
            'requires' => ['type' => 'array', 'items' => self::int(), 'description' => 'Ids of options it needs; picking it adds them.'],
            'replaces' => ['type' => 'array', 'items' => self::int(), 'description' => 'Ids of options it can\'t be picked with.'],
            'costs' => ['type' => 'array', 'description' => 'The running costs it triggers.', 'items' => self::object([
                'price_entry_id' => self::int() + ['description' => 'An entry of the price book.'],
                'quantity' => self::int() + ['description' => 'How many units, 1 by default.'],
                'quantity_note' => $text('What the quantity means, such as "per 1,000 messages a month".'),
            ], ['price_entry_id'])],
        ];
        $priceFields = [
            'provider' => self::str() + ['maxLength' => 120, 'description' => 'The company, such as Hostinger.'],
            'item' => $text('What is bought, such as "KVM 2 server".'),
            'unit' => self::str() + ['description' => '`month`, `year`, `once`, `per_1000` or `per_unit`.'],
            'price_minor' => self::int(true) + ['description' => 'The price in the currency\'s smallest unit, or null when not known yet (a person fills it in; never a guess).'],
            'currency' => self::str() + ['description' => 'Three letters, such as USD.'],
            'free_quantity' => self::int(true) + ['description' => 'How much is free each period, if any.'],
            'free_unit' => self::str() + ['maxLength' => 40, 'description' => 'What the free amount counts, such as "map loads".'],
            'intro_months' => self::int(true) + ['description' => 'How many months the price is introductory.'],
            'renewal_price_minor' => self::int(true) + ['description' => 'The price after the introductory months.'],
            'tier_group' => self::str(true) + ['description' => 'A key shared by the sizes of one product, to pick the smallest that fits.'],
            'capacity' => self::int(true) + ['description' => 'This size\'s capacity, such as 8 for 8 GB.'],
            'capacity_unit' => self::str() + ['maxLength' => 40, 'description' => 'What capacity counts, such as "GB RAM".'],
            'source_url' => self::str() + ['maxLength' => 1000, 'description' => 'The web address the price was read from.'],
            'checked_on' => self::str(true) + ['format' => 'date', 'description' => 'The day it was checked, YYYY-MM-DD.'],
            'note' => self::str() + ['maxLength' => 1000, 'description' => 'Anything worth knowing about this price, such as how it is billed.'],
        ];

        return self::proposalComponents($names, $text) + self::publicComponents($names) + [
            'ProposalCatalog' => self::object([
                'id' => self::int(), 'name' => self::str(), 'names' => $names, 'currency' => self::str(),
                'archived_at' => self::str(true),
                'option_count' => self::int() + ['description' => 'On the list: its options that are not archived.'],
                'groups' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalGroup'), 'description' => 'On a single catalog.'],
                'options' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalOption'), 'description' => 'On a single catalog.'],
                'templates' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalTemplate'), 'description' => 'On a single catalog.'],
            ] + $rules, ['id', 'name', 'names', 'currency', 'round_to_minor', 'reuse_share_bp', 'credit_cap_bp', 'care_bp', 'archived_at']),
            'ProposalCatalogRequest' => self::object(['name' => $text('The catalog\'s name.'), 'currency' => self::str() + ['description' => 'Three letters; the workspace\'s when left out. It can\'t change later.']] + $rules, ['name']),
            'ProposalCatalogUpdateRequest' => self::object(['name' => $text('The catalog\'s name.'), 'archived' => $archived] + $rules, []),
            'ProposalGroup' => self::object([
                'id' => self::int(), 'catalog_id' => self::int(), 'key' => self::str(), 'name' => self::str(), 'names' => $names, 'description' => $names,
                'position' => self::int(), 'is_phase' => self::bool() + ['description' => 'True: sold as its own contract.'], 'colour' => self::str(true), 'archived_at' => self::str(true),
            ], ['id', 'catalog_id', 'key', 'name', 'names', 'position', 'is_phase', 'archived_at']),
            'ProposalGroupRequest' => self::object([
                'key' => self::str() + ['maxLength' => 60, 'description' => 'A short key: lowercase letters, digits, dots, dashes or underscores.'],
                'name' => $text('The group\'s name.'), 'description' => $text('A line on what is in it.'),
                'is_phase' => self::bool() + ['description' => 'True for a phase sold as its own contract.'],
                'colour' => self::str(true) + ['description' => 'A colour token\'s name, such as teal.'],
            ], ['key', 'name']),
            'ProposalGroupUpdateRequest' => self::object([
                'name' => $text('The group\'s name.'), 'description' => $text('A line on what is in it.'), 'is_phase' => self::bool() + ['description' => 'True for a phase sold as its own contract.'],
                'colour' => self::str(true) + ['description' => 'A colour token name, such as teal.'], 'position' => self::int() + ['description' => 'Its place among the groups, from 0.'], 'archived' => $archived,
            ], []),
            'ProposalOption' => self::object([
                'id' => self::int(), 'catalog_id' => self::int(), 'key' => self::str(), 'group_id' => self::int(), 'position' => self::int(),
                'current_version_id' => self::int(true), 'archived_at' => self::str(true),
                'current' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalOptionVersion')], 'description' => 'The published version new proposals use.'],
                'draft_version' => self::int(true) + ['description' => 'In a catalog: the number of the draft waiting, if any.'],
                'draft' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalOptionVersion')], 'description' => 'Its draft, if one waits.'],
                'versions' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalOptionVersion'), 'description' => 'On a single option: every published version, newest first.'],
            ], ['id', 'catalog_id', 'key', 'group_id', 'position', 'current_version_id', 'archived_at']),
            'ProposalOptionRequest' => self::object([
                'key' => self::str() + ['maxLength' => 60, 'description' => 'A short, stable key, such as `android`.'],
                'group_id' => self::int() + ['description' => 'The group (phase or heading) it sits in.'],
            ] + $draftFields, ['key', 'group_id', 'name']),
            'ProposalOptionUpdateRequest' => self::object(['group_id' => self::int() + ['description' => 'The group (phase or heading) to move it to.'], 'position' => self::int() + ['description' => 'Its place in its group, from 0.'], 'archived' => $archived], []),
            'ProposalDraftRequest' => self::object($draftFields, []),
            'ProposalPublishRequest' => self::object(['note' => self::str() + ['maxLength' => 500, 'description' => 'One line on what changed, such as "Calibrated from 5 projects".']], []),
            'ProposalOptionVersion' => self::object([
                'id' => self::int(), 'option_id' => self::int(), 'version' => self::int(),
                'name' => self::str(), 'names' => $names, 'summary' => $names, 'includes' => $names, 'excludes' => $names, 'limits' => $names,
                'pricing' => self::str(), 'default_minutes' => self::int(), 'fixed_price_minor' => self::int(true), 'feature_key' => self::str(true),
                'always_included' => self::bool(), 'requires' => $linked, 'replaces' => $linked,
                'costs' => ['type' => 'array', 'items' => self::object([
                    'price_entry_id' => self::int(), 'provider' => self::str(), 'item' => self::str(), 'quantity' => self::int(), 'quantity_note' => $names,
                ], ['price_entry_id', 'provider', 'item', 'quantity'])],
                'published_at' => self::str(true) + ['description' => 'Null for a draft; once set, the version never changes.'],
                'published_by_profile_id' => self::int(true), 'note' => self::str(), 'agent_id' => self::int(true),
            ], ['id', 'option_id', 'version', 'name', 'names', 'pricing', 'default_minutes', 'always_included', 'requires', 'replaces', 'costs', 'published_at']),
            'ProposalTemplate' => self::object([
                'id' => self::int(), 'catalog_id' => self::int(), 'name' => self::str(), 'names' => $names, 'description' => $names,
                'picks' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'minutes' => self::int(true)], ['key'])],
                'terms' => $names, 'payment_terms' => $names, 'valid_days' => self::int(), 'deposit_bp' => self::deposit(), 'cost_inputs' => self::costInputs(),
                'questions' => self::questions($names), 'position' => self::int(), 'archived_at' => self::str(true),
            ], ['id', 'catalog_id', 'name', 'names', 'picks', 'valid_days', 'deposit_bp', 'cost_inputs', 'questions', 'archived_at']),
            'ProposalSetup' => self::object([
                'id' => self::int(), 'title' => self::str(), 'template_id' => self::int(), 'template_names' => $names, 'contact_id' => self::int(), 'contact_name' => self::str(),
                'contact_email' => self::str(), 'deal_id' => self::int(true), 'deal_title' => self::str(true), 'language' => self::str() + ['enum' => ['en', 'ar', 'both']],
                'status' => self::str() + ['enum' => ['waiting', 'expired', 'withdrawn', 'answered']], 'expires_at' => self::str(), 'proposal_id' => self::int(true) + ['description' => 'The draft the answers made.'],
                'created_by_name' => self::str(true), 'created_at' => self::str(),
            ], ['id', 'title', 'template_id', 'template_names', 'contact_id', 'contact_name', 'contact_email', 'deal_id', 'deal_title', 'language', 'status', 'expires_at', 'proposal_id', 'created_by_name', 'created_at']),
            'ProposalSetupRequest' => self::object([
                'template_id' => self::int() + ['description' => 'A template with questions.'], 'contact_id' => self::int() + ['description' => 'The customer: a contact, a person or a company.'],
                'deal_id' => self::int(true) + ['description' => 'The deal it belongs to; its customer is used when none is given.'], 'title' => self::str() + ['maxLength' => 200, 'description' => 'What the proposal is for.'],
                'language' => self::str() + ['enum' => ['en', 'ar', 'both'], 'description' => 'The language of the questions and the proposal: en, ar, or both side by side on the PDF.'], 'email' => self::bool() + ['description' => 'Email the link to the customer; true by default.'],
            ], ['template_id']),
            'ProposalSetupLinkRequest' => self::object(['email' => self::bool() + ['description' => 'Email the new link to the customer; false by default.']], []),
            'ProposalTemplateRequest' => self::object(self::templateFields($text), ['name']),
            'ProposalTemplateUpdateRequest' => self::object(self::templateFields($text) + ['archived' => $archived], []),
            'ProposalPriceEntry' => self::object([
                'id' => self::int(), 'items' => $names,
                'checked_days_ago' => self::int(true), 'checked_by_profile_id' => self::int(true),
                'stale' => self::bool() + ['description' => 'Checked more than 90 days ago, or never.'],
                'missing_price' => self::bool() + ['description' => 'No price yet: a person fills it in.'],
                'used_by' => self::int() + ['description' => 'How many options\' current versions use it.'],
                'archived_at' => self::str(true),
            ] + array_merge($priceFields, ['item' => self::str()]), ['id', 'provider', 'item', 'items', 'unit', 'price_minor', 'currency', 'source_url', 'checked_on', 'stale', 'missing_price', 'used_by']),
            'ProposalPriceEntryRequest' => self::object($priceFields, ['provider', 'item', 'currency']),
            'ProposalPriceEntryUpdateRequest' => self::object($priceFields + ['archived' => $archived], []),
            'ProposalOptionImportCheckRequest' => self::object([
                'mapping' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'nullable' => true], 'description' => 'Column index => target key from `targets`, such as `{"0": "key", "1": "name"}`. `key` is needed.'],
                'catalog_id' => self::int(true) + ['description' => 'The catalog for rows that name none.'],
                'new_groups' => self::str() + ['enum' => ['phase', 'heading'], 'description' => 'What a phase or heading the catalog doesn\'t have becomes; `phase` by default.'],
            ], ['mapping']),
            'ProposalOptionImportListItem' => self::object([
                'id' => self::int(), 'file_name' => self::str(), 'status' => self::str(),
                'summary' => ['type' => 'object', 'nullable' => true, 'properties' => ['create' => self::int(), 'update' => self::int(), 'skip' => self::int()]],
                'created_by_profile_id' => self::int(true), 'imported_at' => self::str(true), 'undo_until' => self::str(true), 'can_undo' => self::bool(), 'created_at' => self::str(),
            ], ['id', 'file_name', 'status']),
            'ProposalOptionImport' => self::object([
                'id' => self::int(), 'file_name' => self::str(),
                'status' => self::str() + ['enum' => ['uploaded', 'checked', 'imported', 'undone']],
                'row_count' => self::int(),
                'columns' => ['type' => 'array', 'items' => self::object([
                    'index' => self::int(), 'header' => self::str(), 'examples' => ['type' => 'array', 'items' => self::str()], 'empty' => self::bool(),
                    'suggestion' => ['type' => 'object', 'nullable' => true, 'properties' => ['target' => self::str(), 'confidence' => self::str()]],
                ], ['index', 'header'])],
                'targets' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'label' => self::str()], ['key', 'label'])],
                'options' => ['type' => 'object', 'nullable' => true],
                'summary' => ['type' => 'object', 'nullable' => true, 'description' => 'Counts, and up to 200 rows with what each does and why.'],
                'imported_at' => self::str(true), 'undone_at' => self::str(true), 'undo_until' => self::str(true), 'can_undo' => self::bool(), 'created_at' => self::str(),
            ], ['id', 'file_name', 'status', 'row_count', 'columns', 'targets', 'can_undo']),
            'ProposalPriceCheck' => self::object([
                'id' => self::int(), 'old_price_minor' => self::int(true), 'new_price_minor' => self::int(true),
                'old_renewal_price_minor' => self::int(true), 'new_renewal_price_minor' => self::int(true), 'currency' => self::str(),
                'source_url' => self::str(), 'checked_on' => self::str(true), 'checked_by_profile_id' => self::int(true), 'checked_by_name' => self::str(true),
                'agent_id' => self::int(true), 'created_at' => self::str(),
            ], ['id', 'new_price_minor', 'currency', 'source_url', 'checked_on', 'created_at']),
        ];
    }

    /**
     * The customer's page, without an account: the link is the key.
     *
     * @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}>
     */
    public static function publicRoutes(): array
    {
        $gone = [404 => self::error('This link is not valid any more'), 429 => self::error('Too many requests; Retry-After says when to try again')];
        $token = ['name' => 'token', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'From the link the business sent.'];
        $public = static fn (string $method, string $path, array $schema): array => [
            'method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => null, 'schema' => $schema + ['tags' => ['proposals']],
        ];
        $page = [200 => self::json('The proposal', self::data(SchemaBuilder::ref('PublicProposal')))];
        $base = '/api/public/proposals/{token:[a-f0-9]{64}}';

        return [
            $public('GET', $base, ['summary' => 'The customer\'s proposal, by the link the business sent (public)', 'parameters' => [$token], 'responses' => $page + $gone]),
            $public('GET', $base . '/pdf', [
                'summary' => 'The PDF of the customer\'s proposal (public)', 'parameters' => [$token],
                'responses' => [200 => ['description' => 'The PDF', 'content' => ['application/pdf' => ['schema' => ['type' => 'string', 'format' => 'binary']]]]] + $gone,
            ]),
            $public('POST', $base . '/phases/{phaseId:\d+}/accept', [
                'summary' => 'Accept a phase of a proposal (public)',
                'description' => 'Keeps the name, the words ticked, the time, and hashes of the address, the PDF and the content, sealed.',
                'parameters' => [$token], 'request' => 'PublicProposalAccept',
                'responses' => $page + $gone + [409 => self::error('Already answered, expired or withdrawn'), 422 => self::error('The name, the tick or the signature is missing')],
            ]),
            $public('POST', $base . '/phases/{phaseId:\d+}/decline', [
                'summary' => 'Decline a phase of a proposal (public)', 'parameters' => [$token], 'request' => 'PublicProposalDecline',
                'responses' => $page + $gone + [409 => self::error('Already answered, expired or withdrawn')],
            ]),
            $public('GET', '/api/public/proposal-questions/{token:[a-f0-9]{64}}', [
                'summary' => 'The questions a business asks before a proposal, by its link (public)', 'parameters' => [$token],
                'responses' => [200 => self::json('The questions', self::data(SchemaBuilder::ref('PublicProposalQuestions')))] + $gone,
            ]),
            $public('POST', '/api/public/proposal-questions/{token:[a-f0-9]{64}}', [
                'summary' => 'Answer the questions a business asks before a proposal (public)',
                'description' => 'Once. The answers make a draft for the business; nothing is ordered.',
                'parameters' => [$token], 'request' => 'PublicProposalQuestionsAnswer',
                'responses' => [200 => self::json('Answered', self::data(SchemaBuilder::ref('PublicProposalQuestions')))] + $gone
                    + [409 => self::error('`answered` already, or `questions_changed` since they were opened'), 422 => self::error('The name or a needed answer is missing')],
            ]),
            $public('GET', '/api/public/proposal-scopes/{token:[a-f0-9]{64}}', [
                'summary' => 'What a proposal includes, by the QR on its PDF (public)', 'description' => 'Only the scope: no prices and nothing about the customer.', 'parameters' => [$token],
                'responses' => [200 => self::json('The scope', self::data(SchemaBuilder::ref('PublicProposalScope')))] + $gone,
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $names
     * @return array<string, array<string, mixed>>
     */
    private static function publicComponents(array $names): array
    {
        $workspace = self::object(['name' => self::str(), 'brand' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true]], ['name', 'brand']);
        $both = self::object(['en' => self::str(), 'ar' => self::str()], ['en', 'ar']);
        $scope = ['names' => $names, 'summary' => $names, 'includes' => $names, 'excludes' => $names, 'limits' => $names];
        $option = self::object($scope + [
            'minutes' => self::int(true), 'list_price_minor' => self::int(), 'reuse_minor' => self::int(), 'credit_minor' => self::int(), 'price_minor' => self::int(),
        ], array_merge(array_keys($scope), ['minutes', 'list_price_minor', 'reuse_minor', 'credit_minor', 'price_minor']));
        $total = self::object(['key' => self::str(), 'en' => self::str(), 'ar' => self::str(), 'minor' => self::int()], ['key', 'en', 'ar', 'minor']);
        $totals = ['type' => 'array', 'items' => $total, 'description' => 'In the order they show, without those that are nothing.'];
        $head = ['number' => self::str(), 'title' => self::str(), 'status' => self::str(), 'language' => self::str() + ['enum' => ['en', 'ar', 'both']], 'sent_at' => self::str(true)];

        $asked = self::object([
            'key' => self::str(), 'text' => $names, 'hint' => $names, 'kind' => self::str() + ['enum' => ['one', 'several']], 'required' => self::bool(), 'animation' => self::str(true),
            'answers' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'text' => $names, 'hint' => $names], ['key', 'text', 'hint'])],
        ], ['key', 'text', 'hint', 'kind', 'required', 'animation', 'answers']);

        return [
            'PublicProposalQuestions' => self::object([
                'status' => self::str() + ['enum' => ['open', 'answered']], 'title' => self::str(), 'language' => self::str() + ['enum' => ['en', 'ar', 'both']], 'contact_name' => self::str(),
                'expires_at' => self::str(), 'version' => self::str() + ['description' => 'Send it back with the answers.'],
                'questions' => ['type' => 'array', 'items' => $asked, 'description' => 'Empty once answered.'], 'workspace' => $workspace,
            ], ['status', 'title', 'language', 'contact_name', 'expires_at', 'version', 'questions', 'workspace']),
            'PublicProposalQuestionsAnswer' => self::object([
                'version' => self::str(), 'answers' => self::answers(), 'name' => self::str() + ['maxLength' => 200, 'description' => 'Who answered.'],
                'note' => self::str() + ['maxLength' => 1000, 'description' => 'Anything else they want to say.'],
            ], ['version', 'answers', 'name']),
            'PublicProposal' => self::object($head + [
                'customer' => self::str(), 'contact_name' => self::str(), 'currency' => self::str(), 'valid_until' => self::str() + ['format' => 'date'], 'ask_signature' => self::bool(),
                'phases' => ['type' => 'array', 'items' => self::object([
                    'id' => self::int(), 'names' => $names, 'status' => self::str() + ['description' => '`sent` can be answered; `accepted`, `declined`, `expired` or `cancelled` can\'t.'],
                    'totals' => $totals, 'options' => ['type' => 'array', 'items' => $option], 'decided_by_name' => self::str(), 'decided_at' => self::str(true),
                ], ['id', 'names', 'status', 'totals', 'options', 'decided_by_name', 'decided_at'])],
                'totals' => $totals,
                'running_costs' => ['type' => 'array', 'items' => self::object([
                    'provider' => self::str(), 'items' => $names, 'price' => $both, 'source_url' => self::str(), 'checked_on' => self::str(true),
                    'moves' => ['type' => 'array', 'items' => self::object(['month' => self::int(), 'items' => $names], ['month', 'items']), 'description' => 'The months it moves to a larger size.'],
                ], ['provider', 'items', 'price', 'source_url', 'checked_on', 'moves'])],
                'cost_plan' => self::costPlan(),
                'terms' => ['type' => 'array', 'items' => $both], 'has_pdf' => self::bool(), 'workspace' => $workspace,
            ], array_merge(array_keys($head), ['customer', 'contact_name', 'currency', 'valid_until', 'ask_signature', 'phases', 'totals', 'running_costs', 'cost_plan', 'terms', 'has_pdf'])),
            'PublicProposalScope' => self::object($head + [
                'phases' => ['type' => 'array', 'items' => self::object([
                    'id' => self::int(), 'names' => $names, 'options' => ['type' => 'array', 'items' => self::object($scope, array_keys($scope))],
                ], ['id', 'names', 'options'])],
                'workspace' => $workspace,
            ], array_merge(array_keys($head), ['phases'])),
            'PublicProposalAccept' => self::object([
                'name' => self::str() + ['maxLength' => 200, 'description' => 'The customer\'s name, typed.'],
                'agreed' => self::bool() + ['description' => 'True: they ticked that they accept the phase and its scope.'],
                'language' => self::str() + ['enum' => ['en', 'ar'], 'description' => 'The language they read it in.'],
                'signature' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'The drawn strokes, `{width, height, strokes}`, when the proposal asks for a signature.'],
            ], ['name', 'agreed']),
            'PublicProposalDecline' => self::object([
                'name' => self::str() + ['maxLength' => 200, 'description' => 'The customer\'s name, if they give it.'],
                'reason' => self::str() + ['maxLength' => 1000, 'description' => 'Why, if they say.'],
            ], []),
            'ProposalEvidence' => self::object([
                'evidence' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'As it was sealed; null for an answer recorded without it.'],
                'sealed' => self::bool(), 'seal_valid' => self::bool(), 'seal_key_id' => self::str(true),
                'content_unchanged' => ['type' => 'boolean', 'nullable' => true, 'description' => 'Whether the phase still reads as it did when it was accepted.'],
                'scan' => ['type' => 'object', 'nullable' => true, 'properties' => ['filename' => self::str(), 'content_type' => self::str(), 'byte_size' => self::int()]],
            ], ['evidence', 'sealed', 'seal_valid', 'seal_key_id', 'content_unchanged', 'scan']),
        ];
    }

    /**
     * @param array<string, mixed> $names
     * @param \Closure(string): array<string, mixed> $text
     * @return array<string, array<string, mixed>>
     */
    private static function proposalComponents(array $names, \Closure $text): array
    {
        $sums = [];
        foreach ([
            'built_alone_minor' => 'Every option at its full price.', 'reuse_minor' => 'Taken off for work shared between options.',
            'credit_minor' => 'Taken off for earlier work the customer paid for.', 'build_minor' => 'What the options cost.', 'care_minor' => 'The first year of care.',
            'net_minor' => 'The price before tax.', 'tax_minor' => 'Sales tax.', 'total_minor' => 'The total with tax.',
        ] as $name => $what) {
            $sums[$name] = self::int() + ['description' => $what];
        }
        $totals = self::object($sums, array_keys($sums));
        $head = [
            'id' => self::int(), 'number' => self::str(true) + ['description' => 'Such as PRP-0042; null until it goes out.'], 'title' => self::str(),
            'status' => self::str() + ['enum' => ['draft', 'waiting_approval', 'sent', 'partly_accepted', 'accepted', 'declined', 'expired', 'cancelled']],
            'catalog_id' => self::int(), 'contact_id' => self::int(), 'contact_name' => self::str(), 'company_id' => self::int(true), 'company_name' => self::str(true),
            'deal_id' => self::int(true), 'currency' => self::str(), 'total_minor' => self::int() + ['description' => 'With tax, in the currency\'s smallest unit.'],
            'language' => self::str() + ['enum' => ['en', 'ar', 'both']], 'valid_until' => self::str() + ['format' => 'date'],
            'ask_signature' => self::bool() + ['description' => 'Accepting online needs a drawn signature.'], 'document_id' => self::int(true) + ['description' => 'The PDF it went out as.'],
            'created_by_profile_id' => self::int(true), 'created_by_name' => self::str(true), 'agent_id' => self::int(true), 'on_behalf_of_profile_id' => self::int(true),
            'submitted_at' => self::str(true), 'sent_at' => self::str(true), 'cancelled_at' => self::str(true), 'created_at' => self::str(), 'updated_at' => self::str(),
        ];
        $needed = ['id', 'number', 'title', 'status', 'catalog_id', 'contact_id', 'contact_name', 'company_id', 'company_name', 'deal_id', 'currency', 'total_minor', 'language', 'valid_until', 'ask_signature', 'document_id', 'created_by_name', 'sent_at', 'created_at', 'updated_at'];
        $details = [
            'title' => self::str() + ['maxLength' => 200, 'description' => 'What it is for, such as "Ordering app".'],
            'contact_id' => self::int() + ['description' => 'The customer: a contact, a person or a company.'],
            'deal_id' => self::int(true) + ['description' => 'The deal it belongs to; its customer is used when none is given.'],
            'language' => self::str() + ['enum' => ['en', 'ar', 'both'], 'description' => 'The customer\'s language, or both side by side.'],
            'valid_until' => self::str() + ['format' => 'date', 'description' => 'The last day it can be accepted, YYYY-MM-DD.'],
            'ask_signature' => self::bool() + ['description' => 'Ask for a drawn signature when a phase is accepted online.'],
        ];
        $minutes = self::int() + ['minimum' => 1, 'description' => 'Its time for this customer in minutes, when not the usual.'];
        $why = self::str() + ['maxLength' => 300, 'description' => 'Why the hours differ; needed when they do.'];

        return [
            'ProposalSummary' => self::object($head + ['phase_count' => self::int(), 'accepted_count' => self::int()], array_merge($needed, ['phase_count', 'accepted_count'])),
            'Proposal' => self::object($head + [
                'catalog_name' => self::str(), 'catalog_names' => $names, 'deal_title' => self::str(true), 'contact_email' => self::str(),
                'template_id' => self::int(true), 'cloned_from_id' => self::int(true), 'rate_id' => self::int(true),
                'rate_minor' => self::int(true) + ['description' => 'The hourly rate it is priced at.'],
                'rules' => self::object(['round_to_minor' => self::int(), 'reuse_share_bp' => self::int(), 'credit_cap_bp' => self::int(), 'care_bp' => self::int(true)], []),
                'tax_category' => self::str(), 'tax_bp' => self::int() + ['description' => 'Sales tax in basis points: 1600 = 16%.'],
                'tax_over' => self::bool() + ['description' => 'For a draft: its tax is archived or not valid today, so its total has none and it can\'t go out before another is chosen.'],
                'tax_rates' => ['type' => 'array', 'items' => SchemaBuilder::ref('InventoryTaxRate'), 'description' => 'For a draft: the sales taxes to choose from, as `tax_category`.'],
                'terms' => $names, 'payment_terms' => $names, 'notes' => self::str() + ['description' => 'For the team; the customer never sees them.'],
                'items' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalItem')],
                'contracts' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalContract'), 'description' => 'One per phase; a single one when no phase is picked.'],
                'totals' => $totals,
                'running_costs' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProposalRunningCost'), 'description' => 'What the customer pays the providers; not in the total.'],
                'cost_inputs' => self::costInputs(), 'cost_plan' => self::costPlan(), 'deposit_bp' => self::deposit(),
                'change_of' => ['type' => 'object', 'nullable' => true, 'properties' => ['id' => self::int(), 'number' => self::str(), 'title' => self::str()], 'description' => 'The accepted proposal this is a change request to.'],
                'setup' => ['nullable' => true, 'allOf' => [self::object([
                    'answered_by' => self::str(true) + ['description' => 'The customer\'s name when they answered from a link; null when the team did.'], 'note' => self::str(),
                    'questions' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'text' => $names, 'answers' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'text' => $names], ['key', 'text'])]], ['key', 'text', 'answers'])],
                    'skipped' => ['type' => 'array', 'items' => self::str(), 'description' => 'Options an answer asked for that couldn\'t be added.'],
                ], ['answered_by', 'note', 'questions', 'skipped'])], 'description' => 'The questions it was started from, as they were worded, with the answers.'],
                'outdated' => self::object(['rate' => self::bool(), 'versions' => self::int()], ['rate', 'versions']) + ['description' => 'For a draft: whether a newer rate is approved, and how many options have a newer version.'],
                'problems' => ['type' => 'array', 'items' => self::object(['code' => self::str(), 'message' => self::str()], ['code', 'message']), 'description' => 'For a draft: what stops it from going out.'],
                'ready_to_send' => self::bool() + ['description' => 'True when it waited for approval and has it.'],
                'sent_back' => self::bool() + ['description' => 'True when an approver sent a phase back.'],
            ], array_merge($needed, ['catalog_name', 'catalog_names', 'deal_title', 'contact_email', 'rate_minor', 'tax_category', 'tax_bp', 'tax_over', 'tax_rates', 'terms', 'payment_terms', 'notes', 'items', 'contracts', 'totals', 'running_costs', 'cost_inputs', 'cost_plan', 'deposit_bp', 'change_of', 'setup', 'outdated', 'problems', 'ready_to_send', 'sent_back'])),
            'ProposalItem' => self::object([
                'id' => self::int(), 'option_id' => self::int(), 'key' => self::str(), 'option_version_id' => self::int(), 'version' => SchemaBuilder::ref('ProposalOptionVersion'),
                'group_id' => self::int(true), 'group_names' => $names, 'contract' => self::int() + ['description' => 'The `key` of the contract it belongs to.'],
                'default_minutes' => self::int(), 'minutes' => self::int(), 'adjusted' => self::bool(), 'adjust_reason' => self::str(),
                'credit_removed_reason' => self::str(true), 'added_by_rule' => self::str(true) + ['description' => '`requires` when another option needs it, `always` when every proposal has it, null when picked.'],
                'newer_version' => self::bool(), 'list_price_minor' => self::int(), 'reuse_of_item_id' => self::int(true) + ['description' => 'The item whose work it shares.'],
                'reuse_minor' => self::int(), 'credit_minor' => self::int(), 'price_minor' => self::int() + ['description' => 'What the customer pays for it, before tax.'],
                'credit' => ['type' => 'object', 'nullable' => true, 'properties' => ['source_item_id' => self::int(), 'proposal_id' => self::int(), 'number' => self::str()], 'description' => 'The earlier paid work its credit comes from.'],
            ], ['id', 'option_id', 'key', 'version', 'group_id', 'group_names', 'contract', 'default_minutes', 'minutes', 'adjusted', 'adjust_reason', 'credit_removed_reason', 'added_by_rule', 'newer_version', 'list_price_minor', 'reuse_of_item_id', 'reuse_minor', 'credit_minor', 'price_minor', 'credit']),
            'ProposalContract' => self::object([
                'key' => self::int(), 'phase_id' => self::int(true) + ['description' => 'For recording a decision; null until it is sent.'], 'group_id' => self::int(true), 'names' => $names,
                'totals' => $totals, 'quote_id' => self::int(true), 'quote_number' => self::str(true),
                'status' => self::str() + ['description' => '`draft`, `waiting_approval`, `ready`, `sent`, `accepted`, `declined`, `expired` or `cancelled`.'],
                'decided_by_name' => self::str(), 'decided_at' => self::str(true), 'decided_online' => self::bool(), 'decline_reason' => self::str(),
                'annex_document_id' => self::int(true) + ['description' => 'The PDF with its scope, as it was accepted.'], 'delivered_at' => self::str(true),
            ], ['key', 'phase_id', 'group_id', 'names', 'totals', 'quote_id', 'quote_number', 'status', 'decided_by_name', 'decided_at', 'decided_online', 'decline_reason', 'annex_document_id', 'delivered_at']),
            'ProposalRunningCost' => self::object([
                'price_entry_id' => self::int(), 'provider' => self::str(), 'items' => $names, 'unit' => self::str(), 'quantity' => self::int(),
                'quantity_notes' => ['type' => 'array', 'items' => $names], 'price_minor' => self::int(true), 'currency' => self::str(), 'free_quantity' => self::int(true), 'free_unit' => self::str(),
                'intro_months' => self::int(true), 'renewal_price_minor' => self::int(true), 'source_url' => self::str(), 'checked_on' => self::str(true),
                'stale' => self::bool(), 'missing_price' => self::bool(), 'provider_quoted' => self::bool() + ['description' => 'Printed as "Quoted by the provider".'],
                'options' => ['type' => 'array', 'items' => $names, 'description' => 'The options that need it.'],
                'tier_group' => self::str(true) + ['description' => 'The product whose sizes it is picked from.'], 'capacity' => self::int(true) + ['description' => 'What its size holds.'],
                'capacity_unit' => self::str() + ['description' => 'What is counted, such as users.'],
                'months' => ['type' => 'array', 'nullable' => true, 'items' => self::int(), 'description' => 'What it costs in each of the first 24 months; null without a price.'],
                'first_24_minor' => self::int(true), 'yearly_after_minor' => self::int(true) + ['description' => 'A year\'s cost after that.'],
                'moves' => ['type' => 'array', 'description' => 'The months it moves to a larger size as it grows.', 'items' => self::object([
                    'month' => self::int(), 'price_entry_id' => self::int(), 'items' => $names, 'capacity' => self::int(true),
                ], ['month', 'price_entry_id', 'items', 'capacity'])],
                'too_small' => self::bool() + ['description' => 'No size in the price book is large enough.'],
            ], ['price_entry_id', 'provider', 'items', 'unit', 'quantity', 'quantity_notes', 'price_minor', 'currency', 'free_quantity', 'free_unit', 'intro_months', 'renewal_price_minor', 'source_url', 'checked_on', 'stale', 'missing_price', 'provider_quoted', 'options', 'tier_group', 'capacity', 'capacity_unit', 'months', 'first_24_minor', 'yearly_after_minor', 'moves', 'too_small']),
            'ProposalRate' => self::object([
                'id' => self::int(), 'catalog_id' => self::int(), 'rate_minor' => self::int() + ['description' => 'An hour\'s price in the currency\'s smallest unit.'], 'currency' => self::str(),
                'status' => self::str() + ['enum' => ['proposed', 'approved', 'replaced', 'dismissed']], 'note' => self::str(), 'approved_by_profile_id' => self::int(true), 'approved_by_name' => self::str(true), 'approved_at' => self::str(true),
                'worked_out' => self::bool() + ['description' => 'Made from costs and hours, not typed.'], 'estimated' => self::bool() + ['description' => 'Its hours are a typed estimate, not logged time.'],
                'period_from' => self::str(true) + ['format' => 'date'], 'period_to' => self::str(true) + ['format' => 'date'],
            ], ['id', 'catalog_id', 'rate_minor', 'currency', 'status', 'note', 'approved_by_name', 'approved_at', 'worked_out', 'estimated', 'period_from', 'period_to']),
            'ProposalCreateRequest' => self::object([
                'template_id' => self::int() + ['description' => 'Start from this template.'],
                'answers' => self::answers(),
                'from_proposal_id' => self::int() + ['description' => 'Start from this earlier proposal.'],
                'change_request' => self::bool() + ['description' => 'A change to the accepted `from_proposal_id`: its customer and deal, and no options yet.'],
                'catalog_id' => self::int() + ['description' => 'Start blank from this catalog.'],
            ] + $details + ['idempotency_key' => self::str() + ['maxLength' => 128, 'description' => 'The same key answers the same draft.']], []),
            'ProposalUpdateRequest' => self::object($details + [
                'terms' => $text('The terms printed on it.'), 'payment_terms' => $text('How it is paid.'),
                'notes' => self::str() + ['maxLength' => 2000, 'description' => 'For the team; the customer never sees them.'],
                'tax_category' => self::str() + ['description' => 'The sales tax category, `standard` by default.'],
                'provider_quoted' => ['type' => 'array', 'items' => self::int(), 'description' => 'Price book entries printed as "Quoted by the provider" instead of a price.'],
                'deposit_bp' => self::deposit(), 'cost_inputs' => self::costInputs(),
            ], []),
            'ProposalItemRequest' => self::object(['option_id' => self::int() + ['description' => 'A published option of its catalog.'], 'minutes' => $minutes, 'adjust_reason' => $why], ['option_id']),
            'ProposalItemUpdateRequest' => self::object([
                'minutes' => $minutes, 'adjust_reason' => $why,
                'credit_removed_reason' => self::str(true) + ['maxLength' => 300, 'description' => 'Why its credit is left out; null to bring it back.'],
            ], []),
            'ProposalRefreshRequest' => self::object([
                'rate' => self::bool() + ['description' => 'Move to the approved rate; true by default.'], 'versions' => self::bool() + ['description' => 'Move to the options\' current versions; true by default.'],
            ], []),
            'ProposalSendRequest' => self::object(['email' => self::bool() + ['description' => 'Email the customer their link; true by default.'], 'confirm_stale' => self::bool() + ['description' => 'True to send with provider prices checked more than 90 days ago.']], []),
            'ProposalDecisionRequest' => self::object([
                'accepted' => self::bool() + ['description' => 'True when they accepted the phase, false when they declined.'],
                'name' => self::str() + ['maxLength' => 200, 'description' => 'Who accepted, by name; needed when accepted.'],
                'reason' => self::str() + ['maxLength' => 1000, 'description' => 'Why they declined, if they said.'],
            ], ['accepted']),
            'ProposalRateWorking' => self::object([
                'catalog_id' => self::int(), 'currency' => self::str(), 'books_currency' => self::str(),
                'period_from' => self::str() + ['format' => 'date'], 'period_to' => self::str() + ['format' => 'date'],
                'accounts' => ['type' => 'array', 'items' => self::object([
                    'account_id' => self::int(), 'code' => self::str(), 'name' => self::str(), 'names' => $names,
                    'kind' => self::str() + ['enum' => ['running_costs', 'cost_of_sales']], 'amount_minor' => self::int(), 'included' => self::bool(),
                ], ['account_id', 'code', 'name', 'names', 'kind', 'amount_minor', 'included'])],
                'costs_minor' => self::int() + ['description' => 'The ticked accounts together.'],
                'people' => ['type' => 'array', 'items' => self::person()],
                'logged_minutes' => self::int(), 'few_hours' => self::bool() + ['description' => 'Under 100 billable hours were logged: an estimate may be fairer.'],
                'estimate' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalCapacityEstimate')]],
                'billable_minutes' => self::int() + ['description' => 'What the costs are divided by: the estimate when there is one, else the logged time.'],
                'margin_bp' => self::int(true), 'markup_bp' => self::int(true) + ['description' => 'The same margin as a share of the cost.'], 'step_minor' => self::int(),
                'cost_per_hour_minor' => self::int(true), 'before_rounding_minor' => self::int(true), 'rate_minor' => self::int(true),
                'problems' => ['type' => 'array', 'items' => self::str() + ['enum' => ['other_currency', 'no_costs', 'no_hours', 'no_margin']], 'description' => 'Why there is no rate yet.'],
            ], ['catalog_id', 'currency', 'books_currency', 'period_from', 'period_to', 'accounts', 'costs_minor', 'people', 'logged_minutes', 'few_hours', 'estimate', 'billable_minutes', 'margin_bp', 'markup_bp', 'step_minor', 'cost_per_hour_minor', 'before_rounding_minor', 'rate_minor', 'problems']),
            'ProposalRateMade' => self::object([
                'period_from' => self::str() + ['format' => 'date'], 'period_to' => self::str() + ['format' => 'date'],
                'accounts' => ['type' => 'array', 'items' => self::object(['account_id' => self::int(), 'code' => self::str(), 'name' => self::str(), 'names' => $names, 'amount_minor' => self::int()], ['account_id', 'code', 'name', 'names', 'amount_minor'])],
                'costs_minor' => self::int(), 'people' => ['type' => 'array', 'items' => self::person()],
                'estimate' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalCapacityEstimate')]], 'billable_minutes' => self::int(),
                'margin_bp' => self::int(), 'markup_bp' => self::int(), 'step_minor' => self::int(), 'cost_per_hour_minor' => self::int(), 'before_rounding_minor' => self::int(), 'rate_minor' => self::int(),
            ], ['period_from', 'period_to', 'accounts', 'costs_minor', 'people', 'estimate', 'billable_minutes', 'margin_bp', 'markup_bp', 'step_minor', 'cost_per_hour_minor', 'before_rounding_minor', 'rate_minor']),
            'ProposalCapacityEstimate' => self::object(self::estimateFields() + ['minutes' => self::int()], ['people', 'hours_a_week', 'weeks', 'billable_share_bp', 'minutes']),
            'ProposalRateSetupRequest' => self::object([
                'margin_bp' => self::int() + ['minimum' => 0, 'maximum' => 9500, 'description' => 'The share of the price that is profit: 4000 = 40%.'],
                'step_minor' => self::int() + ['minimum' => 1, 'description' => 'The rate rounds up to this step, in the currency\'s smallest unit: 500 = JOD 0.500.'],
                'accounts' => ['type' => 'object', 'additionalProperties' => self::bool(), 'description' => 'Account ids to count (true) or leave out (false); the others stay as they are.'],
            ], []),
            'ProposalRateWorkingRequest' => self::object([
                'rate_minor' => self::int() + ['description' => 'The rate you looked at. Refused when the figures have changed since.'],
                'from' => self::str() + ['description' => 'The first month, such as 2026-06.'], 'to' => self::str() + ['description' => 'The last month, such as 2026-11. Only months that have ended.'],
                'estimate' => ['nullable' => true, 'allOf' => [self::object(self::estimateFields(), ['people', 'hours_a_week', 'weeks', 'billable_share_bp'])], 'description' => 'Typed instead of the logged hours.'],
                'note' => self::str() + ['maxLength' => 500, 'description' => 'A line on why.'],
            ], ['rate_minor']),
            'ProposalCalibratedOption' => self::object([
                'option_id' => self::int(), 'catalog_id' => self::int(), 'key' => self::str(), 'version_id' => self::int(), 'names' => $names, 'default_minutes' => self::int(),
                'finished_count' => self::int(), 'median_minutes' => self::int(), 'lowest_minutes' => self::int(), 'highest_minutes' => self::int(),
                'overrun_bp' => self::int(true) + ['description' => 'The median difference from what was estimated: 2500 is a quarter over, below 0 is under.'],
                'suggested_minutes' => self::int(true) + ['description' => 'A better default; null while the default holds or after Not now.'],
                'items' => ['type' => 'array', 'items' => self::object([
                    'item_id' => self::int(), 'proposal_id' => self::int(), 'number' => self::str(), 'title' => self::str(), 'contact_name' => self::str(),
                    'estimated_minutes' => self::int(), 'logged_minutes' => self::int(), 'finished_at' => self::str(),
                ], ['item_id', 'proposal_id', 'number', 'title', 'contact_name', 'estimated_minutes', 'logged_minutes', 'finished_at'])],
            ], ['option_id', 'catalog_id', 'key', 'version_id', 'names', 'default_minutes', 'finished_count', 'median_minutes', 'lowest_minutes', 'highest_minutes', 'overrun_bp', 'suggested_minutes', 'items']),
            'ProposalHours' => self::object([
                'items' => ['type' => 'array', 'items' => self::object([
                    'item_id' => self::int(), 'option_id' => self::int(), 'names' => $names, 'phase_id' => self::int(), 'time_code_id' => self::int(), 'code' => self::str(),
                    'estimated_minutes' => self::int(), 'logged_minutes' => self::int(), 'difference_minutes' => self::int(), 'finished_at' => self::str(true),
                    'taskaat_task_ref' => self::str(true) + ['description' => 'Its task in Taskaat.'],
                ], ['item_id', 'option_id', 'names', 'phase_id', 'time_code_id', 'code', 'estimated_minutes', 'logged_minutes', 'difference_minutes', 'finished_at', 'taskaat_task_ref'])],
                'phases' => ['type' => 'array', 'description' => 'The accepted phases.', 'items' => self::object([
                    'phase_id' => self::int(), 'delivered_at' => self::str(true), 'delivered_by_name' => self::str(true),
                    'invoices' => ['type' => 'array', 'nullable' => true, 'description' => 'Made from the phase; null without invoices:read.', 'items' => self::object([
                        'id' => self::int(), 'number' => self::str(true), 'status' => self::str(), 'total_minor' => self::int(), 'paid_minor' => self::int(), 'currency' => self::str(),
                        'issue_date' => self::str(), 'on_delivery' => self::bool() + ['description' => 'The part paid when the phase is delivered.'],
                    ], ['id', 'number', 'status', 'total_minor', 'paid_minor', 'currency', 'issue_date', 'on_delivery'])],
                ], ['phase_id', 'delivered_at', 'delivered_by_name', 'invoices'])],
                'taskaat' => self::object([
                    'connected' => self::bool() + ['description' => 'The workspace is connected to Taskaat.'], 'project_id' => self::str(true) + ['description' => 'Its project in Taskaat.'],
                    'working' => self::bool() + ['description' => 'The tasks are being made now.'], 'problem' => self::str(true) + ['description' => 'What stopped the last try.'],
                    'missing' => self::int() + ['description' => 'Accepted options without a task.'], 'may_make' => self::bool() + ['description' => 'Whether you may make tasks.'],
                ], ['connected', 'project_id', 'working', 'problem', 'missing', 'may_make']),
                'estimated_minutes' => self::int(), 'logged_minutes' => self::int(), 'finished' => self::bool() + ['description' => 'Every accepted option is finished.'],
            ], ['items', 'phases', 'taskaat', 'estimated_minutes', 'logged_minutes', 'finished']),
            'ProposalHoursAcceptRequest' => self::object(['minutes' => self::int() + ['description' => 'The suggested time you looked at, such as 2700 for 45 hours.']], ['minutes']),
            'ProposalHoursFinishRequest' => self::object(['finished' => self::bool() + ['description' => 'True when its work is done: it takes no more time and counts in Calibration.']], ['finished']),
            'ProposalDeliveredRequest' => self::object(['delivered' => self::bool() + ['description' => 'True when the phase is delivered, false to take it back.']], ['delivered']),
            'ProposalRateRequest' => self::object([
                'rate_minor' => self::int() + ['minimum' => 1, 'description' => 'An hour\'s price in the catalog currency\'s smallest unit, such as 33500 for JOD 33.500.'],
                'note' => self::str() + ['maxLength' => 500, 'description' => 'A line on where it comes from.'],
            ], ['rate_minor']),
        ];
    }

    /** @return array<string, mixed> */
    private static function deposit(): array
    {
        return self::int() + ['minimum' => 0, 'maximum' => 10000, 'description' => 'The share paid when a phase is accepted, in basis points: 5000 = 50%. The rest is paid when it is delivered.'];
    }

    /** @return array<string, mixed> */
    private static function costInputs(): array
    {
        return self::object([
            'growth_bp' => self::int() + ['minimum' => 0, 'maximum' => 3000, 'description' => 'How much use grows each month, in basis points: 500 = 5%.'],
            'sizes' => ['type' => 'array', 'description' => 'How much is expected at the start, by what the price book counts.', 'items' => self::object([
                'unit' => self::str() + ['description' => 'Such as users.'], 'amount' => self::int() + ['minimum' => 1],
            ], ['unit', 'amount'])],
        ], ['growth_bp', 'sizes']) + ['description' => 'What the running costs are worked out from.'];
    }

    /** @return array<string, mixed> */
    private static function costPlan(): array
    {
        return ['type' => 'array', 'description' => 'The running costs together, for each currency.', 'items' => self::object([
            'currency' => self::str(), 'months' => ['type' => 'array', 'items' => self::int(), 'description' => 'The first 24 months.'],
            'first_24_minor' => self::int(), 'yearly_after_minor' => self::int() + ['description' => 'A year\'s cost after that.'],
            'complete' => self::bool() + ['description' => 'False when a provider\'s price is not in it.'],
        ], ['currency', 'months', 'first_24_minor', 'yearly_after_minor', 'complete'])];
    }

    /**
     * @param \Closure(string): array<string, mixed> $text
     * @return array<string, mixed>
     */
    private static function templateFields(\Closure $text): array
    {
        return [
            'name' => $text('The template\'s name.'),
            'description' => $text('A line on when to use it.'),
            'picks' => ['type' => 'array', 'description' => 'The options it starts with, by key, with minutes when not the default.', 'items' => self::object([
                'key' => self::str(), 'minutes' => self::int(true),
            ], ['key'])],
            'terms' => $text('The terms printed on the proposal.'),
            'payment_terms' => $text('How it is paid, such as 50% on accepting a phase and 50% on its delivery.'),
            'valid_days' => self::int() + ['minimum' => 1, 'maximum' => 365, 'description' => 'How many days a proposal from it is valid; 10 by default.'],
            'deposit_bp' => self::deposit(), 'cost_inputs' => self::costInputs(), 'questions' => self::questions($text('In English, Arabic or both.')),
        ];
    }

    /**
     * @param array<string, mixed> $text
     * @return array<string, mixed>
     */
    private static function questions(array $text): array
    {
        $keys = ['type' => 'array', 'items' => self::str()];

        return ['type' => 'array', 'maxItems' => 20, 'description' => 'Asked before a proposal from it; each answer adds options or takes them out, by key. A later answer wins.', 'items' => self::object([
            'key' => self::str() + ['description' => 'Given to it when left out.'], 'text' => $text, 'hint' => $text,
            'kind' => self::str() + ['enum' => ['one', 'several'], 'description' => 'One answer, or several.'], 'required' => self::bool(),
            'animation' => self::str(true) + ['description' => 'A short animation shown with it, by name.'],
            'answers' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => self::object([
                'key' => self::str(), 'text' => $text, 'hint' => $text, 'add' => $keys + ['description' => 'Options it adds.'], 'remove' => $keys + ['description' => 'Options it takes out.'],
            ], ['text'])],
        ], ['text', 'answers'])];
    }

    /** @return array<string, mixed> */
    private static function answers(): array
    {
        return ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => self::str()], 'description' => 'Answers to the template\'s questions: question key => the keys of the chosen answers.'];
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
