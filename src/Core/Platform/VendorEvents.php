<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * Says what happened on a platform, always in its owner's workspace whoever
 * acted ({@see InWorkspace}), and asks plugins before a vendor is approved
 * (WHIT-1519, design section 45 §4.4). Call the others once the change is saved:
 * someone who can't be told never undoes it.
 *
 * @phpstan-type At array{owner_tenant_id: int, platform_id: int}
 */
final class VendorEvents
{
    public function __construct(private readonly ?HookManager $hooks)
    {
    }

    /**
     * Why a plugin won't have this vendor, or null when none objects.
     *
     * @param At $at
     * @param string $way `applied` (a person approves it), `open` (it joins at once) or `invited` (it accepts an invitation)
     * @param array<string, mixed> $answers to plugins' questions
     */
    public function objection(array $at, int $vendorId, string $way, array $answers, ?int $formSubmissionId, ?int $actor): ?string
    {
        if ($this->hooks === null) {
            return null;
        }
        try {
            InWorkspace::run($at['owner_tenant_id'], fn (): array => $this->hooks->dispatch(Events::PLATFORM_VENDOR_APPROVING, self::payload($at, $vendorId, $actor) + [
                'way' => $way, 'answers' => $answers, 'form_submission_id' => $formSubmissionId,
            ]));
        } catch (HookVetoException $e) {
            return $e->reason();
        }

        return null;
    }

    /**
     * @param At $at
     * @param 'applied'|'approved'|'refused'|'suspended'|'left' $what
     * @param array<string, mixed> $more
     */
    public function vendor(array $at, string $what, int $vendorId, ?int $actor, array $more = []): void
    {
        $this->tell($at, match ($what) {
            'applied' => Events::PLATFORM_VENDOR_APPLIED,
            'approved' => Events::PLATFORM_VENDOR_APPROVED,
            'refused' => Events::PLATFORM_VENDOR_REFUSED,
            'suspended' => Events::PLATFORM_VENDOR_SUSPENDED,
            'left' => Events::PLATFORM_VENDOR_LEFT,
        }, self::payload($at, $vendorId, $actor) + $more);
    }

    /** @param At $at */
    public function ruleChanged(array $at, string $key, int|bool|string $value, string $from, ?int $actor): void
    {
        $this->tell($at, Events::PLATFORM_RULE_CHANGED, [
            'tenant_id' => $at['owner_tenant_id'], 'platform_id' => $at['platform_id'], 'key' => $key, 'value' => $value, 'from' => $from, 'acting_profile_id' => $actor,
        ]);
    }

    /**
     * @param At $at
     * @param array<string, mixed> $payload
     */
    private function tell(array $at, string $event, array $payload): void
    {
        if ($this->hooks === null) {
            return;
        }
        // Apart, so a listener that throws doesn't keep the queued one from being told.
        foreach ([fn () => $this->hooks->dispatch($event, $payload), fn () => $this->hooks->dispatchAsync($event . '.async', $payload)] as $say) {
            try {
                InWorkspace::run($at['owner_tenant_id'], $say);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[platform] ' . $event . ' could not be told', $e);
            }
        }
    }

    /**
     * @param At $at
     * @return array<string, mixed>
     */
    private static function payload(array $at, int $vendorId, ?int $actor): array
    {
        return ['tenant_id' => $at['owner_tenant_id'], 'platform_id' => $at['platform_id'], 'vendor_id' => $vendorId, 'acting_profile_id' => $actor];
    }
}
