<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for connected products (WHIT-1583, design
 * section 46 X5, docs/design/46-connector-framework.md). Kept apart from
 * {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: agents may read a connection's state and log (section 46 §9), so the
 * GET routes are tools and nothing else is. No answer carries a secret.
 */
final class ConnectorsApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $connection = SchemaBuilder::ref('ProductConnection');
        $one = [200 => self::json('The connection', self::data($connection))];
        $notFound = [404 => self::error('No such connection in this workspace')];
        $conflict = [409 => self::error('Not possible in its state')];
        $refused = [502 => self::error('The other product refused or could not be reached')];
        $withUrl = self::object(['data' => $connection, 'authorize_url' => ['type' => 'string', 'description' => 'Where to send the person to sign in to the other product.']], ['data']);

        return [
            self::read('/api/connections/products', [
                'summary' => 'List the connected products',
                'description' => 'The workspace\'s connections to other products, and the products its plugins offer.',
                'responses' => [200 => self::json('The connections', self::object([
                    'data' => ['type' => 'array', 'items' => $connection],
                    'offered' => ['type' => 'array', 'items' => SchemaBuilder::ref('OfferedProduct')],
                    'meta' => self::object([
                        'most' => ['type' => 'integer', 'description' => 'How many a workspace can have.'],
                        'redirect_uri' => ['type' => 'string', 'description' => 'The address to register with the other product for its sign-in.'],
                    ], ['most', 'redirect_uri']),
                ], ['data', 'offered', 'meta']))],
            ]),
            self::read('/api/connections/products/{id:\d+}', [
                'summary' => 'Show a connection',
                'description' => 'Its state, its sync jobs, how many records are linked and the newest lines of its log.',
                'responses' => [200 => self::json('The connection', self::data(['allOf' => [$connection, self::object([
                    'jobs' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProductSyncJob')],
                    'links' => ['type' => 'integer', 'description' => 'How many records are linked.'],
                    'unsure' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProductUnsureRecord'), 'description' => 'Records that were sent and got no answer, because the sync was stopped or the other side was silent three times. They may be there already.'],
                    'not_sent' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProductUnsureRecord'), 'description' => 'Changes to linked records that got no answer three times, so they were set aside.'],
                    'log' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProductSyncLogLine')],
                ], ['jobs', 'links', 'unsure', 'not_sent', 'log'])]]))] + $notFound,
            ]),
            self::read('/api/connections/products/{id:\d+}/log', [
                'summary' => 'Read a connection\'s log',
                'description' => 'Newest first, kept for 30 days.',
                'parameters' => [['name' => 'before', 'in' => 'query', 'required' => false, 'description' => 'Only lines before this id.', 'schema' => ['type' => 'integer']]],
                'responses' => [200 => self::json('The log', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('ProductSyncLogLine')]], ['data']))] + $notFound,
            ]),
            self::write('POST', '/api/connections/products', [
                'summary' => 'Connect a product',
                'description' => 'With a key, Whity checks it with the product and shows the first sync before anything is written. With a sign-in, the answer says where to send the person.',
                'request' => 'ProductConnectionRequest',
                'responses' => [201 => self::json('The connection', $withUrl), 404 => self::error('The product is not offered in this workspace')] + $conflict + $refused,
            ]),
            self::write('POST', '/api/connections/products/oauth', [
                'summary' => 'Finish signing in to a product',
                'description' => 'The code and state the product sent back to the sign-in page. A state is used once and lasts 15 minutes.',
                'request' => 'ProductOAuthFinishRequest',
                'responses' => $one + [400 => self::error('The product did not give access'), 410 => self::error('The sign-in is too old or was used')] + $conflict + $refused,
            ]),
            self::write('PATCH', '/api/connections/products/{id:\d+}', [
                'summary' => 'Change a connection',
                'description' => 'Its name.',
                'request' => 'ProductConnectionUpdateRequest',
                'responses' => $one + $notFound,
            ]),
            self::write('DELETE', '/api/connections/products/{id:\d+}', [
                'summary' => 'Delete a connection',
                'description' => 'Only one that is disconnected or was never signed in. Its log and links go; the records stay.',
                'responses' => [200 => self::json('Deleted', self::data(self::object(['deleted' => ['type' => 'boolean']], ['deleted'])))] + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/sign-in', [
                'summary' => 'Sign in to a product again',
                'description' => 'With a new key, or by starting the product\'s sign-in again. It must be the same account.',
                'request' => 'ProductSignInRequest',
                'responses' => [200 => self::json('The connection', $withUrl)] + $notFound + $conflict + $refused,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/accept', [
                'summary' => 'Accept the first sync',
                'description' => 'After looking at the preview: syncing starts.',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/sync', [
                'summary' => 'Sync now',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/unsure/{record:\d+}/send', [
                'summary' => 'Send an unsure record again, or a change that was set aside',
                'description' => 'After a person looked and the other product doesn\'t have it. If it does, it is there twice afterwards. A change to a linked record is safe to send again.',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/unsure/{record:\d+}/link', [
                'summary' => 'Link an unsure record with the one that is there',
                'description' => 'After a person looked and it is there already. The product is asked first whether it still has it.',
                'request' => 'ProductFoundRequest',
                'responses' => $one + $notFound + $conflict + $refused,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/unsure/{record:\d+}/leave', [
                'summary' => 'Leave a record that waits, and don\'t send it',
                'description' => 'A new record is never sent by itself afterwards, later edits included. A change is dropped, and the next edit goes out.',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/pause', [
                'summary' => 'Pause a connection',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/resume', [
                'summary' => 'Resume a connection',
                'responses' => $one + $notFound + $conflict,
            ]),
            self::write('POST', '/api/connections/products/{id:\d+}/disconnect', [
                'summary' => 'Disconnect a product',
                'description' => 'Syncing stops and Whity forgets the sign-in. What was synced stays on both sides.',
                'responses' => $one + $notFound + $conflict,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $at = static fn (string $description, bool $nullable = true): array => ['type' => 'string', 'format' => 'date-time', 'description' => $description] + ($nullable ? ['nullable' => true] : []);
        $label = self::object(['en' => ['type' => 'string'], 'ar' => ['type' => 'string']], ['en', 'ar']);
        $direction = ['type' => 'string', 'enum' => ['in', 'out'], 'description' => '`in`: into Whity. `out`: from Whity.'];
        $values = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'The sign-in fields the product asks for, by key.'];

        return [
            'ProductConnection' => self::object([
                'id' => ['type' => 'integer'],
                'provider' => ['type' => 'string'],
                'product' => $label,
                'offered' => ['type' => 'boolean', 'description' => 'False when its plugin is off: nothing syncs.'],
                'name' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['connecting', 'preview', 'active', 'paused', 'needs_sign_in', 'failing', 'disconnected']],
                'sign_in' => ['type' => 'string', 'enum' => ['oauth2', 'api_key']],
                'account' => ['type' => 'string', 'nullable' => true, 'description' => 'The account on the other side, in words.'],
                'scopes' => ['type' => 'array', 'items' => ['type' => 'string']],
                'profile_id' => ['type' => 'integer', 'description' => 'Who connected it.'],
                'preview' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => true, 'description' => 'The first sync\'s counts per job.'],
                'last_error' => ['type' => 'string', 'nullable' => true],
                'attention_since' => $at('Since when it needs someone.'),
                'last_sync_at' => $at('When it last synced.'),
                'disconnected_at' => $at('When it was disconnected.'),
                'created_at' => $at('When it was made.', false),
            ], ['id', 'provider', 'product', 'offered', 'name', 'status', 'sign_in', 'account', 'scopes', 'profile_id', 'preview', 'last_error', 'attention_since', 'last_sync_at', 'disconnected_at', 'created_at']),
            'OfferedProduct' => self::object([
                'key' => ['type' => 'string'],
                'label' => $label,
                'sign_in' => self::object([
                    'kind' => ['type' => 'string', 'enum' => ['oauth2', 'api_key']],
                    'fields' => ['type' => 'array', 'items' => self::object([
                        'key' => ['type' => 'string'],
                        'label' => $label,
                        'secret' => ['type' => 'boolean'],
                        'url' => ['type' => 'boolean'],
                    ], ['key', 'label', 'secret', 'url'])],
                    'scopes' => ['type' => 'array', 'items' => ['type' => 'string']],
                ], ['kind']),
                'jobs' => ['type' => 'array', 'items' => self::object([
                    'key' => ['type' => 'string'],
                    'label' => $label,
                    'record_type' => ['type' => 'string'],
                    'direction' => $direction,
                    'every_minutes' => ['type' => 'integer'],
                ], ['key', 'label', 'record_type', 'direction', 'every_minutes'])],
            ], ['key', 'label', 'sign_in', 'jobs']),
            'ProductSyncJob' => self::object([
                'key' => ['type' => 'string'],
                'label' => ['nullable' => true, 'allOf' => [$label]],
                'record_type' => ['type' => 'string', 'nullable' => true],
                'direction' => ['nullable' => true] + $direction,
                'every_minutes' => ['type' => 'integer', 'nullable' => true],
                'next_run_at' => $at('When it runs next.'),
                'last_run_at' => $at('When it last ran.'),
                'last_success_at' => $at('When it last worked.'),
                'failures' => ['type' => 'integer'],
                'last_error' => ['type' => 'string', 'nullable' => true],
            ], ['key', 'label', 'record_type', 'direction', 'every_minutes', 'next_run_at', 'last_run_at', 'last_success_at', 'failures', 'last_error']),
            'ProductUnsureRecord' => self::object([
                'id' => ['type' => 'integer'],
                'record_type' => ['type' => 'string'],
                'whity_id' => ['type' => 'integer'],
                'name' => ['type' => 'string', 'nullable' => true, 'description' => 'Null when you may not see that kind of record.'],
                'twice' => ['type' => 'boolean', 'description' => 'The other side has it more than once, so it is not linked and can\'t be sent again.'],
                'found' => ['type' => 'object', 'nullable' => true, 'description' => 'A record there that looks like this one, where the product can be asked for it.', 'properties' => [
                    'id' => ['type' => 'string'],
                    'name' => ['type' => 'string', 'nullable' => true],
                ], 'required' => ['id', 'name']],
                'since' => $at('When it was being sent.'),
            ], ['id', 'record_type', 'whity_id', 'name', 'twice', 'found', 'since']),
            'ProductFoundRequest' => self::object([
                'found' => ['type' => 'string', 'maxLength' => 255, 'description' => 'The `found.id` that was shown.'],
            ], ['found']),
            'ProductSyncLogLine' => self::object([
                'id' => ['type' => 'integer'],
                'job' => ['type' => 'string', 'nullable' => true],
                'kind' => ['type' => 'string', 'description' => 'Such as `run`, `record`, `unlinked`, `sign_in`, `accepted`.'],
                'level' => ['type' => 'string', 'description' => '`info` or `error`.'],
                'message' => ['type' => 'string', 'nullable' => true],
                'counts' => ['type' => 'object', 'nullable' => true, 'additionalProperties' => ['type' => 'integer']],
                'record_type' => ['type' => 'string', 'nullable' => true],
                'whity_id' => ['type' => 'integer', 'nullable' => true],
                'external_id' => ['type' => 'string', 'nullable' => true],
                'created_at' => $at('When.', false),
            ], ['id', 'job', 'kind', 'level', 'message', 'counts', 'record_type', 'whity_id', 'external_id', 'created_at']),
            'ProductConnectionRequest' => self::object([
                'provider' => ['type' => 'string'],
                'name' => ['type' => 'string', 'maxLength' => 120],
                'values' => $values,
            ], ['provider']),
            'ProductOAuthFinishRequest' => self::object([
                'state' => ['type' => 'string', 'maxLength' => 200],
                'code' => ['type' => 'string', 'maxLength' => 4000],
                'error' => ['type' => 'string', 'description' => 'Sent back by the product when the person said no.'],
            ], []),
            'ProductConnectionUpdateRequest' => self::object([
                'name' => ['type' => 'string', 'maxLength' => 120],
            ], ['name']),
            'ProductSignInRequest' => self::object(['values' => $values], []),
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

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => 'connections:manage', 'schema' => ['tags' => ['connections']] + $schema];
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
