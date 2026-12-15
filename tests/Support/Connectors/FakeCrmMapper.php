<?php

declare(strict_types=1);

namespace Tests\Support\Connectors;

use Whity\Sdk\Connectors\Mapper;

/** Fake CRM's fields to Whity's contact and back. */
final class FakeCrmMapper implements Mapper
{
    public function toWhity(array $outside): array
    {
        return ['kind' => 'person', 'name' => (string) ($outside['full_name'] ?? ''), 'email' => (string) ($outside['email_address'] ?? '')];
    }

    public function toOutside(array $whity): array
    {
        return ['full_name' => (string) ($whity['name'] ?? ''), 'email_address' => (string) ($whity['email'] ?? '')];
    }

    public function matchFields(): array
    {
        return ['email'];
    }
}
