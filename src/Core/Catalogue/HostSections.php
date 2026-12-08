<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Sdk\Catalogue\Section;
use Whity\Sdk\Catalogue\Sections as SdkSections;

/**
 * The menu's sections, for plugins (SDK 1.208, WHIT-1578), in the workspace
 * the call runs in. Writes act as a person who holds `catalogue:write` there
 * and call the same {@see Categories} the routes call.
 */
final class HostSections implements SdkSections
{
    public function __construct(
        private readonly Categories $categories,
        private readonly HostCatalogueCalls $calls,
    ) {
    }

    public function list(): array
    {
        return array_map(Section::fromArray(...), $this->categories->list($this->calls->tenant()));
    }

    public function get(int $sectionId): ?Section
    {
        $tenantId = $this->calls->tenant();

        return $this->categories->exists($tenantId, $sectionId) ? Section::fromArray($this->categories->get($tenantId, $sectionId)) : null;
    }

    public function create(array $data, int $actingProfileId): Section
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);

        return HostCatalogueCalls::run(fn (): Section => Section::fromArray($this->categories->create($tenantId, $data)));
    }

    public function update(int $sectionId, array $changes, int $actingProfileId): Section
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);

        return HostCatalogueCalls::run(fn (): Section => Section::fromArray($this->categories->update($tenantId, $sectionId, $changes)));
    }

    public function delete(int $sectionId, int $actingProfileId): void
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);
        HostCatalogueCalls::run(fn () => $this->categories->delete($tenantId, $sectionId));
    }
}
