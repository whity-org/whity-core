<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Sdk\Catalogue\AddOnGroup;
use Whity\Sdk\Catalogue\AddOnGroups as SdkAddOnGroups;

/**
 * The workspace's add-on groups, for plugins (SDK 1.208, WHIT-1578), in the
 * workspace the call runs in. Writes act as a person who holds
 * `catalogue:write` there and call the same {@see AddOns} the routes call.
 */
final class HostAddOnGroups implements SdkAddOnGroups
{
    public function __construct(
        private readonly AddOns $addOns,
        private readonly HostCatalogueCalls $calls,
    ) {
    }

    public function list(): array
    {
        return array_map(AddOnGroup::fromArray(...), $this->addOns->list($this->calls->tenant()));
    }

    public function get(int $groupId): ?AddOnGroup
    {
        foreach ($this->list() as $group) {
            if ($group->id === $groupId) {
                return $group;
            }
        }

        return null;
    }

    public function create(array $data, int $actingProfileId): AddOnGroup
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);

        return HostCatalogueCalls::run(fn (): AddOnGroup => AddOnGroup::fromArray($this->addOns->create($tenantId, $data)));
    }

    public function update(int $groupId, array $changes, int $actingProfileId): AddOnGroup
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);

        return HostCatalogueCalls::run(fn (): AddOnGroup => AddOnGroup::fromArray($this->addOns->update($tenantId, $groupId, $changes)));
    }

    public function delete(int $groupId, int $actingProfileId): void
    {
        $tenantId = $this->calls->tenant();
        $this->calls->mayWrite($tenantId, $actingProfileId);
        HostCatalogueCalls::run(fn () => $this->addOns->delete($tenantId, $groupId));
    }
}
