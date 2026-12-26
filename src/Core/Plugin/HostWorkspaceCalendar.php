<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use DateTimeImmutable;
use Whity\Core\Calendar\PersonCalendars;
use Whity\Sdk\Calendar\CalendarItem;
use Whity\Sdk\Calendar\OutsideEvent;
use Whity\Sdk\Calendar\WorkspaceCalendar;
use Whity\Sdk\Http\Request;

/** {@see PersonCalendars} pinned to one plugin and the workspace the call runs in (SDK 1.282). */
final class HostWorkspaceCalendar implements WorkspaceCalendar
{
    use PinnedWorkspace;

    private const SERVICE = 'The calendar';

    /** @param \Closure(): ?int $workspace */
    public function __construct(private readonly PersonCalendars $calendars, private readonly string $plugin, \Closure $workspace)
    {
        $this->workspace = $workspace;
    }

    public function has(int $profileId): bool
    {
        return $this->calendars->has($this->workspace(), $this->plugin, $profileId);
    }

    public function switchOn(Request $request): void
    {
        $this->calendars->switchOn($this->workspace(), $this->plugin, $request);
    }

    public function switchOff(int $profileId): void
    {
        $this->calendars->switchOff($this->workspace(), $this->plugin, $profileId);
    }

    public function between(int $profileId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return $this->calendars->between($this->workspace(), $this->plugin, $profileId, $from, $to);
    }

    public function find(int $profileId, string $itemId): ?CalendarItem
    {
        return $this->calendars->find($this->workspace(), $this->plugin, $profileId, $itemId);
    }

    public function keepOutside(int $profileId, OutsideEvent $event): bool
    {
        return $this->calendars->keepOutside($this->workspace(), $this->plugin, $profileId, $event);
    }

    public function removeOutside(int $profileId, string $ref): bool
    {
        return $this->calendars->removeOutside($this->workspace(), $this->plugin, $profileId, $ref);
    }

    public function outsideRefs(int $profileId, string $after = '', int $limit = 200): array
    {
        return $this->calendars->outsideRefs($this->workspace(), $this->plugin, $profileId, $after, $limit);
    }

    public function changeOwn(
        int $profileId,
        string $itemId,
        string $version,
        ?string $title = null,
        ?string $notes = null,
        ?string $location = null,
        ?DateTimeImmutable $start = null,
        ?DateTimeImmutable $end = null,
        ?bool $allDay = null,
        ?bool $busy = null,
    ): CalendarItem {
        return $this->calendars->changeOwn($this->workspace(), $this->plugin, $profileId, $itemId, $version, $title, $notes, $location, $start, $end, $allDay, $busy);
    }

    public function cancelOwn(int $profileId, string $itemId, string $version): void
    {
        $this->calendars->cancelOwn($this->workspace(), $this->plugin, $profileId, $itemId, $version);
    }
}
