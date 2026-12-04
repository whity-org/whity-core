<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Core\Events\PublicEvents;

/**
 * What a delivery says (design section 46 §4), in the shape Standard Webhooks
 * asks for: `type`, `timestamp`, `data`. Thin unless the webhook asked for the
 * record. Programs read these, so fields are only ever added.
 */
final class WebhookMessages
{
    public const TEST = 'webhook.test';

    /** @param string $base this Whity's own address, or empty when nobody has set it */
    public function __construct(private readonly string $base)
    {
    }

    /** @param array<string, mixed>|null $details the record, for a webhook that asked for it */
    public function body(int $tenantId, string $event, string $happenedAt, ?string $record, ?int $id, ?array $details = null): string
    {
        $data = ['workspace_id' => $tenantId];
        if ($record !== null && $id !== null) {
            $data += ['record' => $record, 'id' => $id, 'url' => $this->base . '/api/v1' . PublicEvents::API_PATHS[$record] . $id];
        }
        if ($details !== null) {
            $data['details'] = (object) $details;
        }

        return json_encode(
            ['type' => $event, 'timestamp' => self::iso($happenedAt), 'data' => $data],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );
    }

    /**
     * The catalogue: each event a program can be told about, with the JSON Schema
     * of its delivery and an example.
     *
     * @return list<array{name: string, group: string, record: string, words: string, permission: string, schema: array<string, mixed>, example: array<string, mixed>}>
     */
    public function catalogue(int $tenantId): array
    {
        $out = [];
        foreach (PublicEvents::ALL as $name => $event) {
            $out[] = [
                'name' => $name,
                'group' => $event['group'],
                'record' => $event['record'],
                'words' => $event['words'],
                'permission' => $event['permission'],
                'schema' => self::schema($name, $event['record']),
                'example' => (array) json_decode($this->body($tenantId, $name, '2026-12-04 09:30:00', $event['record'], 42), true),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function schema(string $name, string $record): array
    {
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'required' => ['type', 'timestamp', 'data'],
            'properties' => [
                'type' => ['const' => $name],
                'timestamp' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When it happened.'],
                'data' => [
                    'type' => 'object',
                    'required' => ['workspace_id', 'record', 'id', 'url'],
                    'properties' => [
                        'workspace_id' => ['type' => 'integer'],
                        'record' => ['const' => $record],
                        'id' => ['type' => 'integer'],
                        'url' => ['type' => 'string', 'description' => 'Where to read the record with an API key.'],
                        'details' => ['type' => 'object', 'description' => 'The record as that address answers it, when the webhook asks for it and its owner may see it.'],
                    ],
                ],
            ],
        ];
    }

    public static function iso(string $at): string
    {
        return str_replace(' ', 'T', substr($at, 0, 19)) . 'Z';
    }
}
