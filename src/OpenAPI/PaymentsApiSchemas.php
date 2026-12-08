<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Payments\IntentState;

/**
 * Route and component schemas for taking customers' money (WHIT-1518, design
 * section 45 §7.6). Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: agents may read, so the GET routes are tools and nothing else is.
 */
final class PaymentsApiSchemas
{
    private const INTENTS = '/api/payments/intents';
    private const INTENT = '/api/payments/intents/{id:\d+}';

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $whole = self::data(SchemaBuilder::ref('PaymentIntentDetail'));
        $one = [200 => self::json('The payment', $whole), 404 => self::error('No such payment in this workspace')];
        $provider = [409 => self::error('Not possible in its state'), 502 => self::error('The provider refused it or didn\'t answer')];
        $query = static fn (string $name, string $description, array $schema = ['type' => 'string']): array => ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => $schema];

        return [
            self::route('GET', self::INTENTS, CorePermissions::PAYMENTS_READ, [
                'summary' => 'List the payments customers made',
                'description' => 'Money asked for through a gateway or in cash, newest first. Payments recorded by hand are in `/api/accounting/payments`.',
                'parameters' => [
                    $query('state', 'Only payments here now.', ['type' => 'string', 'enum' => self::states()]),
                    $query('gateway', 'Only payments with this gateway.'),
                    $query('problem', '`1`: only those a person has to look at.', ['type' => 'string', 'enum' => ['1']]),
                    $query('q', 'Part of the customer\'s name, the description or a reference.'),
                    $query('subject_type', 'What it is for, such as `booking`.'),
                    $query('subject_id', 'Its number.', ['type' => 'integer']),
                    $query('contact_id', 'Only this customer\'s.', ['type' => 'integer']),
                    $query('limit', 'Up to 100.', ['type' => 'integer', 'default' => 25]),
                    $query('offset', 'How many to skip.', ['type' => 'integer', 'default' => 0]),
                ],
                'responses' => [200 => self::json('The payments', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('PaymentIntent')],
                    'meta' => self::object(['total' => ['type' => 'integer'], 'limit' => ['type' => 'integer'], 'offset' => ['type' => 'integer']], ['total', 'limit', 'offset']),
                ], ['data', 'meta']))],
            ]),
            self::route('GET', self::INTENT, CorePermissions::PAYMENTS_READ, [
                'summary' => 'Get a payment, its refunds and what happened to it',
                'responses' => $one,
            ]),
            self::change('POST', self::INTENTS, CorePermissions::PAYMENTS_WRITE, [
                'summary' => 'Ask a customer for money',
                'description' => 'With a gateway the workspace turned on. Send the customer to `pay_url`, or show them `instructions`, when there are any.',
                'request' => 'PaymentIntentRequest',
                'responses' => [201 => self::json('The payment', $whole), 502 => self::error('The gateway couldn\'t start it')],
            ]),
            self::change('POST', self::INTENT . '/capture', CorePermissions::PAYMENTS_WRITE, [
                'summary' => 'Take reserved money, or mark cash as paid',
                'request' => 'PaymentAmountRequest',
                'responses' => $one + $provider,
            ]),
            self::change('POST', self::INTENT . '/void', CorePermissions::PAYMENTS_WRITE, [
                'summary' => 'Let reserved money go, or stop a payment nobody made yet',
                'responses' => $one + $provider,
            ]),
            self::change('POST', self::INTENT . '/check', CorePermissions::PAYMENTS_WRITE, [
                'summary' => 'Ask the provider where a payment is',
                'responses' => $one + $provider,
            ]),
            self::change('POST', self::INTENT . '/dealt-with', CorePermissions::PAYMENTS_WRITE, [
                'summary' => 'Say a payment\'s problem was dealt with',
                'responses' => $one,
            ]),
            self::change('POST', self::INTENT . '/refunds', CorePermissions::PAYMENTS_REFUND, [
                'summary' => 'Give a customer their money back',
                'description' => 'The way it came, by a person only. The same `request_key` is the same refund, however often it is sent.',
                'request' => 'PaymentRefundRequest',
                'responses' => [
                    201 => self::json('Given back', $whole),
                    202 => self::json('Asked for; the provider hasn\'t confirmed it', $whole),
                    404 => self::error('No such payment in this workspace'),
                ] + $provider,
            ]),
            self::change('POST', self::INTENT . '/refunds/{refund:\d+}/settle', CorePermissions::PAYMENTS_REFUND, [
                'summary' => 'Say what became of a refund the provider never confirmed',
                'request' => 'PaymentRefundSettleRequest',
                'responses' => $one,
            ]),
            self::route('GET', '/api/payments/gateways', CorePermissions::PAYMENTS_READ, [
                'summary' => 'List the ways of paying this workspace can offer',
                'description' => '`webhook_url` is only given to people who may change them.',
                'responses' => [200 => self::json('The gateways', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('PaymentGateway')]], ['data']))],
            ]),
            self::change('PATCH', '/api/payments/gateways/{gateway}', CorePermissions::PAYMENTS_SETTINGS, [
                'summary' => 'Turn a way of paying on or off, or take booking deposits with it',
                'description' => 'What you leave out stays as it is. One gateway at a time takes the deposits.',
                'request' => 'PaymentGatewayUpdateRequest',
                'responses' => [200 => self::json('The gateway', self::data(SchemaBuilder::ref('PaymentGateway'))), 404 => self::error('No such gateway here'), 409 => self::error('It is not set up')],
            ]),
            [
                'method' => 'POST', 'path' => '/api/webhooks/payments/{gateway}', 'requiredRole' => null, 'requiredPermission' => null,
                'schema' => [
                    'tags' => ['payments'],
                    'mcp' => ['expose' => false],
                    'summary' => 'A payment provider\'s notification',
                    'description' => 'Verified by the provider\'s signature over the raw body, with the workspace\'s own secret. Each one is applied once.',
                    'parameters' => [['name' => 'key', 'in' => 'query', 'required' => true, 'description' => 'Which workspace it is for, from `webhook_url`.', 'schema' => ['type' => 'string']]],
                    'responses' => [
                        200 => self::json('Taken, or nothing to do', self::data(self::object(['received' => ['type' => 'boolean', 'description' => 'Whether it was about a payment here.']], ['received']))),
                        401 => self::error('Not provably the provider\'s'),
                        404 => self::error('No such address'),
                        409 => self::error('Send it again in a moment'),
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $at = static fn (string $description, bool $nullable = true): array => ['type' => 'string', 'format' => 'date-time', 'description' => $description] + ($nullable ? ['nullable' => true] : []);
        $minor = static fn (string $description): array => ['type' => 'integer', 'description' => $description . ' In minor units: JOD 5.000 is 5000.'];
        $text = static fn (int $max, string $description = ''): array => ['type' => 'string', 'maxLength' => $max, 'nullable' => true] + ($description !== '' ? ['description' => $description] : []);
        $label = self::object(['en' => ['type' => 'string'], 'ar' => ['type' => 'string']], ['en', 'ar']);
        $intent = [
            'id' => ['type' => 'integer'],
            'reference' => ['type' => 'string', 'description' => 'Whity\'s own reference, which the provider has too.'],
            'gateway' => ['type' => 'string'],
            'gateway_label' => $label,
            'gateway_ref' => ['type' => 'string', 'nullable' => true, 'description' => 'The provider\'s reference.'],
            'subject_type' => ['type' => 'string', 'nullable' => true],
            'subject_id' => ['type' => 'integer', 'nullable' => true],
            'contact_id' => ['type' => 'integer', 'nullable' => true],
            'customer' => ['type' => 'string'],
            'description' => ['type' => 'string'],
            'amount_minor' => $minor('What was asked for.'),
            'captured_minor' => $minor('What was taken.'),
            'refunded_minor' => $minor('What was given back.'),
            'currency' => ['type' => 'string'],
            'capture' => ['type' => 'string', 'enum' => ['now', 'later']],
            'state' => ['type' => 'string', 'enum' => self::states(), 'description' => '`requires_action`: the customer hasn\'t paid. `authorised`: reserved, or promised in cash.'],
            'problem' => ['type' => 'string', 'nullable' => true, 'enum' => ['amount', 'currency', 'late', 'hold', 'refund', null], 'description' => 'What a person has to look at: another amount or currency was paid, it came too late, the reservation was lost, or a refund went wrong.'],
            'capture_by' => $at('When the reservation runs out.'),
            'expires_at' => $at('Until when the customer can pay.'),
            'created_at' => $at('When it was asked for.', false),
        ];
        $detail = self::object([
            'pay_url' => ['type' => 'string', 'nullable' => true, 'description' => 'Where the customer pays, while they can.'],
            'instructions' => ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'What the customer needs to pay by themselves.'],
            'can' => self::object([
                'capture' => ['type' => 'boolean'],
                'capture_part' => ['type' => 'boolean'],
                'void' => ['type' => 'boolean'],
                'check' => ['type' => 'boolean'],
                'refund_minor' => $minor('What can still be given back.'),
                'refund_here' => ['type' => 'boolean', 'description' => 'False: do it at the provider, and record it here.'],
                'refund_part' => ['type' => 'boolean'],
            ], ['capture', 'capture_part', 'void', 'check', 'refund_minor', 'refund_here', 'refund_part']),
            'refunds' => ['type' => 'array', 'items' => self::object([
                'id' => ['type' => 'integer'],
                'amount_minor' => $minor('This refund.'),
                'reason' => ['type' => 'string'],
                'state' => ['type' => 'string', 'enum' => ['pending', 'done', 'failed']],
                'outside' => ['type' => 'boolean', 'description' => 'Made at the provider.'],
                'by' => ['type' => 'string', 'nullable' => true],
                'gateway_ref' => ['type' => 'string', 'nullable' => true],
                'created_at' => $at('When.', false),
            ], ['id', 'amount_minor', 'reason', 'state', 'outside', 'by', 'gateway_ref', 'created_at'])],
            'events' => ['type' => 'array', 'items' => self::object([
                'type' => ['type' => 'string'],
                'amount_minor' => ['type' => 'integer', 'nullable' => true],
                'by' => ['type' => 'string', 'nullable' => true],
                'from_provider' => ['type' => 'boolean'],
                'at' => $at('When.', false),
            ], ['type', 'amount_minor', 'by', 'from_provider', 'at']), 'description' => 'What happened to it, oldest first.'],
        ], ['pay_url', 'instructions', 'can', 'refunds', 'events']);

        return [
            'PaymentIntent' => self::object($intent, array_keys($intent)),
            'PaymentIntentDetail' => ['allOf' => [SchemaBuilder::ref('PaymentIntent'), $detail]],
            'PaymentIntentRequest' => self::object([
                'gateway' => ['type' => 'string', 'description' => 'A key from `GET /api/payments/gateways`.'],
                'amount_minor' => ['minimum' => 1] + $minor('What to ask for.'),
                'currency' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 3],
                'capture' => ['type' => 'string', 'enum' => ['now', 'later'], 'description' => '`later` reserves the money; `capture` takes it.'],
                'description' => $text(200, 'What the customer reads.'),
                'contact_id' => ['type' => 'integer', 'nullable' => true],
                'email' => $text(255, 'The customer\'s; the contact\'s when left out.'),
                'subject_type' => $text(40, 'What it is for in your own words, such as `ticket`.'),
                'subject_id' => ['type' => 'integer', 'nullable' => true],
                'return_url' => $text(2000, 'Where the customer comes back to; a page that says thank you when left out.'),
                'cancel_url' => $text(2000),
                'expires_at' => $at('Until when they can pay; a week when left out.'),
            ], ['gateway', 'amount_minor', 'currency']),
            'PaymentAmountRequest' => self::object(['amount_minor' => ['nullable' => true] + $minor('Leave out for all of it.')], []),
            'PaymentRefundRequest' => self::object([
                'request_key' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9_-]{8,64}$', 'description' => 'New for each refund, and the same when you send it again.'],
                'amount_minor' => ['nullable' => true] + $minor('Leave out for all that is left.'),
                'reason' => $text(200),
                'outside' => ['type' => 'boolean', 'description' => 'Only record one made at the provider.'],
            ], ['request_key']),
            'PaymentRefundSettleRequest' => self::object(['happened' => ['type' => 'boolean']], ['happened']),
            'PaymentGateway' => self::object([
                'key' => ['type' => 'string'],
                'label' => $label,
                'enabled' => ['type' => 'boolean'],
                'ready' => ['type' => 'boolean', 'description' => 'Set up in its plugin.'],
                'deposits' => ['type' => 'string', 'nullable' => true, 'enum' => ['now', 'hold', null], 'description' => 'Takes the booking deposits, or reserves them until the visit.'],
                'webhook_url' => ['type' => 'string', 'nullable' => true, 'description' => 'Where the provider sends its notifications. Null when the gateway has its own address for them.'],
                'can' => self::object([
                    'redirect' => ['type' => 'boolean', 'description' => 'The customer pays on the provider\'s page.'],
                    'push_payment' => ['type' => 'boolean', 'description' => 'The customer sends the money from their bank\'s app.'],
                    'holds' => ['type' => 'boolean'],
                    'hold_days' => ['type' => 'integer', 'nullable' => true],
                    'partial_capture' => ['type' => 'boolean'],
                    'refunds' => ['type' => 'boolean'],
                    'partial_refund' => ['type' => 'boolean'],
                    'currencies' => ['type' => 'array', 'nullable' => true, 'items' => ['type' => 'string'], 'description' => 'Null takes any.'],
                ], ['redirect', 'push_payment', 'holds', 'hold_days', 'partial_capture', 'refunds', 'partial_refund', 'currencies']),
            ], ['key', 'label', 'enabled', 'ready', 'deposits', 'webhook_url', 'can']),
            'PaymentGatewayUpdateRequest' => self::object([
                'enabled' => ['type' => 'boolean'],
                'deposits' => ['type' => 'string', 'nullable' => true, 'enum' => ['now', 'hold', null]],
            ], []),
        ];
    }

    /** @return list<string> */
    private static function states(): array
    {
        return array_map(static fn (IntentState $state): string => $state->value, IntentState::cases());
    }

    /**
     * A change, which is not for agents: no MCP tool.
     *
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function change(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [422 => self::error('A value that doesn\'t look right')];

        return self::route($method, $path, $permission, ['mcp' => ['expose' => false]] + $schema);
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['payments']] + $schema];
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

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }
}
