<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for platforms and their vendors (WHIT-1519, design
 * section 45 §4.4). Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: what the OWNER does is in the `core.marketplace` toolset; no write
 * declares an undo, so an agent's change is always a proposal its person approves
 * (MK.5). Joining, accepting terms and leaving are a person's own act, so agents
 * only read where their workspace stands.
 */
final class PlatformApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        return [...self::ownerRoutes(), ...self::vendorRoutes(), [
            'method' => 'GET', 'path' => '/api/public/platforms/{handle}', 'requiredRole' => null, 'requiredPermission' => null,
            'schema' => [
                'tags' => ['marketplace'],
                'summary' => 'A platform\'s page: its name, brand, words and categories (public)',
                'description' => 'An unknown handle, a workspace without a platform, one that is not open and a host naming another workspace all answer the same 404.',
                'parameters' => [['name' => 'handle', 'in' => 'path', 'required' => true, 'description' => 'The @handle of the workspace that owns it.', 'schema' => ['type' => 'string']]],
                'responses' => [
                    200 => self::json('The platform', self::data(SchemaBuilder::ref('PublicPlatform'))),
                    404 => self::error('This page is not available'),
                    429 => self::error('Too many for now'),
                ],
            ],
        ]];
    }

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    private static function ownerRoutes(): array
    {
        $platform = self::data(SchemaBuilder::ref('Platform'));
        $vendor = [200 => self::json('The vendor', self::data(SchemaBuilder::ref('PlatformVendor')))];
        $plan = self::data(SchemaBuilder::ref('PlatformPlan'));
        $category = self::data(SchemaBuilder::ref('PlatformCategory'));
        $none = [404 => self::error('This workspace has no platform, or the platform has no such record')];
        $state = [409 => self::error('Not possible as it is now, or a plugin objected; `details.code` says which')];
        $value = [422 => self::error('A value that doesn\'t look right')];

        return [
            self::route('GET', '/api/platform', 'platform:read', [
                'summary' => 'Get this workspace\'s platform',
                'description' => 'The platform this workspace owns, with how many vendors have each status; null when it has none.',
                'responses' => [200 => self::json('The platform, or null', self::data(['nullable' => true, 'allOf' => [SchemaBuilder::ref('PlatformDetail')]]))],
            ]),
            self::route('POST', '/api/platform', 'platform:rules', [
                'summary' => 'Start a platform',
                'description' => 'A workspace can have one. It starts as a draft nobody else can see; open it with `status: live`.',
                'request' => 'PlatformRequest',
                'responses' => [201 => self::json('The platform', $platform)] + $state + $value,
            ]),
            self::route('PATCH', '/api/platform', 'platform:rules', [
                'summary' => 'Change this workspace\'s platform, open it or pause it',
                'description' => 'What you leave out stays as it is. The currency can\'t change once the platform has plans.',
                'request' => 'PlatformUpdateRequest',
                'responses' => [200 => self::json('The platform', $platform)] + $none + $state + $value,
            ]),
            self::route('GET', '/api/platform/vendors', 'platform:read', [
                'summary' => 'List the platform\'s vendors',
                'description' => 'Those waiting for an answer first, then by name. Nothing of a vendor\'s own workspace is here.',
                'parameters' => [
                    self::param('status', 'string', 'invited, applied, approved, suspended, refused or left.'),
                    self::param('plan_id', 'integer', 'Only vendors on this plan.'),
                    self::param('category_id', 'integer', 'Only vendors in this category.'),
                    self::param('q', 'string', 'Part of a name or @handle.'),
                    self::param('limit', 'integer', 'How many, 50 by default.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [200 => self::json('The vendors', self::object([
                    'data' => self::list('PlatformVendor'),
                    'meta' => self::object(['total' => self::int(), 'counts' => self::counts()], ['total', 'counts']),
                ], ['data', 'meta']))] + $none + $value,
            ]),
            self::route('POST', '/api/platform/vendors', 'platform:vendors', [
                'summary' => 'Invite a workspace to sell on the platform',
                'description' => 'By its @handle, with the plan, categories and commission it gets if it accepts. Inviting it again changes them. '
                    . '`own_commission_bp` takes `platform:rules` too.',
                'request' => 'PlatformInvitationRequest',
                'responses' => [201 => self::json('The invited vendor', self::data(SchemaBuilder::ref('PlatformVendor')))] + $none + $state + $value + [429 => self::error('Too many for now')],
            ]),
            self::route('GET', '/api/platform/vendors/{id:\d+}', 'platform:read', [
                'summary' => 'Get a vendor and what it sent to join',
                'description' => 'With each of its applications, newest first. Read the one that is waiting before you decide: the decision names it.',
                'responses' => [200 => self::json('The vendor', self::data(SchemaBuilder::ref('PlatformVendorDetail')))] + $none,
            ]),
            self::route('PATCH', '/api/platform/vendors/{id:\d+}', 'platform:vendors', [
                'summary' => 'Change a vendor\'s plan, categories or commission',
                'description' => '`own_commission_bp` takes `platform:rules` too; null goes back to the plan\'s or the platform\'s.',
                'request' => 'PlatformVendorTerms',
                'responses' => $vendor + $none + $state + $value,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/approve', 'platform:vendors', [
                'summary' => 'Approve a vendor\'s application',
                'description' => 'It can sell from now on. `application_id` is the application you read: if the vendor has sent another since, nothing happens.',
                'request' => 'PlatformApprovalRequest',
                'responses' => $vendor + $none + $state + $value,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/refuse', 'platform:vendors', [
                'summary' => 'Refuse a vendor\'s application',
                'description' => 'The vendor reads the reason, and can apply again.',
                'request' => 'PlatformRefusalRequest',
                'responses' => $vendor + $none + $state + $value,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/suspend', 'platform:vendors', [
                'summary' => 'Suspend a vendor',
                'description' => 'It can\'t sell on the platform until you end the suspension. Its own workspace works as before, and it reads the reason.',
                'request' => 'PlatformReasonRequest',
                'responses' => $vendor + $none + $state + $value,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/resume', 'platform:vendors', [
                'summary' => 'End a vendor\'s suspension',
                'responses' => $vendor + $none + $state,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/remove', 'platform:vendors', [
                'summary' => 'End a vendor\'s membership',
                'description' => 'It leaves the platform, reads the reason, and can apply again.',
                'request' => 'PlatformReasonRequest',
                'responses' => $vendor + $none + $state + $value,
            ]),
            self::route('POST', '/api/platform/vendors/{id:\d+}/withdraw', 'platform:vendors', [
                'summary' => 'Take back an invitation',
                'responses' => [200 => self::json('Taken back', self::data(self::object(['id' => self::int(), 'withdrawn' => self::bool()], ['id', 'withdrawn'])))] + $none + $state,
            ]),
            self::route('GET', '/api/platform/rules', 'platform:read', [
                'summary' => 'List the platform\'s rules',
                'description' => 'Each with its value now and the next one waiting. Commission is in basis points: 1000 is 10%.',
                'responses' => [200 => self::json('The rules', self::data(self::list('PlatformRule')))] + $none,
            ]),
            self::route('PUT', '/api/platform/rules/{key:[a-z0-9_.]+}', 'platform:rules', [
                'summary' => 'Set a rule, now or from a later day',
                'description' => 'What it was before stays on record: a past order keeps the rule it was made under.',
                'request' => 'PlatformRuleRequest',
                'responses' => [200 => self::json('The rule', self::data(SchemaBuilder::ref('PlatformRule')))] + $none + $value,
            ]),
            self::route('GET', '/api/platform/rules/{key:[a-z0-9_.]+}/history', 'platform:read', [
                'summary' => 'List every value a rule has had',
                'description' => 'Newest first, with who set each.',
                'responses' => [200 => self::json('The values', self::data(self::list('PlatformRuleValue')))] + $none,
            ]),
            self::route('GET', '/api/platform/plans', 'platform:read', [
                'summary' => 'List the plans the platform has for its vendors',
                'parameters' => [self::param('archived', 'string', '`true` to include archived plans.')],
                'responses' => [200 => self::json('The plans', self::data(self::list('PlatformPlan')))] + $none,
            ]),
            self::route('POST', '/api/platform/plans', 'platform:rules', [
                'summary' => 'Add a plan for vendors',
                'request' => 'PlatformPlanRequest',
                'responses' => [201 => self::json('The plan', $plan)] + $none + $value,
            ]),
            self::route('PATCH', '/api/platform/plans/{id:\d+}', 'platform:rules', [
                'summary' => 'Change a plan for vendors, archive it or bring it back',
                'description' => 'The price and how often it is paid stay as they are once a vendor has been on the plan: archive it and add another.',
                'request' => 'PlatformPlanUpdateRequest',
                'responses' => [200 => self::json('The plan', $plan)] + $none + $state + $value,
            ]),
            self::route('GET', '/api/platform/categories', 'platform:read', [
                'summary' => 'List the platform\'s categories',
                'description' => 'In the order people see them, each followed by the ones under it.',
                'responses' => [200 => self::json('The categories', self::object([
                    'data' => self::list('PlatformCategory'),
                    'meta' => self::object(['fields' => self::list('PlatformField') + ['description' => 'What plugins ask about a category.']], ['fields']),
                ], ['data', 'meta']))] + $none,
            ]),
            self::route('POST', '/api/platform/categories', 'platform:rules', [
                'summary' => 'Add a category to the platform',
                'request' => 'PlatformCategoryRequest',
                'responses' => [201 => self::json('The category', $category)] + $none + $value,
            ]),
            self::route('PATCH', '/api/platform/categories/{id:\d+}', 'platform:rules', [
                'summary' => 'Rename or move one of the platform\'s categories',
                'request' => 'PlatformCategoryUpdateRequest',
                'responses' => [200 => self::json('The category', $category)] + $none + $value,
            ]),
            self::route('DELETE', '/api/platform/categories/{id:\d+}', 'platform:rules', [
                'summary' => 'Delete a category of the platform that nothing is in',
                'responses' => [200 => self::json('Deleted', self::data(self::object(['id' => self::int(), 'deleted' => self::bool()], ['id', 'deleted'])))] + $none + $state,
            ]),
            self::route('GET', '/api/platform/reports', 'platform:read', [
                'summary' => 'List the platform\'s reports',
                'responses' => [200 => self::json('The reports', self::data(['type' => 'array', 'items' => self::object([
                    'key' => self::str(), 'label' => SchemaBuilder::ref('LocalizedLabel'), 'columns' => self::list('PlatformReportColumn'),
                ], ['key', 'label', 'columns'])]))] + $none,
            ]),
            self::route('GET', '/api/platform/reports/{key:[a-z0-9_.]+}', 'platform:read', [
                'summary' => 'Run one of the platform\'s reports',
                'parameters' => [
                    self::param('from', 'string', 'The first day (YYYY-MM-DD); a year before the last by default.'),
                    self::param('until', 'string', 'The last day (YYYY-MM-DD); today by default.'),
                ],
                'responses' => [200 => self::json('The report', self::data(SchemaBuilder::ref('PlatformReport')))] + $none + $value,
            ]),
        ];
    }

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    private static function vendorRoutes(): array
    {
        $now = self::json('Where this workspace stands', self::data(SchemaBuilder::ref('PlatformMembership')));
        $invitation = [404 => self::error('No such invitation')];
        $closed = [404 => self::error('No such platform, or it is not open')];
        $state = [409 => self::error('Not possible as it is now, or a plugin objected; `details.code` says which')];
        $refused = $state + [422 => self::error('A value that doesn\'t look right'), 429 => self::error('Too many for now')];
        $person = ['mcp' => ['expose' => false]];
        $payments = [429 => self::error('Too many for now'), 503 => self::error('The payment provider can\'t be reached')];

        return [
            self::route('GET', '/api/platform/membership', 'platform:membership', [
                'summary' => 'Get the platform this workspace sells on',
                'description' => 'The platform it is on or applied to, the invitations waiting for it, and the last one that ended.',
                'responses' => [200 => $now],
            ]),
            self::route('POST', '/api/platform/membership/{id:\d+}/accept', 'platform:membership', $person + [
                'summary' => 'Accept a platform\'s invitation',
                'description' => 'On the terms you read: if the platform has changed them since, nothing happens.',
                'request' => 'PlatformAcceptRequest',
                'responses' => [200 => $now] + $invitation + $state,
            ]),
            self::route('POST', '/api/platform/membership/{id:\d+}/decline', 'platform:membership', $person + [
                'summary' => 'Decline a platform\'s invitation',
                'responses' => [200 => $now] + $invitation,
            ]),
            self::route('POST', '/api/platform/leave', 'platform:membership', $person + [
                'summary' => 'Leave the platform, or take back an application',
                'responses' => [200 => $now] + $state,
            ]),
            self::route('POST', '/api/platform/membership/payment', 'platform:membership', $person + [
                'summary' => 'Get the page where this workspace pays for its plan',
                'description' => 'The payment provider\'s page, for the plan this workspace is on. The money goes to the platform.',
                'responses' => [200 => self::json('Where to pay', self::data(self::object(['url' => self::str()], ['url'])))] + $state + $payments,
            ]),
            self::route('POST', '/api/platform/membership/payment/refresh', 'platform:membership', $person + [
                'summary' => 'Ask the payment provider what was paid',
                'description' => 'After paying. It also ends what this workspace is still charged for a plan it is no longer on.',
                'responses' => [200 => $now] + $payments,
            ]),
            self::route('GET', '/api/platform/signup/{handle:[a-z0-9-]+}', 'platform:membership', $person + [
                'summary' => 'Get what a platform asks of a workspace that wants to sell',
                'description' => 'Its form and what its plugins ask, or why this workspace can\'t apply.',
                'responses' => [200 => self::json('What is asked', self::data(SchemaBuilder::ref('PlatformSignup')))] + $closed,
            ]),
            self::route('POST', '/api/platform/signup/{handle:[a-z0-9-]+}', 'platform:membership', $person + [
                'summary' => 'Apply to sell on a platform',
                'description' => 'For the workspace you have open. A refused answer carries `details.field_key`.',
                'request' => 'PlatformApplicationRequest',
                'responses' => [201 => $now] + $closed + $refused,
            ]),
            self::route('POST', '/api/platform/signup/{handle:[a-z0-9-]+}/uploads', 'platform:membership', $person + [
                'summary' => 'Attach a file to an application',
                'description' => 'MULTIPART, one part named `file`: PDF, PNG, JPEG or Word. Answer the form\'s question with the `reference`.',
                'responses' => [201 => self::json('The stored file', self::data(self::object([
                    'reference' => self::str(), 'filename' => self::str(true), 'content_type' => self::str(), 'byte_size' => self::int(),
                ], ['reference', 'content_type', 'byte_size'])))] + $closed + $refused + [400 => self::error('No part named `file`')],
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $label = SchemaBuilder::ref('LocalizedLabel');
        $name = static fn (int $max, string $what): array => ['description' => $what . ': text, or {en, ar}.', 'oneOf' => [
            ['type' => 'string', 'maxLength' => $max],
            ['type' => 'object', 'properties' => ['en' => ['type' => 'string', 'nullable' => true, 'maxLength' => $max], 'ar' => ['type' => 'string', 'nullable' => true, 'maxLength' => $max]]],
        ]];
        $ids = ['type' => 'array', 'items' => self::int(), 'description' => 'Categories of the platform it sells in, by id.'];
        $bp = self::int(true) + ['minimum' => 0, 'maximum' => 10000];
        $person = ['nullable' => true] + self::object(['id' => self::int(), 'name' => self::str()], ['id', 'name']);
        $any = ['description' => 'A whole number, yes or no, or text, as the `type` of the rule says.', 'oneOf' => [['type' => 'integer'], ['type' => 'boolean'], ['type' => 'string']]];
        $at = static fn (string $what): array => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => $what];
        $choices = ['type' => 'array', 'items' => self::object(['value' => self::str(), 'label' => $label], ['value', 'label'])];
        $help = ['nullable' => true, 'allOf' => [$label]];
        $answers = ['type' => 'object', 'additionalProperties' => true, 'description' => 'To what plugins asked, by key.'];
        $join = ['type' => 'string', 'enum' => ['closed', 'approval', 'open'], 'description' => 'closed: by invitation; approval: a person decides each one; open: a workspace joins at once the first time.'];
        $interval = ['type' => 'string', 'enum' => ['month', 'year'], 'description' => 'How often the plan is paid.'];
        $sort = self::int() + ['description' => 'Its place in the list, smallest first.'];
        $limits = ['type' => 'object', 'additionalProperties' => self::int(), 'description' => 'By name, such as `listings.max`; a name left out has no limit.'];
        $key = self::str() + ['description' => '2 to 60 small letters, digits and dashes, starting with a letter; it never changes.'];
        $settings = [
            'name' => $name(120, 'The platform\'s name'),
            'join_mode' => $join,
            'currency' => self::str() + ['description' => 'Such as USD; the workspace\'s own by default.'],
            'about' => $name(2000, 'What vendors read before they apply'),
            'signup_form_id' => self::int(true) + ['description' => 'One of this workspace\'s published forms, asked when a workspace applies.'],
        ];
        $terms = [
            'plan_id' => self::int(true) + ['description' => 'One of the platform\'s plans; null for none.'],
            'category_ids' => $ids,
            'own_commission_bp' => $bp + ['description' => 'Its own commission in basis points; null for the plan\'s or the platform\'s.'],
        ];
        $reason = ['reason' => self::str() + ['maxLength' => 1000, 'description' => 'The vendor reads it.']];
        $application = ['application_id' => self::int() + ['description' => 'The application you read.']];
        $status = ['type' => 'string', 'enum' => ['invited', 'applied', 'approved', 'suspended', 'refused', 'left']];
        $plan = [
            'name' => $name(120, 'The plan\'s name'),
            'price_minor' => self::int() + ['minimum' => 0, 'description' => 'In the currency\'s smallest unit; 0 is free.'],
            'interval' => $interval, 'limits' => $limits,
            'commission_bp' => $bp + ['description' => 'The commission of vendors on it; null for the platform\'s.'],
            'sort' => $sort,
        ];
        $category = [
            'name' => $name(120, 'The category\'s name'), 'parent_id' => self::int(true) + ['description' => 'The category it is under; null for the top.'], 'sort' => $sort,
            'fields' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Answers to what plugins ask, by key.'],
        ];

        $payment = ['nullable' => true, 'allOf' => [SchemaBuilder::ref('PlatformPayment')], 'description' => 'What the vendor pays for its plan; null when there is nothing to pay, or the platform takes no payments here.'];

        return [
            'PlatformPayment' => self::all([
                'status' => ['type' => 'string', 'enum' => ['due', 'paid', 'past_due'], 'description' => 'due: not paid yet, or it ended; past_due: the last payment failed and is tried again.'],
                'paid_until' => $at('Until when it is paid.'), 'renews' => self::bool() + ['description' => 'It will be charged again.'],
                'can_pay' => self::bool() + ['description' => 'The vendor can pay now.'],
            ]),
            'Platform' => self::all([
                'id' => self::int(), 'handle' => self::str(), 'name' => $label, 'status' => ['type' => 'string', 'enum' => ['draft', 'live', 'paused']],
                'join_mode' => $join, 'currency' => self::str(), 'about' => $label, 'signup_form_id' => self::int(true), 'created_at' => self::str(),
            ]),
            'PlatformDetail' => ['allOf' => [SchemaBuilder::ref('Platform'), self::all([
                'vendors' => self::counts(),
                'screens' => ['type' => 'array', 'description' => 'Screens plugins add to the platform.', 'items' => self::all(['plugin' => self::str(), 'id' => self::str()])],
            ])]],
            'PlatformRequest' => self::object($settings, ['name']),
            'PlatformUpdateRequest' => self::object($settings + ['status' => ['type' => 'string', 'enum' => ['live', 'paused'], 'description' => 'live: vendors can join and sell; paused: nobody new can join.']], []),
            'PlatformVendor' => self::all([
                'id' => self::int(), 'name' => self::str(), 'handle' => self::str(), 'status' => $status,
                'plan' => ['nullable' => true] + self::all(['id' => self::int(), 'name' => $label]),
                'category_ids' => $ids,
                'own_commission_bp' => $bp + ['description' => 'Its own commission, or null.'],
                'commission_bp' => self::int() + ['description' => 'The commission that counts for it: its own, its plan\'s or the platform\'s.'],
                'applied_at' => $at('When it applied or accepted.'), 'decided_at' => $at('When it was decided.'), 'decided_by' => $person, 'reason' => self::str(true),
                'payment' => $payment,
            ]),
            'PlatformApplication' => self::all([
                'id' => self::int(), 'applicant' => $person,
                'form_submission_id' => self::int(true) + ['description' => 'Its answers to the platform\'s form, among this workspace\'s submissions.'],
                'answers' => $answers,
                'outcome' => self::str(true) + ['description' => 'approved, refused or withdrawn; null while it waits.'],
                'reason' => self::str(true), 'applied_at' => $at('When it was sent.'), 'decided_at' => $at('When it was decided.'), 'decided_by' => $person,
            ]),
            'PlatformVendorDetail' => ['allOf' => [SchemaBuilder::ref('PlatformVendor'), self::all([
                'applications' => self::list('PlatformApplication'),
                'questions' => self::list('PlatformField') + ['description' => 'What plugins ask, to read the answers by.'],
            ])]],
            'PlatformInvitationRequest' => self::object(['handle' => self::str() + ['maxLength' => 255, 'description' => 'The workspace\'s @handle.']] + $terms, ['handle']),
            'PlatformVendorTerms' => self::object($terms, []),
            'PlatformApprovalRequest' => self::object($application + $terms, ['application_id']),
            'PlatformRefusalRequest' => self::object($application + $reason, ['application_id', 'reason']),
            'PlatformReasonRequest' => self::object($reason, ['reason']),
            'PlatformField' => self::all([
                'key' => self::str() + ['description' => '`<plugin>.<key>`.'], 'type' => self::str(), 'label' => $label, 'help' => $help, 'required' => self::bool(), 'choices' => $choices,
            ]),
            'PlatformRule' => self::all([
                'key' => self::str(), 'source' => self::str() + ['description' => '`core`, or the plugin that has it.'], 'type' => self::str(), 'label' => $label, 'help' => $help,
                'unit' => self::str(true), 'min' => self::int(true), 'max' => self::int(true), 'choices' => $choices, 'default' => $any, 'value' => $any,
                'is_default' => self::bool() + ['description' => 'Nobody has set it.'], 'since' => $at('Since when it is so; null for the default.'),
                'next' => ['nullable' => true] + self::all(['value' => $any, 'from' => $at('From when.')]),
            ]),
            'PlatformRuleRequest' => self::object(['value' => $any, 'from' => $at('From when, up to a year ahead; now by default.')], ['value']),
            'PlatformRuleValue' => self::all(['value' => $any, 'from' => $at('From when.'), 'set_at' => $at('When it was set.'), 'set_by' => $person]),
            'PlatformPlan' => self::all([
                'id' => self::int(), 'key' => self::str(), 'name' => $label, 'price_minor' => self::int(), 'currency' => self::str(), 'interval' => $interval, 'limits' => $limits,
                'commission_bp' => $plan['commission_bp'], 'sort' => self::int(), 'archived' => self::bool(), 'vendors' => self::int() + ['description' => 'How many vendors are on it.'],
            ]),
            'PlatformPlanRequest' => self::object(['key' => $key] + $plan, ['key', 'name']),
            'PlatformPlanUpdateRequest' => self::object($plan + ['archived' => self::bool() + ['description' => 'No vendor can be put on an archived plan; those on it stay.']], []),
            'PlatformCategory' => self::all([
                'id' => self::int(), 'parent_id' => self::int(true), 'key' => self::str(), 'name' => $label, 'sort' => self::int(),
                'level' => self::int() + ['description' => '1 to 3.'], 'fields' => $category['fields'],
            ]),
            'PlatformCategoryRequest' => self::object(['key' => $key] + $category, ['key', 'name']),
            'PlatformCategoryUpdateRequest' => self::object($category, []),
            'PlatformReportColumn' => self::all(['key' => self::str(), 'label' => $label, 'kind' => ['type' => 'string', 'enum' => ['text', 'number', 'money', 'percent', 'date']]]),
            'PlatformReport' => self::all([
                'key' => self::str(), 'label' => $label, 'columns' => self::list('PlatformReportColumn'), 'from' => self::str(), 'until' => self::str(),
                'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true], 'description' => 'At most 1000, by column key.'],
            ]),
            'PlatformPlace' => self::all([
                'id' => self::int(), 'platform' => self::all(['handle' => self::str(), 'name' => $label, 'status' => self::str()]), 'status' => $status,
                'plan' => ['nullable' => true] + self::all(['name' => $label, 'price_minor' => self::int(), 'currency' => self::str(), 'interval' => $interval, 'limits' => $limits]),
                'commission_bp' => self::int(), 'terms' => self::str() + ['description' => 'Send it back to accept exactly what you read.'],
                'invited_at' => $at('When it was invited.'), 'applied_at' => $at('When it applied or accepted.'), 'decided_at' => $at('When it was decided.'), 'reason' => self::str(true),
            ]),
            'PlatformMembership' => self::all([
                'current' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('PlatformPlace')]],
                'invitations' => self::list('PlatformPlace'),
                'last' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('PlatformPlace')]],
                'payment' => $payment,
                'still_charged' => ['type' => 'array', 'items' => self::all(['platform' => $label, 'plan' => $label]), 'description' => 'Plans this workspace is no longer on that could not be ended yet; asking the provider again ends them.'],
            ]),
            'PlatformAcceptRequest' => self::object(['terms' => self::str() + ['description' => 'The invitation\'s `terms`.']], ['terms']),
            'PlatformSignup' => self::all([
                'can_apply' => self::bool(), 'why_not' => ['nullable' => true] + self::all(['code' => self::str(), 'message' => self::str()]),
                'form' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'The platform\'s form, as a public form is: `name`, `title`, `description`, `fields`, `sections`.'],
                'questions' => self::list('PlatformField'),
            ]),
            'PlatformApplicationRequest' => self::object([
                'data' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Answers to the form, by field key.'],
                'answers' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Answers to `questions`, by key.'],
            ], []),
            'PublicPlatform' => self::all([
                'handle' => self::str(), 'name' => $label, 'about' => $label, 'takes_applications' => self::bool(), 'joins_at_once' => self::bool(),
                'categories' => ['type' => 'array', 'items' => self::all(['key' => self::str(), 'name' => $label, 'level' => self::int()])],
                'brand' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('PublicWorkspaceBrand')]],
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

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['marketplace']] + $schema];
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
        return self::object(['data' => $item], ['data']);
    }

    /** @return array<string, mixed> */
    private static function list(string $component): array
    {
        return ['type' => 'array', 'items' => SchemaBuilder::ref($component)];
    }

    /** @return array<string, mixed> */
    private static function counts(): array
    {
        return ['type' => 'object', 'additionalProperties' => self::int(), 'description' => 'How many vendors have each status.'];
    }

    /**
     * An object whose every property is always there.
     *
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private static function all(array $properties): array
    {
        return self::object($properties, array_keys($properties));
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /** @return array<string, mixed> */
    private static function int(bool $nullable = false): array
    {
        return ['type' => 'integer'] + ($nullable ? ['nullable' => true] : []);
    }

    /** @return array<string, mixed> */
    private static function str(bool $nullable = false): array
    {
        return ['type' => 'string'] + ($nullable ? ['nullable' => true] : []);
    }

    /** @return array<string, mixed> */
    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }
}
