<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Routes and components of the remote relay: phones reach the Whity desktop
 * app through the workspace's core (whity-desktop ADR 0006, WHIT-1672). Kept
 * apart from {@see CoreApiSchemas}, which merges these in.
 *
 * Self-scoped, no permission: desktop routes take the desktop's device token
 * (from POST /api/v1/devices/token), phone routes a person's own sign-in, and
 * each refuses the other kind with 403. Not offered to agents.
 */
final class RemoteApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['remote'];
        $pairing = self::data(SchemaBuilder::ref('RemotePairing'));
        $pairings = self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('RemotePairing')]], ['data']);
        $notFound = [404 => self::error('Not one of the caller\'s live pairings')];
        $gone = [204 => ['description' => 'Removed, or already gone']];
        $locked = [423 => self::error('This computer is revoked or its sign-in has expired')];

        return [
            self::route('POST', '/api/remote/desktop/codes', [
                'summary' => 'Store the hash of a pairing code (desktop)',
                'description' => 'The lowercase hex SHA-256 of the one-time code the desktop shows in its QR; core never sees the code. Valid 120 seconds, used once, '
                    . 'dead after five wrong tries; a new one replaces the device\'s earlier one.',
                'tags' => $tags,
                'request' => 'RemoteCodeRequest',
                'responses' => [
                    201 => self::json('Stored', self::data(self::object(['expires_at' => self::dateTime()], ['expires_at']))),
                    422 => self::error('Not a lowercase hex SHA-256'),
                ] + $locked + self::auth(),
            ]),
            self::route('GET', '/api/remote/desktop/pairings', [
                'summary' => 'This desktop\'s pairings (desktop)',
                'description' => 'Pending and active, oldest first. Expired, revoked and cut pairings never appear.',
                'tags' => $tags,
                'responses' => [200 => self::json('The pairings', $pairings)] + $locked + self::auth(),
            ]),
            self::route('POST', '/api/remote/desktop/pairings/{id}/confirm', [
                'summary' => 'Confirm a phone at the desktop (desktop)',
                'description' => 'Pending becomes active. Confirming an active pairing returns it as it is.',
                'tags' => $tags,
                'responses' => [200 => self::json('The pairing', $pairing)] + $notFound + $locked + self::auth(),
            ]),
            self::route('DELETE', '/api/remote/desktop/pairings/{id}', [
                'summary' => 'Remove a pairing (desktop)',
                'tags' => $tags,
                'responses' => $gone + $locked + self::auth(),
            ]),
            self::route('POST', '/api/remote/desktop/push', [
                'summary' => 'Wake the paired phones (desktop)',
                'description' => 'A push to the phone of each active pairing saying only "<desktop name> needs you", with data {type: remote.wake, pairing}. '
                    . 'At most one per pairing every 30 seconds; extra calls send nothing.',
                'tags' => $tags,
                'responses' => [202 => self::json('How many phones took it', self::data(self::object(['sent' => self::int()], ['sent'])))] + $locked + self::auth(),
            ]),
            self::route('POST', '/api/remote/phone/pairings', [
                'summary' => 'Pair with a desktop by its code (phone)',
                'description' => 'Only the person the desktop works as, an active member, with the desktop\'s live code. A desktop holds at most 10 pairings. '
                    . 'The pairing waits for confirming at the desktop for 10 minutes.',
                'tags' => $tags,
                'request' => 'RemotePairRequest',
                'responses' => [
                    201 => self::json('The pending pairing', $pairing),
                    409 => self::error('The desktop has 10 pairings already'),
                    422 => self::error('A wrong, used or expired code, or a value that doesn\'t look right'),
                ] + self::auth(),
            ]),
            self::route('GET', '/api/remote/phone/pairings', [
                'summary' => 'The pairings made from this sign-in (phone)',
                'tags' => $tags,
                'responses' => [200 => self::json('The pairings', $pairings)] + self::auth(),
            ]),
            self::route('DELETE', '/api/remote/phone/pairings/{id}', [
                'summary' => 'Remove a pairing (phone)',
                'tags' => $tags,
                'responses' => $gone + self::auth(),
            ]),
            self::route('POST', '/api/remote/frames', [
                'summary' => 'Send a frame to the other party of an active pairing',
                'description' => 'Opaque ciphertext, at most 256 KiB decoded, kept five minutes. At most 120 a minute per pairing and direction.',
                'tags' => $tags,
                'request' => 'RemoteFrameRequest',
                'responses' => [
                    202 => self::json('Stored', self::data(self::object(['seq' => self::int()], ['seq']))),
                    409 => self::error('The pairing is not confirmed yet'),
                    413 => self::error('Over 256 KiB'),
                    422 => self::error('Not a pairing id, or not base64'),
                    429 => self::error('Too many frames; see Retry-After'),
                ] + $notFound + $locked + self::auth(),
            ]),
            self::route('GET', '/api/remote/frames', [
                'summary' => 'Frames waiting for the caller',
                'description' => 'After `seq`, oldest first, at most 100. With `wait`, holds up to that many seconds (at most 25) for a frame. `next` is the highest seq returned, or `after`. Only a few callers wait at once, each person with one computer and one phone. One that finds no place gets an empty answer at once, or 429, and asks again after `Retry-After`; frames that are already there always come at once.',
                'tags' => $tags,
                'parameters' => [
                    self::param('after', 'integer', 'The last seq the caller has; 0 to start.'),
                    self::param('wait', 'integer', 'Seconds to wait when nothing is waiting, 0 to 25.'),
                ],
                'responses' => [
                    200 => self::json('The frames', self::object([
                        'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('RemoteFrame')],
                        'next' => self::int(),
                    ], ['data', 'next'])),
                    422 => self::error('after or wait is not a whole number'),
                    429 => self::error('No place to wait for a frame; see Retry-After'),
                ] + $locked + self::auth(),
            ]),
            self::route('GET', '/api/remote/subscribe', [
                'summary' => 'The caller\'s private topic on the live hub',
                'description' => 'A subscriber token for exactly the caller\'s topic, where core says {remote: frames, seq} as a frame arrives. 404 when the workspace has no hub: poll GET /remote/frames.',
                'tags' => $tags,
                'responses' => [
                    200 => self::json('The hub, topic and token', self::data(self::object([
                        'hub' => self::str(), 'topic' => self::str(), 'token' => self::str(), 'expires_in' => self::int(),
                    ], ['hub', 'topic', 'token', 'expires_in']))),
                    404 => self::error('No live hub here'),
                ] + $locked + self::auth(),
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        return [
            'RemotePairing' => self::object([
                'id' => self::str(),
                'device_id' => self::int(),
                'device_name' => self::str(),
                'phone_name' => self::str(),
                'phone_public_key' => self::str() + ['description' => 'Base64, opaque to core.'],
                'status' => ['type' => 'string', 'enum' => ['pending', 'active']],
                'created_at' => self::dateTime(),
                'confirmed_at' => self::dateTime(true),
                'last_seen_at' => self::dateTime(true),
                'expires_at' => self::dateTime(),
            ], ['id', 'device_id', 'device_name', 'phone_name', 'phone_public_key', 'status', 'created_at', 'confirmed_at', 'last_seen_at', 'expires_at']),
            'RemoteFrame' => self::object([
                'seq' => self::int(),
                'pairing' => self::str(),
                'frame' => self::str() + ['description' => 'Base64 ciphertext.'],
                'at' => self::dateTime(),
            ], ['seq', 'pairing', 'frame', 'at']),
            'RemoteCodeRequest' => self::object([
                'code_hash' => self::str() + ['description' => 'Lowercase hex SHA-256 of the one-time code.'],
            ], ['code_hash']),
            'RemotePairRequest' => self::object([
                'device_id' => self::int(),
                'code' => self::str(),
                'name' => self::str() + ['description' => 'This phone\'s name, 1 to 80 characters.'],
                'public_key' => self::str() + ['description' => 'Base64, at most 4096 bytes decoded.'],
            ], ['device_id', 'code', 'name', 'public_key']),
            'RemoteFrameRequest' => self::object([
                'pairing' => self::str(),
                'frame' => self::str() + ['description' => 'Base64 ciphertext, at most 256 KiB decoded.'],
            ], ['pairing', 'frame']),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, array $schema): array
    {
        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => null, 'schema' => $schema];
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
        return [401 => self::error('Missing or invalid authentication'), 403 => self::error('The other kind of caller, no live sign-in, or not an active member')];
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
    private static function int(): array
    {
        return ['type' => 'integer'];
    }

    /** @return array<string, mixed> */
    private static function str(): array
    {
        return ['type' => 'string'];
    }

    /** @return array<string, mixed> */
    private static function dateTime(bool $nullable = false): array
    {
        $schema = ['type' => 'string', 'format' => 'date-time'];

        return $nullable ? $schema + ['nullable' => true] : $schema;
    }
}
