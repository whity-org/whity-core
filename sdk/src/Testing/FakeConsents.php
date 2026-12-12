<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Customers\Consents;

/**
 * Customers' consents in memory, for a plugin's tests (SDK 1.220):
 *
 *     $consents = new FakeConsents();
 *     $consents->answer(7, Consents::MARKETING, true);
 *     $consents->allows(7, Consents::MARKETING); // true
 *
 * Like the host, a person who never answered is a no, and the latest answer
 * counts. `fulfil` is a yes for the people given to {@see self::fulfils()}.
 */
final class FakeConsents implements Consents
{
    /** @var array<string, bool> */
    private array $here = [];
    /** @var array<string, bool> */
    private array $platform = [];
    /** @var array<int, true> */
    private array $fulfil = [];

    public function __construct(private readonly bool $ownsPlatform = false)
    {
    }

    /** What the person said to this workspace, or to its platform with `$onPlatform`. */
    public function answer(int $profileId, string $purpose, bool $granted, bool $onPlatform = false): void
    {
        if ($onPlatform) {
            $this->platform[$profileId . ':' . $purpose] = $granted;
        } else {
            $this->here[$profileId . ':' . $purpose] = $granted;
        }
    }

    /** The person has an order or booking here, open or ended under 30 days ago. */
    public function fulfils(int $profileId): void
    {
        $this->fulfil[$profileId] = true;
    }

    public function allows(int $profileId, string $purpose): bool
    {
        if ($purpose === self::FULFIL) {
            return isset($this->fulfil[$profileId]);
        }

        return $this->here[$profileId . ':' . $purpose] ?? false;
    }

    public function allowsOnPlatform(int $profileId, string $purpose): bool
    {
        if (!$this->ownsPlatform) {
            return false;
        }

        return $this->platform[$profileId . ':' . $purpose] ?? false;
    }
}
