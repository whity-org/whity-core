<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for outgoing webhooks (WHIT-1505, design section
 * 46 §4). Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: agents may read the state and the log (section 46 §9), so the GET routes
 * are tools and nothing else is.
 */
final class WebhooksApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $webhook = SchemaBuilder::ref('Webhook');
        $withSecret = ['allOf' => [$webhook, self::object(['secret' => ['type' => 'string', 'description' => 'In this answer only. It starts with `whsec_`.']], ['secret'])]];
        $notFound = [404 => self::error('No such webhook in this workspace')];
        $delivery = self::data(SchemaBuilder::ref('WebhookDelivery'));
        $conflict = [409 => self::error('Not possible in its state')];
        $limited = [429 => self::error('Too many sends in a minute')];

        return [
            self::read('/api/connections/webhooks', [
                'summary' => 'List the webhooks',
                'description' => 'The other programs this workspace tells when something happens, by name. An agent sees an address\'s host only.',
                'responses' => [200 => self::json('The webhooks', self::object([
                    'data' => ['type' => 'array', 'items' => $webhook],
                    'meta' => self::object(['most' => ['type' => 'integer', 'description' => 'How many a workspace can have.']], ['most']),
                ], ['data', 'meta']))],
            ]),
            self::read('/api/connections/webhooks/events', [
                'summary' => 'List the events a webhook can be told about',
                'description' => 'Each with the JSON Schema of its delivery and an example. `can_choose` is false for one about records you can\'t see.',
                'responses' => [200 => self::json('The events', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('WebhookEvent')]], ['data']))],
            ]),
            self::read('/api/connections/webhooks/{id:\d+}', [
                'summary' => 'Get a webhook and what it was sent lately',
                'responses' => [200 => self::json('The webhook, with its newest deliveries', self::data(['allOf' => [$webhook, SchemaBuilder::ref('WebhookDeliveryPage')]]))] + $notFound,
            ]),
            self::read('/api/connections/webhooks/{id:\d+}/deliveries', [
                'summary' => 'List what a webhook was sent',
                'description' => 'Newest first, for 30 days, with every attempt and the code that came back.',
                'parameters' => [['name' => 'before', 'in' => 'query', 'required' => false, 'description' => 'Only deliveries before this id.', 'schema' => ['type' => 'integer']]],
                'responses' => [200 => self::json('The deliveries', self::data(SchemaBuilder::ref('WebhookDeliveryPage')))] + $notFound,
            ]),
            self::write('POST', '/api/connections/webhooks', [
                'summary' => 'Make a webhook',
                'description' => 'An https address on the public internet, and the events it is told about. You can choose only events about records you can see.',
                'request' => 'WebhookRequest',
                'responses' => [201 => self::json('The webhook, with its secret', self::data($withSecret)), 409 => self::error('The workspace has as many as it can')],
            ]),
            self::write('PATCH', '/api/connections/webhooks/{id:\d+}', [
                'summary' => 'Change a webhook',
                'description' => 'What you leave out stays as it is. Changing more than its name makes you its owner: it then sends what you may see.',
                'request' => 'WebhookUpdateRequest',
                'responses' => [200 => self::json('The webhook', self::data($webhook))] + $notFound,
            ]),
            self::write('DELETE', '/api/connections/webhooks/{id:\d+}', [
                'summary' => 'Delete a webhook and its log',
                'responses' => [200 => self::json('Deleted', self::data(self::object(['id' => ['type' => 'integer'], 'deleted' => ['type' => 'boolean']], ['id', 'deleted'])))] + $notFound,
            ]),
            self::write('POST', '/api/connections/webhooks/{id:\d+}/secret', [
                'summary' => 'Replace a webhook\'s secret',
                'description' => 'For 3 days deliveries are signed with both the old secret and the new one, so the program can be changed over.',
                'responses' => [200 => self::json('The webhook, with its new secret', self::data($withSecret))] + $notFound,
            ]),
            self::write('POST', '/api/connections/webhooks/{id:\d+}/pause', [
                'summary' => 'Pause a webhook',
                'description' => 'Nothing is sent while it is paused, and what happens meanwhile is not sent later.',
                'responses' => [200 => self::json('The webhook', self::data($webhook))] + $notFound,
            ]),
            self::write('POST', '/api/connections/webhooks/{id:\d+}/resume', [
                'summary' => 'Resume a paused webhook',
                'responses' => [200 => self::json('The webhook', self::data($webhook))] + $notFound,
            ]),
            self::write('POST', '/api/connections/webhooks/{id:\d+}/test', [
                'summary' => 'Send a test now',
                'description' => 'A `webhook.test` delivery, sent once and signed like any other.',
                'responses' => [200 => self::json('The delivery, with what came back', $delivery)] + $notFound + $limited,
            ]),
            self::write('POST', '/api/connections/webhooks/{id:\d+}/deliveries/{delivery:\d+}/send', [
                'summary' => 'Send a delivery again now',
                'description' => 'With the same `webhook-id`, and the record as it is now when the webhook sends it in full.',
                'responses' => [200 => self::json('The delivery, with what came back', $delivery)] + $notFound + $conflict + $limited,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $events = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Names from `GET /api/connections/webhooks/events`.'];
        $at = static fn (string $description, bool $nullable = true): array => ['type' => 'string', 'format' => 'date-time', 'description' => $description] + ($nullable ? ['nullable' => true] : []);
        $fields = [
            'name' => ['type' => 'string', 'maxLength' => 120],
            'url' => ['type' => 'string', 'maxLength' => 2000, 'description' => 'Starting with https://, on the public internet.'],
            'events' => $events,
            'full_record' => ['type' => 'boolean', 'description' => 'Send the record too, as its owner may see it. Off: the kind, the id and a link.'],
        ];

        return [
            'WebhookRequest' => self::object($fields, ['name', 'url', 'events']),
            'WebhookUpdateRequest' => self::object($fields, []),
            'Webhook' => self::object([
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'host' => ['type' => 'string'],
                'url' => ['type' => 'string', 'nullable' => true, 'description' => 'The whole address; null for an agent.'],
                'events' => $events,
                'full_record' => ['type' => 'boolean'],
                'owner' => ['nullable' => true, 'allOf' => [self::object(['profile_id' => ['type' => 'integer'], 'name' => ['type' => 'string']], ['profile_id', 'name'])], 'description' => 'Whose permissions decide what is sent.'],
                'status' => ['type' => 'string', 'enum' => ['active', 'failing', 'paused'], 'description' => '`failing`: the last delivery wasn\'t taken, and Whity keeps trying.'],
                'paused_at' => $at('When it was paused.'),
                'pause_reason' => ['type' => 'string', 'nullable' => true, 'enum' => ['person', 'failing', 'gone', 'owner', null], 'description' => '`person`: someone paused it. `failing`: nothing was taken for 3 days. `gone`: the program answered 410. `owner`: its owner can no longer see what it is about.'],
                'old_secret_until' => $at('Until when the secret before this one signs too.'),
                'last_attempt_at' => $at('When something was last sent.'),
                'last_success_at' => $at('When something was last taken.'),
                'created_at' => $at('When it was made.', false),
            ], ['id', 'name', 'host', 'url', 'events', 'full_record', 'owner', 'status', 'paused_at', 'pause_reason', 'old_secret_until', 'last_attempt_at', 'last_success_at', 'created_at']),
            'WebhookDelivery' => self::object([
                'id' => ['type' => 'integer'],
                'message_id' => ['type' => 'string', 'description' => 'The `webhook-id` header, the same each time it is sent.'],
                'event' => ['type' => 'string', 'description' => 'The event, or `webhook.test`.'],
                'record' => ['type' => 'string', 'nullable' => true],
                'record_id' => ['type' => 'integer', 'nullable' => true],
                'status' => ['type' => 'string', 'enum' => ['pending', 'sent', 'failed']],
                'attempts' => ['type' => 'array', 'items' => self::object([
                    'at' => $at('When.', false),
                    'code' => ['type' => 'integer', 'nullable' => true, 'description' => 'The response code; null when nothing answered.'],
                    'ms' => ['type' => 'integer'],
                    'reason' => ['type' => 'string', 'nullable' => true, 'enum' => ['address', 'connect', 'timeout', 'certificate', null], 'description' => 'Why nothing answered.'],
                ], ['at', 'code', 'ms', 'reason'])],
                'next_attempt_at' => $at('When Whity tries again.'),
                'happened_at' => $at('When the event happened.', false),
            ], ['id', 'message_id', 'event', 'record', 'record_id', 'status', 'attempts', 'next_attempt_at', 'happened_at']),
            'WebhookDeliveryPage' => self::object([
                'deliveries' => ['type' => 'array', 'items' => SchemaBuilder::ref('WebhookDelivery')],
                'more' => ['type' => 'boolean'],
            ], ['deliveries', 'more']),
            'WebhookEvent' => self::object([
                'name' => ['type' => 'string'],
                'group' => ['type' => 'string', 'enum' => ['sales', 'money', 'stock']],
                'record' => ['type' => 'string'],
                'words' => ['type' => 'string'],
                'permission' => ['type' => 'string', 'description' => 'What its owner must hold.'],
                'can_choose' => ['type' => 'boolean'],
                'schema' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'The JSON Schema of the delivery\'s body.'],
                'example' => ['type' => 'object', 'additionalProperties' => true],
            ], ['name', 'group', 'record', 'words', 'permission', 'can_choose', 'schema', 'example']),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function read(string $path, array $schema): array
    {
        return self::route('GET', $path, $schema);
    }

    /**
     * A change, which only a person makes: no MCP tool.
     *
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function write(string $method, string $path, array $schema): array
    {
        $schema['responses'] += [422 => self::error('A value that doesn\'t look right')];

        return self::route($method, $path, ['mcp' => ['expose' => false]] + $schema);
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => 'webhooks:manage', 'schema' => ['tags' => ['webhooks']] + $schema];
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
