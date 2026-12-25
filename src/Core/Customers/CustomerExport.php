<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Core\Chat\PrivateChats\PrivateChatOwnWords;
use Whity\Core\CustomerArea\CustomerRecords;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\InWorkspace;

/**
 * Everything about a person as a customer, across vendors, in one file
 * (WHIT-1593, design section 45 §5.3: "export and delete from Account").
 *
 * The same rows the person already sees: their account, the platforms they
 * are on, every consent they gave or took back, and from each workspace their
 * bookings, quotes, invoices, receipts and forms. Nothing a vendor keeps about
 * them that the person can't see is in it, private chats give only what the
 * person wrote themselves, and nothing of anyone else.
 */
final class CustomerExport
{
    public const FORMAT = 'whity.customer-export.v1';

    public function __construct(
        private readonly InventoryDb $db,
        private readonly CustomerReach $reach,
        private readonly CustomerRecords $records,
        private readonly CustomerConsents $consents,
        private readonly ?PrivateChatOwnWords $ownWords = null,
        private readonly ?\Whity\Core\Learning\LearnerData $learning = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function of(int $profileId, ?int $confinedTo, string $now): array
    {
        $workspaces = [];
        foreach ($this->reach->workspaces($profileId, $confinedTo) as $ws) {
            $workspaces[] = InWorkspace::run($ws['id'], fn (): array => [
                'id' => $ws['id'],
                'name' => $ws['name'],
                'handle' => $ws['handle'],
                'platform_id' => $ws['platform_id'],
                'bookings' => [
                    ...$this->records->bookings($ws['id'], $profileId, 'upcoming', $now),
                    ...$this->records->bookings($ws['id'], $profileId, 'past', $now),
                ],
                'bills' => $this->records->bills($ws['id'], $profileId),
                'forms' => $this->records->formSubmissions($ws['id'], $profileId),
            ] + $this->privateMessages($ws['id'], $profileId) + $this->learning($ws['id'], $profileId));
        }
        $platforms = array_map(static fn (array $p): array => [
            'id' => $p['platform_id'], 'name' => $p['name'], 'handle' => $p['handle'], 'status' => $p['status'],
            'joined_at' => $p['joined_at'], 'marketing' => $p['marketing'], 'share' => $p['share'],
        ], $this->reach->platforms($profileId, $confinedTo));
        $reachable = [
            'workspace' => array_column($workspaces, 'id'),
            'platform' => array_column($platforms, 'id'),
        ];

        return [
            'format' => self::FORMAT,
            'made_at' => (new \DateTimeImmutable($now, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'account' => $this->account($profileId),
            'platforms' => $platforms,
            'consents' => array_values(array_filter(
                $this->consents->history($profileId),
                static fn (array $c): bool => in_array($c['scope_id'], $reachable[$c['scope']] ?? [], true),
            )),
            'workspaces' => $workspaces,
        ];
    }

    /** @return array<string, mixed> what they wrote in private chats (WHIT-1747), or nothing where they wrote none */
    /**
     * Learning (design 57, section 6): their courses, tests, answers, states
     * and notes, under `learning` when they have any.
     *
     * @return array<string, mixed>
     */
    private function learning(int $tenantId, int $profileId): array
    {
        $mine = $this->learning?->export($tenantId, $this->records->contactIds($tenantId, $profileId)) ?? [];

        return $mine === [] ? [] : ['learning' => $mine];
    }

    private function privateMessages(int $tenantId, int $profileId): array
    {
        $words = $this->ownWords?->of($tenantId, $profileId) ?? [];

        return $words === [] ? [] : ['private_messages' => $words];
    }

    /** @return array{name: string, phone: ?string, emails: list<array{email: string, verified: bool, primary: bool}>} */
    private function account(int $profileId): array
    {
        // profiles and profile_emails are sanctioned GLOBAL identity tables (ADR 0005); the id is the caller's own, from their session.
        $p = $this->db->one('SELECT display_name, phone FROM profiles WHERE id = :id', [':id' => $profileId]);
        $emails = $this->db->all('SELECT email, verified, is_primary FROM profile_emails WHERE profile_id = :id ORDER BY is_primary DESC, id', [':id' => $profileId]);

        return [
            'name' => (string) ($p['display_name'] ?? ''),
            'phone' => is_string($p['phone'] ?? null) && $p['phone'] !== '' ? $p['phone'] : null,
            'emails' => array_map(static fn (array $e): array => [
                'email' => (string) $e['email'],
                'verified' => \Whity\Core\Db\DbBool::of($e['verified']),
                'primary' => \Whity\Core\Db\DbBool::of($e['is_primary']),
            ], $emails),
        ];
    }
}
