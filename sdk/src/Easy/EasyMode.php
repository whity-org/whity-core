<?php

declare(strict_types=1);

namespace Whity\Sdk\Easy;

/**
 * Whether a person uses easy mode (SDK 1.252, WHIT-1820).
 *
 * A host service, resolved from the container:
 *
 *     \Whity\app(\Whity\Sdk\Easy\EasyMode::class)?->of($profileId);
 *
 * The workspace is the one the call runs in, never an argument, and the person
 * must belong to it. In tests use {@see \Whity\Sdk\Testing\FakeEasyMode}. Absent
 * (null from the container) on a host older than SDK 1.252.
 */
interface EasyMode
{
    public const EASY = 'easy';
    public const FULL = 'full';

    /**
     * What the person uses: their own answer, else what this workspace starts
     * them with. `full` for somebody who isn't in this workspace.
     *
     * @return 'easy'|'full'
     */
    public function of(int $profileId): string;

    /**
     * Hand over an answer the person already gave this plugin, so nobody is
     * asked twice. Kept only when they have no answer in core yet; core's own is
     * never changed. `$dontAskAgain` also carries over that they asked not to be
     * asked at sign-in; leaving it false changes nothing.
     *
     * Call it for people who really answered, never to choose for them.
     *
     * @param string $mode 'easy' or 'full'
     * @return bool whether it was kept; false when they had an answer or aren't in this workspace
     * @throws \InvalidArgumentException when $mode is neither
     */
    public function adopt(int $profileId, string $mode, bool $dontAskAgain = false): bool;
}
