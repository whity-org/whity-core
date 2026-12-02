<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for proposals (WHIT-1472, design section 44):
 * the option catalog and the provider price book. Kept apart from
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

        return [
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
                'description' => 'Each option comes with its current published version (what new proposals use) and the number of its draft, if one waits.',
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

        return [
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
                'draft' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('ProposalOptionVersion')], 'description' => 'On a single option: its draft.'],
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
                'terms' => $names, 'payment_terms' => $names, 'valid_days' => self::int(), 'position' => self::int(), 'archived_at' => self::str(true),
            ], ['id', 'catalog_id', 'name', 'names', 'picks', 'valid_days', 'archived_at']),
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
