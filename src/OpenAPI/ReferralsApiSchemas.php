<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for customer referrals (WHIT-1551). Merged into
 * {@see CoreApiSchemas}.
 *
 * MCP: every staff route is a tool in the `core.loyalty` toolset. No write
 * declares an undo, so an agent's change is always a proposal its person
 * approves. The customer's own routes are in {@see CustomerAreaApiSchemas}'s
 * style and never tools.
 */
final class ReferralsApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $one = self::data(SchemaBuilder::ref('Referral'));
        $notFound = [404 => self::error('No such referral in this workspace')];
        $refused = [409 => self::error('Not possible now: `code` says why'), 422 => self::error('A value that doesn\'t look right: `field` says which')];
        $base = '/api/customer-area/{handle:[a-z0-9][a-z0-9-]{0,63}}';
        $handle = ['name' => 'handle', 'in' => 'path', 'required' => true, 'schema' => self::STR, 'description' => 'The workspace\'s @handle.'];
        $customer = static fn (string $method, string $path, array $schema): array => [
            'method' => $method, 'path' => $base . $path, 'requiredRole' => null, 'requiredPermission' => null,
            'schema' => $schema + ($path === '/referral/open' ? [] : ['session' => 'required']) + ['tags' => ['customer-area'], 'mcp' => ['expose' => false]],
        ];

        return [
            self::route('GET', '/api/loyalty/referrals/settings', 'loyalty:referrals:view', [
                'summary' => 'Get how referrals work here',
                'description' => 'Off until someone turns it on. A perk is points, stamps, a loyalty reward or a discount.',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('ReferralSettings')))],
            ]),
            self::route('PATCH', '/api/loyalty/referrals/settings', 'loyalty:referrals:manage', [
                'summary' => 'Change how referrals work here',
                'description' => 'What you leave out stays as it is. Points or stamps go to the chosen loyalty programme and must match what it collects.',
                'request' => 'ReferralSettingsRequest',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('ReferralSettings')))] + $refused,
            ]),
            self::route('GET', '/api/loyalty/referrals', 'loyalty:referrals:view', [
                'summary' => 'List who invited whom',
                'description' => 'The latest first. `status` `waiting` lists the perks that wait for a person.',
                'parameters' => [
                    self::param('status', 'string', '`joined`, `qualified`, `rewarded`, `rejected`, `reversed` or `waiting`.'),
                    self::param('contact_id', 'integer', 'Only those this customer invited or was invited to.'),
                    self::param('limit', 'integer', 'How many, up to 200; 50 when left out.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [200 => self::json('The referrals', self::object([
                    'data' => self::list(SchemaBuilder::ref('Referral')),
                    'meta' => self::object(['total' => self::INT, 'limit' => self::INT, 'offset' => self::INT]),
                ]))] + [422 => self::error('A value that doesn\'t look right')],
            ]),
            self::route('GET', '/api/loyalty/referrals/summary', 'loyalty:referrals:view', [
                'summary' => 'How referrals are doing between two days',
                'description' => 'Invites (links opened and codes typed), joins, qualified friends, perks given and their cost, and the latest refusals with why. This month when the days are left out. The same figures are the report `loyalty_referrals`, which prints and saves as Excel.',
                'parameters' => [self::param('from', 'string', 'The first day, YYYY-MM-DD.'), self::param('to', 'string', 'The last day, YYYY-MM-DD.')],
                'responses' => [200 => self::json('The summary', self::data(SchemaBuilder::ref('ReferralSummary')))] + [422 => self::error('A value that doesn\'t look right')],
            ]),
            self::route('GET', '/api/loyalty/referrals/{id:\d+}', 'loyalty:referrals:view', [
                'summary' => 'Get one referral',
                'responses' => [200 => self::json('The referral', $one)] + $notFound,
            ]),
            self::route('POST', '/api/loyalty/referrals/{id:\d+}/approve', 'loyalty:referrals:manage', [
                'summary' => 'Give the perks of a referral that waits for you',
                'description' => 'Refused with `not_waiting` when it doesn\'t. The monthly cap is checked now: over it, the referral is refused with `monthly_cap`.',
                'responses' => [200 => self::json('The referral', $one)] + $notFound + $refused,
            ]),
            self::route('POST', '/api/loyalty/referrals/{id:\d+}/reject', 'loyalty:referrals:manage', [
                'summary' => 'Refuse the perks of a referral that waits for you',
                'responses' => [200 => self::json('The referral', $one)] + $notFound + $refused,
            ]),
            self::route('GET', '/api/loyalty/referrals/contacts/{id:\d+}/code', 'loyalty:referrals:view', [
                'summary' => 'Get a customer\'s referral code and link',
                'description' => 'Made the first time it is asked for.',
                'responses' => [200 => self::json('The code', self::data(SchemaBuilder::ref('ReferralCode')))] + [404 => self::error('No such contact')],
            ]),
            self::route('POST', '/api/loyalty/referrals/attach', 'loyalty:write', [
                'summary' => 'Add the code of who invited a customer, at the counter',
                'description' => 'Only before the customer\'s first paid invoice. `joined` links them; `rejected` says why in `reason`. An unknown and an expired code get the same `bad_code`.',
                'request' => 'ReferralAttachRequest',
                'responses' => [200 => self::json('What happened', self::data(SchemaBuilder::ref('ReferralOutcome')))] + [404 => self::error('No such contact'), 422 => self::error('A value that doesn\'t look right'), 429 => self::error('Too many codes typed: try again later')],
            ]),
            $customer('GET', '/referral', [
                'summary' => 'The customer\'s own referral code and link, and how their friends are doing',
                'description' => '`enabled` false when the workspace doesn\'t run referrals; `staff` true when they work there, who never earn.',
                'parameters' => [$handle],
                'responses' => [200 => self::json('Their code', self::data(SchemaBuilder::ref('CustomerAreaReferral'))), 401 => self::error('Not signed in'), 404 => self::error('Not here'), 429 => self::error('Too many requests')],
            ]),
            $customer('POST', '/referral/open', [
                'summary' => 'Count a friend opening a customer\'s link',
                'description' => 'Public, behind a limit for each address. The answer is the same for every code, good or not.',
                'parameters' => [$handle],
                'request' => 'ReferralOpenRequest',
                'responses' => [200 => self::json('Noted', self::data(self::object(['ok' => self::BOOL]))), 404 => self::error('No such workspace'), 429 => self::error('Too many requests')],
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $time = self::STR + ['format' => 'date-time'];
        $perk = self::object([
            'kind' => self::STR + ['enum' => ['none', 'points', 'stamps', 'loyalty_reward', 'discount']],
            'value' => self::INT + ['minimum' => 1, 'description' => 'How many points or stamps.'],
            'reward_id' => self::INT + ['description' => 'The loyalty reward, for `loyalty_reward`.'],
            'percent_bp' => self::INT + ['minimum' => 1, 'maximum' => 10_000, 'description' => 'For a discount: hundredths of a percent, 1000 is 10%.'],
            'amount_minor' => self::INT + ['minimum' => 1, 'description' => 'For a discount: an amount in the currency\'s smallest unit.'],
            'valid_days' => self::nullable(self::INT) + ['description' => 'For a discount: how many days the coupon lasts; null for ever.'],
        ], ['kind']);
        $settings = [
            'enabled' => self::BOOL + ['description' => 'Whether customers can invite friends.'],
            'program_id' => self::nullable(self::INT) + ['description' => 'The loyalty programme points, stamps and rewards go to.'],
            'referrer_perk' => ['allOf' => [SchemaBuilder::ref('ReferralPerk')], 'description' => 'What the customer who invited gets when the friend buys.'],
            'friend_perk' => ['allOf' => [SchemaBuilder::ref('ReferralPerk')], 'description' => 'What the friend gets when they buy.'],
            'min_amount_minor' => self::INT + ['minimum' => 0, 'description' => 'The least the friend\'s first paid invoice comes to, in `currency`\'s smallest unit.'],
            'currency' => self::STR + ['description' => 'Three letters, such as USD.'],
            'qualify_days' => self::INT + ['minimum' => 1, 'description' => 'Within how many days of joining the friend must buy.'],
            'monthly_cap' => self::nullable(self::INT) + ['description' => 'The most perks one customer earns in a month; null for no limit.'],
            'code_valid_days' => self::nullable(self::INT) + ['description' => 'How many days a code lasts; null for ever.'],
            'point_value_minor' => self::INT + ['minimum' => 0, 'description' => 'What one stamp or point is worth, for the cost in the report.'],
            'approval' => self::STR + ['enum' => ['off', 'ask_first', 'allowed'], 'description' => 'Off: recorded, nobody gets anything. Ask first: waits for a person. Allowed: given at once.'],
        ];
        $settingsOut = $settings;
        $settingsOut['updated_at'] = self::nullable(self::STR);
        $person = self::object(['contact_id' => self::INT, 'name' => self::STR]);

        return [
            'ReferralPerk' => $perk,
            'ReferralSettings' => self::object($settingsOut),
            'ReferralSettingsRequest' => self::object($settings, []),
            'Referral' => self::object([
                'id' => self::INT,
                'code' => self::STR,
                'referrer' => $person,
                'friend' => $person,
                'source' => self::STR + ['enum' => ['link', 'counter', 'signup']],
                'status' => self::STR + ['enum' => ['joined', 'qualified', 'rewarded', 'rejected', 'reversed']],
                'awaiting_approval' => self::BOOL + ['description' => 'Qualified, and the perks wait for a person.'],
                'reject_reason' => self::nullable(self::STR),
                'subject' => self::nullable(self::object(['type' => self::STR, 'id' => self::INT])) + ['description' => 'What the friend bought: an invoice.'],
                'amount_minor' => self::nullable(self::INT),
                'currency' => self::nullable(self::STR),
                'cost_minor' => self::INT + ['description' => 'What the perks were worth when given.'],
                'joined_at' => $time,
                'qualified_at' => self::nullable($time),
                'rewarded_at' => self::nullable($time),
                'rejected_at' => self::nullable($time),
                'reversed_at' => self::nullable($time),
            ]),
            'ReferralCode' => self::object([
                'code' => self::STR,
                'expires_at' => self::nullable($time),
                'link' => self::STR + ['description' => 'The path to share, such as /@example-bakery/r/7KQ2MX9D.'],
            ]),
            'ReferralAttachRequest' => self::object(['contact_id' => self::INT + ['description' => 'The friend: the id of a contact.'], 'code' => self::STR + ['maxLength' => 20, 'description' => 'The referral code of the customer who invited them.']]),
            'ReferralOutcome' => self::object([
                'result' => self::STR + ['enum' => ['joined', 'rejected']],
                'reason' => self::nullable(self::STR) + ['description' => 'Why not: off, bad_code, self, staff, phone_taken, already_customer or already_referred.'],
                'attribution_id' => self::nullable(self::INT),
            ]),
            'ReferralOpenRequest' => self::object(['code' => self::STR + ['maxLength' => 20]]),
            'ReferralSummary' => self::object([
                'from' => self::STR, 'to' => self::STR,
                'invites' => self::INT, 'opened' => self::INT, 'entered' => self::INT, 'joins' => self::INT, 'qualified' => self::INT,
                'rewarded' => self::INT, 'perks' => self::INT, 'rejected' => self::INT, 'reversed' => self::INT,
                'cost_minor' => self::INT, 'currency' => self::STR,
                'refusals' => self::list(self::object(['at' => $time, 'reason' => self::STR, 'code' => self::nullable(self::STR)])),
            ]),
            'CustomerAreaJoinRequest' => self::object(['referral_code' => self::STR + ['maxLength' => 20, 'description' => 'The code of who invited them. A bad one never stops joining.']], []),
            'CustomerAreaReferral' => self::object([
                'enabled' => self::BOOL,
                'staff' => self::BOOL,
                'code' => self::nullable(self::STR),
                'link' => self::nullable(self::STR),
                'expires_at' => self::nullable($time),
                'joined' => self::INT + ['description' => 'Friends who joined with their code.'],
                'rewarded' => self::INT + ['description' => 'Friends who bought, so both earned.'],
                'referrer_perk' => SchemaBuilder::ref('ReferralPerk'),
                'friend_perk' => SchemaBuilder::ref('ReferralPerk'),
                'min_amount_minor' => self::INT,
                'currency' => self::STR,
                'qualify_days' => self::INT,
                'program_kind' => self::nullable(self::STR + ['enum' => ['stamps', 'points']]),
            ]),
        ];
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
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        return $schema + ['nullable' => true];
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
