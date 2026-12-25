<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;

/**
 * Tells a customer who has a sign-in that a reward was used on their card
 * (WHIT-1988), so they notice when it wasn't them. In the app only: no email,
 * text message or push. It hears `loyalty.redeemed`, so every way of handing
 * over a reward tells them, once for each entry.
 */
final class RewardUsedNotice
{
    public const TYPE = 'loyalty.reward_used';

    /**
     * @param \Closure(int): ?string $workspaceName
     * @param \Closure(int): ?string $handleOf the workspace's @handle
     * @param \Closure(int, int, string, array<string, mixed>): mixed $notify workspace, profile, type, options of the notification dispatcher
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $workspaceName,
        private readonly \Closure $handleOf,
        private readonly \Closure $notify,
    ) {
    }

    /** @param array<string, mixed> $redeemed what `loyalty.redeemed` carries */
    public function tell(array $redeemed): void
    {
        [$tenantId, $contactId, $entryId] = [$redeemed['tenant_id'] ?? null, $redeemed['contact_id'] ?? null, $redeemed['entry_id'] ?? null];
        if (!is_int($tenantId) || !is_int($contactId) || !is_int($entryId)) {
            return;
        }
        $contact = $this->db->one('SELECT profile_id FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $contactId]);
        $profileId = InventoryDb::int($contact['profile_id'] ?? null);
        if ($profileId === null) {
            return; // They have no sign-in here, so there is no app to tell them in.
        }
        $entry = $this->db->one('SELECT reward_names FROM loy_entries WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $entryId]);
        $names = LocalizedText::decode($entry['reward_names'] ?? null);
        [$en, $ar] = [LocalizedText::resolve($names, 'en'), LocalizedText::resolve($names, 'ar')];
        $shop = ($this->workspaceName)($tenantId) ?? '';
        $handle = ($this->handleOf)($tenantId) ?? '';

        ($this->notify)($tenantId, $profileId, self::TYPE, [
            'channels' => ['in_app'],
            'push' => false,
            'subject' => mb_substr('You used a reward: ' . $en, 0, 250),
            'body' => 'It was handed over at ' . $shop . '. Wasn\'t it you? Tell them, and get a new code for your card.',
            'data' => [
                'subjectAr' => mb_substr('استخدمت مكافأة: ' . $ar, 0, 250),
                'bodyAr' => 'سُلّمت في ' . $shop . '. إن لم تكن أنت من استخدمها فأخبرهم، واحصل على رمز جديد لبطاقتك.',
                'url' => $handle === '' ? null : '/@' . rawurlencode($handle) . '/loyalty',
                // The history entry it is about, so an app shows it once.
                'entry_id' => $entryId,
                'reward_names' => ['en' => $en, 'ar' => $ar],
                'workspace' => ['name' => $shop, 'handle' => $handle],
            ],
        ]);
    }
}
