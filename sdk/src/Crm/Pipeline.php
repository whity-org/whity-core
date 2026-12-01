<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * A pipeline and its open stages in order (SDK 1.179, WHIT-1451, register
 * CR.7-CR.8). `currency` is the default for its new deals; null for the
 * workspace's.
 */
final class Pipeline
{
    /**
     * @param array<string, string> $names every language, `{en, ar}`
     * @param list<Stage> $stages
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly array $names,
        public readonly bool $isDefault,
        public readonly ?string $currency,
        public readonly array $stages,
        public readonly bool $archived,
        public readonly ?string $ownerPlugin = null,
    ) {
    }

    /** @param array<string, mixed> $data the API's `CrmPipeline` */
    public static function fromArray(array $data): self
    {
        $stages = [];
        foreach (is_array($data['stages'] ?? null) ? $data['stages'] : [] as $stage) {
            if (is_array($stage)) {
                $stages[] = Stage::fromArray($stage);
            }
        }

        return new self(
            id: is_int($data['id'] ?? null) ? $data['id'] : 0,
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            names: self::names($data['names'] ?? null),
            isDefault: ($data['is_default'] ?? false) === true,
            currency: is_string($data['currency'] ?? null) ? $data['currency'] : null,
            stages: $stages,
            archived: ($data['archived_at'] ?? null) !== null,
            ownerPlugin: is_string($data['owner_plugin'] ?? null) ? $data['owner_plugin'] : null,
        );
    }

    /** @return array<string, string> */
    public static function names(mixed $raw): array
    {
        $names = [];
        foreach (is_array($raw) ? $raw : [] as $lang => $value) {
            if (is_string($lang) && is_string($value)) {
                $names[$lang] = $value;
            }
        }

        return $names;
    }
}
