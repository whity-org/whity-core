<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Platform\Membership;
use Whity\Sdk\Platform\PlatformRefused;
use Whity\Sdk\Platform\PlatformRule;
use Whity\Sdk\Platform\Platforms;

/**
 * {@see Platforms} in memory, for a plugin's own tests (SDK 1.198, WHIT-1519).
 * It refuses what the host refuses: a platform that is neither the workspace's
 * own nor the one it is on, a vendor that is not its own, a rule nobody has.
 * Core runs the same tests against this and against its own service.
 *
 *     $platforms = new FakePlatforms([new PlatformRule('delivery.base_fee_minor', ...)]);
 *     $platforms->place = new Membership(platformId: 7, vendorId: 3, status: 'approved');
 *     $platforms->set(7, 'delivery.base_fee_minor', 300);
 *
 * Set `place` and `own` to be a vendor, the owner, both or neither.
 */
final class FakePlatforms implements Platforms
{
    /** The platform this workspace is on. */
    public ?Membership $place = null;

    /** The platform this workspace owns. */
    public ?int $own = null;

    /** @var array<string, int> what the plan of this workspace limits */
    public array $limits = [];

    /** @var array<int, array<int, int>> platform id => vendor id => its commission in basis points */
    public array $commissions = [];

    /** @var array<string, PlatformRule> */
    private array $rules = [];

    /** @var list<array{platform: int, key: string, value: int|bool|string, from: \DateTimeImmutable}> in the order they were set */
    private array $values = [];

    /** @param list<PlatformRule> $rules yours; `commission.default` is there already, at 0 */
    public function __construct(array $rules = [])
    {
        foreach ([new PlatformRule('commission.default', PlatformRule::INT, 0, ['en' => 'Commission', 'ar' => 'العمولة'], min: 0, max: 10000, unit: 'percent'), ...$rules] as $rule) {
            $this->rules[$rule->key] = $rule;
        }
    }

    /** Set a rule as the owner would, from a moment on (now when null). */
    public function set(int $platformId, string $key, int|bool|string $value, ?\DateTimeImmutable $from = null): void
    {
        $problem = isset($this->rules[$key]) ? $this->rules[$key]->problem($value) : 'No rule has this key.';
        if ($problem !== null) {
            throw new \InvalidArgumentException("{$key}: {$problem}");
        }
        $this->values[] = ['platform' => $platformId, 'key' => $key, 'value' => $value, 'from' => $from ?? new \DateTimeImmutable()];
    }

    public function membership(): ?Membership
    {
        return $this->place;
    }

    public function owned(): ?int
    {
        return $this->own;
    }

    public function rule(int $platformId, string $key, ?\DateTimeImmutable $at = null): int|bool|string
    {
        if ($this->own !== $platformId && $this->place?->platformId !== $platformId) {
            throw new PlatformRefused('not_found', 'This workspace is not on that platform and does not own it.');
        }
        $rule = $this->rules[$key] ?? throw new PlatformRefused('not_found', "No platform rule is called {$key}.");
        $at ??= new \DateTimeImmutable();
        $now = null;
        foreach ($this->values as $set) {
            if ($set['platform'] === $platformId && $set['key'] === $key && $set['from'] <= $at && ($now === null || $set['from'] >= $now['from'])) {
                $now = $set;
            }
        }

        return $now['value'] ?? $rule->default;
    }

    public function commission(int $platformId, int $vendorId, ?\DateTimeImmutable $at = null): int
    {
        $own = $this->commissions[$platformId][$vendorId] ?? null;
        $isMine = $this->place?->platformId === $platformId && $this->place->vendorId === $vendorId;
        if (!$isMine && ($this->own !== $platformId || $own === null)) {
            throw new PlatformRefused('not_found', 'This workspace has no such vendor.');
        }

        return $own ?? (int) $this->rule($platformId, 'commission.default', $at);
    }

    public function limit(string $key): ?int
    {
        return $this->place === null || $this->place->status === 'applied' ? null : $this->limits[$key] ?? null;
    }
}
