<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Easy\EasyMode;

/**
 * {@see EasyMode} for a plugin's own tests (SDK 1.252, WHIT-1820): everybody
 * uses the full app until told otherwise.
 */
final class FakeEasyMode implements EasyMode
{
    /** @var array<int, 'easy'|'full'> the answers people have, by profile id */
    public array $answers = [];

    /** @var list<int> who asked not to be asked again */
    public array $notAsked = [];

    /**
     * @param 'easy'|'full'  $start  what the workspace starts people with
     * @param list<int>|null $people who is in the workspace; null for everybody
     */
    public function __construct(private readonly string $start = self::FULL, private readonly ?array $people = null)
    {
    }

    public function of(int $profileId): string
    {
        return $this->here($profileId) ? ($this->answers[$profileId] ?? $this->start) : self::FULL;
    }

    public function adopt(int $profileId, string $mode, bool $dontAskAgain = false): bool
    {
        if (!in_array($mode, [self::EASY, self::FULL], true)) {
            throw new \InvalidArgumentException('The mode is easy or full.');
        }
        if (!$this->here($profileId) || isset($this->answers[$profileId])) {
            return false;
        }
        $this->answers[$profileId] = $mode;
        if ($dontAskAgain) {
            $this->notAsked[] = $profileId;
        }

        return true;
    }

    private function here(int $profileId): bool
    {
        return $this->people === null || in_array($profileId, $this->people, true);
    }
}
