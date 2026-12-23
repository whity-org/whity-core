<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for one customer across workspaces (WHIT-1593,
 * design section 45 §5.4). Kept apart from {@see CoreApiSchemas}, which merges
 * these in.
 *
 * The `/api/me` routes are the person's own and unpermissioned: each is bound to
 * the caller and the workspaces they are a member of. Giving or taking back a
 * consent, and the export, are a person's own acts, so agents don't get them.
 */
final class CustomerAccountApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $own = [401 => self::error('Sign in to see your account')];
        $person = ['mcp' => ['expose' => false]];

        return [
            self::route('GET', '/api/me/platforms', null, [
                'summary' => 'List the platforms you are a customer of',
                'description' => 'You become a platform\'s customer the first time you become a customer of its owner or of one of its vendors.',
                'responses' => [200 => self::json('Your platforms', self::data(self::list('MyPlatform')))] + $own,
            ]),
            self::route('GET', '/api/me/orders', null, [
                'summary' => 'Your bookings and invoices from every workspace you are a customer of',
                'description' => 'The same records each workspace\'s customer area shows you, in one list. Each one says which workspace it is from.',
                'parameters' => [
                    self::param('when', 'string', 'upcoming (the default) or past: which bookings.'),
                    self::param('platform', 'integer', 'Only the workspaces on this platform, one you are a customer of.'),
                ],
                'responses' => [
                    200 => self::json('Your orders', self::data(SchemaBuilder::ref('MyOrders'))),
                    404 => self::error('Not a platform you are a customer of'),
                    422 => self::error('A value that doesn\'t look right'),
                ] + $own,
            ]),
            self::route('GET', '/api/me/consents', null, [
                'summary' => 'What you agreed to, for each workspace and platform you are a customer of',
                'description' => 'Each purpose you can turn on or off, with your latest answer. What your own orders need is not a choice: '
                    . 'a vendor sees your name, phone, address and notes of its own orders until `fulfil_days` after an order closes.',
                'responses' => [200 => self::json('Your consents', self::data(SchemaBuilder::ref('MyConsents')))] + $own,
            ]),
            self::route('POST', '/api/me/consents', null, $person + [
                'summary' => 'Give or take back a consent',
                'description' => 'Saying the same again changes nothing. Taking one back stops new use from now on; it deletes nothing a vendor already keeps, such as its invoices.',
                'request' => 'ConsentAnswerRequest',
                'responses' => [
                    200 => self::json('Your answer', self::data(SchemaBuilder::ref('ConsentAnswer'))),
                    404 => self::error('Not a workspace or platform you are a customer of'),
                    422 => self::error('A value that doesn\'t look right, or a purpose that isn\'t a choice'),
                ] + $own,
            ]),
            self::route('GET', '/api/me/export', null, $person + [
                'summary' => 'Download everything about you as a customer',
                'description' => 'A JSON file: your account, your platforms, every consent you gave or took back, and from each workspace your bookings, bills and forms, and what you wrote yourself in private chats.',
                'responses' => [
                    200 => ['description' => 'The file', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'additionalProperties' => true]]]],
                    429 => self::error('Too many for now'),
                ] + $own,
            ]),
            self::route('GET', '/api/platform/customers', 'platform:read', [
                'tags' => ['marketplace'],
                'summary' => 'List the platform\'s customers',
                'description' => 'People who are customers of the platform\'s owner or of its vendors, newest first: their names and email, for support.',
                'parameters' => [
                    self::param('status', 'string', 'active or blocked.'),
                    self::param('limit', 'integer', 'How many, 50 by default, 100 at most.'),
                    self::param('offset', 'integer', 'How many to skip.'),
                ],
                'responses' => [
                    200 => self::json('The customers', self::object(['data' => self::list('PlatformCustomer'), 'meta' => self::all(['total' => self::int()])], ['data', 'meta'])),
                    403 => self::error('Insufficient permissions'),
                    404 => self::error('This workspace has no platform'),
                    422 => self::error('A value that doesn\'t look right'),
                ] + $own,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $label = self::all(['en' => self::str(), 'ar' => self::str()]);
        $at = static fn (string $what): array => ['type' => 'string', 'format' => 'date-time', 'nullable' => true, 'description' => $what];
        $workspace = self::all([
            'id' => self::int(),
            'name' => self::str(),
            'handle' => self::str(),
            'area' => self::bool() + ['description' => 'Whether its customer area is on, so a link can open it.'],
            'platform_id' => self::int(true) + ['description' => 'The platform it sells on or owns.'],
        ]);
        $consent = self::all([
            'key' => self::str(),
            'label' => $label,
            'text' => $label,
            'version' => self::str(),
            'granted' => self::bool(),
            'at' => $at('When you last answered; null if you never did.'),
        ]);
        $scope = static fn (string $what): array => self::all([
            'id' => self::int(),
            'name' => self::str(),
            'handle' => self::str() + ['description' => $what],
            'consents' => ['type' => 'array', 'items' => $consent],
        ]);

        return [
            'MyPlatform' => self::all([
                'id' => self::int(),
                'name' => self::str(),
                'handle' => self::str() + ['description' => 'The @handle of the workspace that owns it.'],
                'status' => ['type' => 'string', 'enum' => ['active', 'blocked']],
                'joined_at' => ['type' => 'string', 'format' => 'date-time'],
                'marketing' => self::bool(),
                'share' => self::bool(),
            ]),
            'MyOrders' => self::all([
                'workspaces' => ['type' => 'array', 'items' => $workspace],
                'bookings' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true, 'properties' => ['workspace' => $workspace], 'required' => ['workspace'],
                    'description' => 'A booking as the workspace\'s customer area shows it, with the workspace it is from.']],
                'invoices' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true, 'properties' => ['workspace' => $workspace], 'required' => ['workspace'],
                    'description' => 'An invoice as the workspace\'s customer area shows it, with the workspace it is from.']],
            ]),
            'MyConsents' => self::all([
                'fulfil_days' => self::int() + ['description' => 'How many days after an order closes its vendor still sees what it needs.'],
                'platforms' => ['type' => 'array', 'items' => $scope('The @handle of the workspace that owns it.')],
                'workspaces' => ['type' => 'array', 'items' => $scope('The workspace\'s @handle.')],
            ]),
            'ConsentAnswerRequest' => self::all([
                'scope' => ['type' => 'string', 'enum' => ['workspace', 'platform']],
                'id' => self::int() + ['description' => 'The workspace\'s or the platform\'s id.'],
                'purpose' => self::str() + ['description' => 'marketing, profile_share (platforms), or a plugin\'s `<plugin>.<name>`.'],
                'granted' => self::bool(),
            ]),
            'ConsentAnswer' => self::all([
                'scope' => ['type' => 'string', 'enum' => ['workspace', 'platform']],
                'id' => self::int(),
                'purpose' => self::str(),
                'granted' => self::bool(),
                'at' => ['type' => 'string', 'format' => 'date-time'],
            ]),
            'PlatformCustomer' => self::all([
                'profile_id' => self::int(),
                'name' => self::str(),
                'email' => self::str(true),
                'status' => ['type' => 'string', 'enum' => ['active', 'blocked']],
                'joined_at' => ['type' => 'string', 'format' => 'date-time'],
                'marketing' => self::bool() + ['description' => 'Whether they agreed to the platform\'s marketing.'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, ?string $permission, array $schema): array
    {
        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['me']] + $schema + ($permission === null ? ['session' => 'required'] : [])];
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

    /**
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
