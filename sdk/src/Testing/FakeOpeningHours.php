<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Hours\OpeningHours;
use Whity\Sdk\Hours\Schedule;

/**
 * Opening hours in memory, for a plugin's tests (SDK 1.196): give each subject
 * its {@see Schedule}. A branch with none has the workspace's, as in the host.
 */
final class FakeOpeningHours implements OpeningHours
{
    /** @var array<string, Schedule> */
    private array $schedules = [];

    public function put(Schedule $schedule, string $subjectType = self::WORKSPACE, int $subjectId = 0): self
    {
        $this->schedules[$subjectType . ':' . $subjectId] = $schedule;

        return $this;
    }

    public function of(string $subjectType, int $subjectId = 0): Schedule
    {
        $own = $this->schedules[$subjectType . ':' . $subjectId] ?? new Schedule([]);

        return !$own->isSet() && $subjectType === self::BRANCH ? $this->of(self::WORKSPACE) : $own;
    }
}
