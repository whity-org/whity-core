<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for loyalty (WHIT-1522, design section 45 §11).
 * Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: every route is a tool in the `core.loyalty` toolset. No write declares an
 * undo, so an agent's change is always a proposal its person approves.
 */
final class LoyaltyApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $program = self::data(SchemaBuilder::ref('LoyaltyProgram'));
        $reward = self::data(SchemaBuilder::ref('LoyaltyReward'));
        $member = SchemaBuilder::ref('LoyaltyMember');
        $page = SchemaBuilder::ref('LoyaltyEntryPage');
        $notFound = [404 => self::error('No such record in this workspace')];
        $refused = [409 => self::error('Not possible now: `code` says why'), 422 => self::error('A value that doesn\'t look right: `field` says which')];
        $written = [
            200 => self::json('This `external_ref` was sent before: the entry it made', self::data(SchemaBuilder::ref('LoyaltyWritten'))),
            201 => self::json('The new entry, and what the customer has now', self::data(SchemaBuilder::ref('LoyaltyWritten'))),
        ] + $notFound + $refused;

        $phone = static fn (string $method): array => [
            'method' => $method,
            'path' => '/api/public/wallet-cards/{workspace:\d+}/{issuer:[a-z][a-z0-9-]{1,39}}/{path:.+}',
            'requiredRole' => null,
            'requiredPermission' => null,
            'schema' => [
                'summary' => 'Where a phone\'s wallet fetches a loyalty card and asks for the latest one (public)',
                'description' => 'For wallet apps only. The plugin that made the card decides what comes after its key, checks the card\'s own secret and answers in its wallet\'s format.',
                'tags' => ['loyalty'],
                'mcp' => ['expose' => false],
                'parameters' => [
                    ['name' => 'workspace', 'in' => 'path', 'required' => true, 'schema' => self::INT],
                    ['name' => 'issuer', 'in' => 'path', 'required' => true, 'schema' => self::STR],
                    ['name' => 'path', 'in' => 'path', 'required' => true, 'schema' => self::STR],
                ],
                'responses' => [200 => ['description' => 'What the wallet asked for'], 404 => self::error('No such card'), 429 => self::error('Too many requests')],
            ],
        ];

        return [
            $phone('GET'),
            $phone('POST'),
            $phone('DELETE'),
            self::route('GET', '/api/loyalty/programs', 'loyalty:read', [
                'summary' => 'List loyalty programmes with their rewards',
                'description' => 'Live ones first, ended ones last, each with how many people collect in it.',
                'responses' => [200 => self::json('The programmes', self::data(self::list(SchemaBuilder::ref('LoyaltyProgram'))))],
            ]),
            self::route('POST', '/api/loyalty/programs', 'loyalty:manage', [
                'summary' => 'Make a loyalty programme',
                'description' => 'Stamps or points. It starts as a draft, which customers don\'t see, unless `status` says `live`.',
                'request' => 'LoyaltyProgramRequest',
                'responses' => [201 => self::json('The programme', $program)] + $refused,
            ]),
            self::route('GET', '/api/loyalty/programs/{id:\d+}', 'loyalty:read', [
                'summary' => 'Get a loyalty programme with its rewards',
                'responses' => [200 => self::json('The programme', $program)] + $notFound,
            ]),
            self::route('PATCH', '/api/loyalty/programs/{id:\d+}', 'loyalty:manage', [
                'summary' => 'Change a loyalty programme, or make it live, pause or end it',
                'description' => 'What you leave out stays as it is. A change counts from now on: what someone was given keeps the last day it had. A programme never goes back to a draft.',
                'request' => 'LoyaltyProgramUpdateRequest',
                'responses' => [200 => self::json('The programme', $program)] + $notFound + $refused,
            ]),
            self::route('POST', '/api/loyalty/programs/{id:\d+}/rewards', 'loyalty:manage', [
                'summary' => 'Add a reward',
                'description' => 'Something handed over, and what it costs in stamps or points. Never cash or store credit.',
                'request' => 'LoyaltyRewardRequest',
                'responses' => [201 => self::json('The reward', $reward)] + $notFound + $refused,
            ]),
            self::route('PATCH', '/api/loyalty/rewards/{id:\d+}', 'loyalty:manage', [
                'summary' => 'Change or remove a reward',
                'description' => '`archived` true removes it, false brings it back. Rewards already given keep the name they had.',
                'request' => 'LoyaltyRewardUpdateRequest',
                'responses' => [200 => self::json('The reward', $reward)] + $notFound + $refused,
            ]),
            self::route('GET', '/api/loyalty/members', 'loyalty:read', [
                'summary' => 'List who collects',
                'description' => 'The latest first.',
                'parameters' => [
                    self::param('q', 'string', 'Find by name, mobile or code.'),
                    self::param('program_id', 'integer', 'Only this programme.'),
                    self::param('limit', 'integer', 'How many, up to 200; 50 when left out.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [200 => self::json('Who collects', self::object(['data' => self::list($member), 'meta' => self::object(['total' => self::INT, 'limit' => self::INT, 'offset' => self::INT])]))],
            ]),
            self::route('GET', '/api/loyalty/members/{id:\d+}', 'loyalty:read', [
                'summary' => 'Get what one customer has in a programme, with the latest entries',
                'responses' => [200 => self::json('The member', self::data(['allOf' => [$member, $page]]))] + $notFound,
            ]),
            self::route('GET', '/api/loyalty/members/{id:\d+}/entries', 'loyalty:read', [
                'summary' => 'List a member\'s entries, the newest first',
                'parameters' => [self::param('before', 'integer', 'Only entries before this id.')],
                'responses' => [200 => self::json('The entries', self::data($page))] + $notFound,
            ]),
            self::route('POST', '/api/loyalty/members/{id:\d+}/adjust', 'loyalty:manage', [
                'summary' => 'Correct a balance',
                'description' => 'Up or down, with the reason. It doesn\'t count towards a tier.',
                'request' => 'LoyaltyAdjustRequest',
                'responses' => $written,
            ]),
            self::route('GET', '/api/loyalty/contacts/{id:\d+}', 'loyalty:read', [
                'summary' => 'Get what one customer has in every programme, with the rewards',
                'description' => 'What the person at the counter needs. A live programme they haven\'t joined has `account` null: the first stamp or point joins them.',
                'responses' => [200 => self::json('The customer', self::data(SchemaBuilder::ref('LoyaltyContact')))] + $notFound,
            ]),
            self::route('GET', '/api/loyalty/settings', 'loyalty:read', [
                'summary' => 'Get how rewards are handed over',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('LoyaltySettings')))],
            ]),
            self::route('PATCH', '/api/loyalty/settings', 'loyalty:manage', [
                'summary' => 'Change how rewards are handed over',
                'description' => 'Turning the name check on or off is for a person signed in to Whity, and is kept in the activity log. An AI app or an API key is refused with `person_only`.',
                'request' => 'LoyaltySettings',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('LoyaltySettings'))), 422 => $refused[422]],
            ]) + ['personOnlyReason' => \Whity\Api\LoyaltyApiHandler::PERSON_CHANGES_CHECK],
            self::route('POST', '/api/loyalty/earn', 'loyalty:write', [
                'summary' => 'Add stamps or points at the counter',
                'description' => 'So many (`points`), or what a purchase earns (`amount_minor`) where the programme counts what customers spend.',
                'request' => 'LoyaltyEarnRequest',
                'responses' => $written,
            ]),
            self::route('POST', '/api/loyalty/redeem', 'loyalty:write', [
                'summary' => 'Hand over a reward at the counter',
                'description' => 'Takes what it costs from the customer\'s balance. No order is needed. Refused with `not_enough` when they have too few, and with `needs_check` when nobody asked the customer their name yet: `name` and `mobile_end` (the last 3 digits) are for the person at the counter to compare with. While the workspace asks for the name, only a person signed in to Whity hands rewards over: an AI app or an API key is refused with `person_only`.',
                'request' => 'LoyaltyRedeemRequest',
                'responses' => $written,
            ]),
            self::route('POST', '/api/loyalty/entries/{id:\d+}/reverse', 'loyalty:write', [
                'summary' => 'Undo an entry with a new one',
                'description' => 'Once each. Your own for 24 hours; anyone\'s at any time with `loyalty:manage`.',
                'request' => 'LoyaltyReverseRequest',
                'responses' => $written,
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private static function redeemCheck(): array
    {
        return self::STR + ['enum' => ['name', 'off'], 'description' => '`name`: staff ask the customer their name before a reward. `off`: they don\'t.'];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        return self::requests() + self::answers();
    }

    /** @return array<string, array<string, mixed>> */
    private static function requests(): array
    {
        $name = ['description' => 'A string, or one per language: {en, ar}.', 'oneOf' => [self::STR, SchemaBuilder::ref('LoyaltyText')]];
        $note = self::STR + ['maxLength' => 300];
        $said = $note + ['description' => 'A note for staff. The customer never sees it.'];
        $contact = self::INT + ['description' => 'The customer: the id of a contact.'];
        $ref = self::STR + ['minLength' => 1, 'maxLength' => 128, 'description' => 'Your own reference. Sent twice, it counts once.'];
        $program = [
            'name' => $name,
            'description' => self::nullable($name),
            'status' => self::status(),
            'earn' => self::nullable(self::earn()) + ['description' => 'What a purchase earns; only for points.'],
            'most_at_once' => self::count('The most someone can add at once. 10 stamps or 1,000 points when left out.'),
            'tiers' => ['type' => 'array', 'maxItems' => 6, 'description' => 'Levels by how many someone ever collected, such as Silver from 100. Replaces the list.', 'items' => self::object([
                'name' => $name,
                'from' => self::INT + ['minimum' => 0, 'description' => 'From this many ever collected.'],
                'earn_percent' => self::INT + ['minimum' => 100, 'maximum' => 1000, 'description' => 'What a purchase earns in this tier, in percent of the usual. 100 when left out.'],
            ], ['name', 'from'])],
            'expire_days' => self::nullable(self::INT) + ['minimum' => 1, 'maximum' => 3650, 'description' => 'Each stamp or point lasts this many days after it was given; null for ever.'],
        ];
        $reward = ['name' => $name, 'cost' => self::count('What it costs, in stamps or points.')];

        return [
            'LoyaltyProgramRequest' => self::object(['kind' => self::kind() + ['description' => 'What customers collect. It never changes later.']] + $program, ['kind', 'name']),
            'LoyaltyProgramUpdateRequest' => self::object($program, []),
            'LoyaltyRewardRequest' => self::object($reward),
            'LoyaltyRewardUpdateRequest' => self::object($reward + ['archived' => self::BOOL + ['description' => 'True removes the reward, false brings it back.']], []),
            'LoyaltyEarnRequest' => self::object([
                'program_id' => self::INT + ['description' => 'The id of the loyalty programme.'],
                'contact_id' => $contact,
                'points' => self::count('How many to add. Leave it out with `amount_minor`.'),
                'amount_minor' => self::INT + ['minimum' => 1, 'description' => 'What was spent, in the programme\'s currency and its smallest unit.'],
                'note' => $said,
                'external_ref' => $ref,
            ], ['program_id', 'contact_id']),
            'LoyaltySettings' => self::object(['redeem_check' => self::redeemCheck()], ['redeem_check']),
            'LoyaltyRedeemRequest' => self::object(['reward_id' => self::INT + ['description' => 'The id of the reward.'], 'contact_id' => $contact, 'checked' => self::STR + ['enum' => ['name'], 'description' => 'Send `name` only after you asked the customer their name and it matches: the activity log keeps who said so. Only a person can send it. Needed while `redeem_check` is `name`.'], 'note' => $said, 'external_ref' => $ref], ['reward_id', 'contact_id']),
            'LoyaltyAdjustRequest' => self::object([
                'points' => self::INT + ['minimum' => -1_000_000, 'maximum' => 1_000_000, 'description' => 'Below 0 takes away.'],
                'note' => $note + ['description' => 'Why.'],
                'external_ref' => $ref,
            ], ['points', 'note']),
            'LoyaltyReverseRequest' => self::object(['note' => $said, 'external_ref' => $ref], []),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function answers(): array
    {
        $names = SchemaBuilder::ref('LoyaltyText');
        $time = self::STR + ['format' => 'date-time'];
        $day = self::STR + ['format' => 'date'];

        return [
            'LoyaltyText' => self::object(['en' => self::STR, 'ar' => self::STR], []),
            'LoyaltyTier' => self::object(['names' => $names, 'from' => self::INT, 'earn_percent' => self::INT]),
            'LoyaltyReward' => self::object(['id' => self::INT, 'program_id' => self::INT, 'name' => self::STR, 'names' => $names, 'cost' => self::INT, 'archived' => self::BOOL]),
            'LoyaltyProgramBase' => self::object([
                'id' => self::INT,
                'kind' => self::kind(),
                'name' => self::STR,
                'names' => $names,
                'descriptions' => self::maybe('LoyaltyText'),
                'status' => self::status(),
                'earn' => self::nullable(self::earn()),
                'most_at_once' => self::INT,
                'tiers' => self::list(SchemaBuilder::ref('LoyaltyTier')),
                'expire_days' => self::nullable(self::INT),
                'created_at' => $time,
            ]),
            'LoyaltyProgram' => ['allOf' => [SchemaBuilder::ref('LoyaltyProgramBase'), self::object([
                'members' => self::INT + ['description' => 'How many people collect in it.'],
                'rewards' => self::list(SchemaBuilder::ref('LoyaltyReward')),
            ])]],
            'LoyaltyExpiring' => self::object(['points' => self::INT, 'on' => $day + ['description' => 'The last day they can be used.']]),
            'LoyaltyMember' => self::object([
                'id' => self::INT,
                'program_id' => self::INT,
                'kind' => self::kind(),
                'contact' => self::object(['id' => self::INT, 'name' => self::STR, 'mobile' => self::STR, 'archived' => self::BOOL]),
                'code' => self::STR + ['description' => 'What the customer says or shows at the counter.'],
                'balance' => self::INT + ['description' => 'What they can use now.'],
                'lifetime' => self::INT + ['description' => 'Everything they ever earned, which decides the tier.'],
                'tier' => self::maybe('LoyaltyTier'),
                'next_tier' => self::maybe('LoyaltyTier'),
                'expires_next' => self::maybe('LoyaltyExpiring'),
                'last_entry_at' => self::nullable($time),
                'joined_at' => $time,
            ]),
            'LoyaltyEntry' => self::object([
                'id' => self::INT,
                'kind' => self::entryKind(),
                'points' => self::INT + ['description' => 'Below 0 when it took some away.'],
                'reward_names' => self::maybe('LoyaltyText'),
                'reverses_entry_id' => self::nullable(self::INT),
                'reversed' => self::BOOL + ['description' => 'Undone by a later entry.'],
                'expires_on' => self::nullable($day),
                'note' => self::STR,
                'by' => self::nullable(self::object(['profile_id' => self::INT, 'name' => self::STR])),
                'at' => $time,
            ]),
            'LoyaltyEntryPage' => self::object(['entries' => self::list(SchemaBuilder::ref('LoyaltyEntry')), 'more' => self::BOOL]),
            'LoyaltyWritten' => self::object(['account' => SchemaBuilder::ref('LoyaltyMember'), 'entry' => SchemaBuilder::ref('LoyaltyEntry')]),
            'LoyaltyContact' => self::object([
                'contact' => self::object(['id' => self::INT, 'name' => self::STR, 'mobile' => self::STR]),
                'redeem_check' => self::redeemCheck(),
                'programs' => self::list(self::object([
                    'program' => SchemaBuilder::ref('LoyaltyProgramBase'),
                    'account' => self::maybe('LoyaltyMember'),
                    'rewards' => self::list(self::object(['id' => self::INT, 'name' => self::STR, 'names' => $names, 'cost' => self::INT, 'ready' => self::ready()])),
                ])),
            ]),
            // What the customer sees (CustomerAreaApiSchemas): no staff names, no notes.
            'CustomerAreaLoyaltyWallet' => self::object(['code' => self::STR + ['description' => 'The code on one of their own cards.'], 'wallet' => self::wallet()]),
            'CustomerAreaLoyaltyWalletLink' => self::object(['url' => self::STR + ['format' => 'uri']]),
            'CustomerAreaLoyalty' => self::object(['wallets' => self::list(self::wallet()) + ['description' => 'The phone wallets a card can be added to here.'], 'programs' => self::list(self::object([
                'id' => self::INT,
                'kind' => self::kind(),
                'names' => $names,
                'descriptions' => self::maybe('LoyaltyText'),
                'status' => self::STR + ['enum' => ['live', 'paused']],
                'earn' => self::nullable(self::earn()),
                'tiers' => self::list(SchemaBuilder::ref('LoyaltyTier')),
                'expire_days' => self::nullable(self::INT),
                'account' => self::nullable(self::object([
                    'code' => self::STR + ['description' => 'What they say or show at the counter.'],
                    'balance' => self::INT,
                    'lifetime' => self::INT,
                    'tier' => self::maybe('LoyaltyTier'),
                    'next_tier' => self::maybe('LoyaltyTier'),
                    'expires_next' => self::maybe('LoyaltyExpiring'),
                    'entries' => self::list(self::object([
                        'id' => self::INT, 'kind' => self::entryKind(), 'points' => self::INT, 'reward_names' => self::maybe('LoyaltyText'), 'reversed' => self::BOOL, 'at' => $time,
                    ])) + ['description' => 'The latest, newest first.'],
                ])),
                'rewards' => self::list(self::object(['id' => self::INT, 'names' => $names, 'cost' => self::INT, 'ready' => self::ready()])),
            ]))]),
        ];
    }

    /** @return array<string, mixed> */
    private static function wallet(): array
    {
        return self::STR + ['enum' => ['apple', 'google']];
    }

    /** @return array<string, mixed> */
    private static function kind(): array
    {
        return self::STR + ['enum' => ['stamps', 'points']];
    }

    /** @return array<string, mixed> */
    private static function entryKind(): array
    {
        return self::STR + ['enum' => ['earn', 'redeem', 'expire', 'adjust', 'reverse']];
    }

    /** @return array<string, mixed> */
    private static function status(): array
    {
        return self::STR + ['enum' => ['draft', 'live', 'paused', 'ended'], 'description' => 'Draft: customers don\'t see it. Paused: nothing new is added, rewards are still given. Ended: kept to look back at.'];
    }

    /** @return array<string, mixed> */
    private static function earn(): array
    {
        return self::object([
            'points' => self::INT + ['minimum' => 1, 'maximum' => 10_000],
            'per_amount_minor' => self::INT + ['minimum' => 1, 'description' => 'For each of this much spent, in the currency\'s smallest unit.'],
            'currency' => self::STR + ['description' => 'Three letters, such as USD.'],
        ]);
    }

    /** @return array<string, mixed> */
    private static function ready(): array
    {
        return self::BOOL + ['description' => 'They have enough for it now.'];
    }

    /** @return array<string, mixed> */
    private static function count(string $description): array
    {
        return self::INT + ['minimum' => 1, 'maximum' => 1_000_000, 'description' => $description];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        return $schema + ['nullable' => true];
    }

    /** @return array<string, mixed> */
    private static function maybe(string $component): array
    {
        return ['nullable' => true, 'allOf' => [SchemaBuilder::ref($component)]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['loyalty']] + $schema];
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
        $required ??= array_keys($properties);

        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }
}
