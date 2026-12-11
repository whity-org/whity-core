<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Jobs\PluginActor;
use Whity\Sdk\Jobs\PluginActorRefused;
use Whity\Sdk\PluginInterface;

/**
 * {@see PluginActor} in memory, for a plugin's tests (SDK 1.216). Each role
 * the plugin may act with gets its own profile id, from 9000 up, so a test can
 * give that id permissions in its other fakes and check who wrote:
 *
 *     $actor = new FakePluginActor(['foodics-sync']);
 *     $actor->act($plugin, 'foodics-sync', fn (int $me) => $listings->create($data, $me));
 *     self::assertSame([['role' => 'foodics-sync', 'profileId' => 9000]], $actor->acted());
 *
 * A role not in `$roles` is refused as {@see PluginActorRefused::UNKNOWN_ROLE},
 * as the host refuses a role the plugin did not create.
 */
final class FakePluginActor implements PluginActor
{
    /** @var array<string, int> */
    private array $ids = [];
    /** @var list<array{role: string, profileId: int}> */
    private array $acted = [];

    /** @param list<string> $roles the roles the plugin created */
    public function __construct(array $roles, int $firstId = 9000)
    {
        foreach ($roles as $i => $role) {
            $this->ids[$role] = $firstId + $i;
        }
    }

    public function act(PluginInterface $plugin, string $role, callable $work): mixed
    {
        $id = $this->profileId($role);
        $this->acted[] = ['role' => $role, 'profileId' => $id];

        return $work($id);
    }

    /** The profile id the plugin acts as with this role. */
    public function profileId(string $role): int
    {
        return $this->ids[$role] ?? throw new PluginActorRefused("The plugin did not create the role {$role}.", PluginActorRefused::UNKNOWN_ROLE);
    }

    /** @return list<array{role: string, profileId: int}> every act, in order */
    public function acted(): array
    {
        return $this->acted;
    }
}
