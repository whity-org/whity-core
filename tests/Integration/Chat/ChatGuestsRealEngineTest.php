<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatGuests;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\HostObjectConversations;
use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Chat\ObjectConversations;

/**
 * Conversations on anything, across workspaces (design 45 §9.1, MK10,
 * WHIT-1594): Example Bakery's order 42, with its customer and the courier of
 * Example Couriers as guests.
 *
 * Example Bakery (1): Amro (10) and Awss (11). Example Couriers (2): Emad
 * (12). Example Florist (3): Ahmad (13). Ibrahim (14) is a customer with no
 * workspace of his own.
 */
final class ChatGuestsRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const COURIERS = 2;
    private const FLORIST = 3;
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    private const AHMAD = 13;
    private const IBRAHIM = 14;

    private PDO $pdo;
    private ChatService $chat;
    private ChatGuests $guests;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService($repo);
        $this->guests = new ChatGuests($this->pdo, $repo, $this->chat);
    }

    public function testAStaffMembersOwnChatAboutTheThingIsNotTheConversationOnIt(): void
    {
        $own = $this->chat->discuss(self::BAKERY, ChatViewer::person(self::AWSS), ['type' => 'record', 'id' => 'acme_orders:order:42', 'label' => 'Order 42']);
        self::assertTrue($own['created']);

        self::assertNull($this->guests->find(self::BAKERY, 'acme_orders:order', '42'));
        $opened = $this->guests->open(self::BAKERY, 'acme_orders:order', '42', 'Order 42', [self::AMRO]);

        self::assertTrue($opened['created']);
        self::assertNotSame($own['id'], $opened['id']);
        self::assertSame($opened['id'], $this->guests->find(self::BAKERY, 'acme_orders:order', '42'));
        $this->refused(fn () => $this->chat->show(self::BAKERY, ChatViewer::person(self::AWSS), $opened['id']), 404);
    }

    public function testOneConversationPerThingWithTheStaffGiven(): void
    {
        $first = $this->guests->open(self::BAKERY, 'acme_orders:order', '42', 'Order 42', [self::AMRO]);
        $again = $this->guests->open(self::BAKERY, 'acme_orders:order', '42', 'Order 42', [self::AWSS]);

        self::assertTrue($first['created']);
        self::assertSame([$first['id'], false], [$again['id'], $again['created']]);
        $chat = $this->chat->show(self::BAKERY, ChatViewer::person(self::AMRO), $first['id']);
        self::assertSame(['type' => 'record', 'id' => 'acme_orders:order:42', 'label' => 'Order 42'], $chat['link']);
        self::assertSame($first['id'], $this->guests->find(self::BAKERY, 'acme_orders:order', '42'));
        self::assertNull($this->guests->find(self::FLORIST, 'acme_orders:order', '42'), 'another workspace has its own');

        $this->refused(fn () => $this->guests->open(self::BAKERY, 'acme_orders:order', '43', 'Order 43', [self::EMAD]), 403);
        $this->refused(fn () => $this->guests->open(self::BAKERY, 'Order; DROP', '1', 'x'), 422);
        $this->refused(fn () => $this->guests->open(self::BAKERY, 'acme_orders:order', '1 OR 1', 'x'), 422);
    }

    public function testACustomerAndACourierTalkWithTheVendor(): void
    {
        $id = $this->order();
        $amro = ChatViewer::person(self::AMRO);
        $this->chat->post(self::BAKERY, $amro, $id, 'Internal: check the oven first');
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');
        $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');

        $this->chat->post(self::BAKERY, $amro, $id, 'Your cake is in the oven.');
        $this->guests->post(self::IBRAHIM, $id, 'Thank you! Please ring twice.');
        $this->guests->post(self::EMAD, $id, 'On my way.');

        $ibrahim = $this->bodies($this->guests->messages(self::IBRAHIM, $id, null, null));
        self::assertNotContains('Internal: check the oven first', $ibrahim, 'a guest reads only from when they joined');
        self::assertContains('Your cake is in the oven.', $ibrahim);
        self::assertContains('On my way.', $ibrahim);
        self::assertContains('Emad Nasser joined for Example Couriers to deliver.', $ibrahim);

        // The vendor's staff see the guests' lines in team chat.
        $staff = array_map(static fn (array $m): string => (string) ($m['body'] ?? ''), $this->chat->messages(self::BAKERY, $amro, $id, null, null, 100));
        self::assertContains('Thank you! Please ring twice.', $staff);
        self::assertContains('Ibrahim Mansour joined as the customer.', $staff);

        $emad = $this->guests->messages(self::EMAD, $id, null, null);
        $byIbrahim = array_values(array_filter($emad, static fn (array $m): bool => $m['body'] === 'Thank you! Please ring twice.'))[0];
        self::assertSame(['type' => 'person', 'profile_id' => self::IBRAHIM, 'name' => 'Ibrahim Mansour', 'role' => 'customer', 'workspace' => null], $byIbrahim['author']);
        $byAmro = array_values(array_filter($emad, static fn (array $m): bool => $m['body'] === 'Your cake is in the oven.'))[0];
        self::assertSame('staff', $byAmro['author']['role']);
        self::assertSame('Example Bakery', $byAmro['author']['workspace']);
        $mine = array_values(array_filter($emad, static fn (array $m): bool => $m['body'] === 'On my way.'))[0];
        self::assertTrue($mine['mine']);
    }

    public function testAGuestFindsItWhicheverWorkspaceTheyAreIn(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');
        $this->chat->post(self::BAKERY, ChatViewer::person(self::AMRO), $id, 'Ready for pickup.');

        $list = $this->guests->listFor(self::EMAD);
        self::assertCount(1, $list);
        self::assertSame($id, $list[0]['id']);
        self::assertSame(['id' => self::BAKERY, 'name' => 'Example Bakery'], $list[0]['workspace']);
        self::assertSame(['type' => 'acme_orders:order', 'id' => '42'], $list[0]['about']);
        self::assertSame('mover', $list[0]['role']);
        self::assertSame(1, $list[0]['unread']);

        $last = array_values(array_filter($this->guests->messages(self::EMAD, $id, null, null), static fn (array $m): bool => $m['kind'] === 'message'));
        $newest = end($last);
        self::assertNotFalse($newest);
        $this->guests->markRead(self::EMAD, $id, (int) $newest['id']);
        self::assertSame(0, $this->guests->listFor(self::EMAD)[0]['unread']);

        // Emad is a guest, not a member of the bakery's chat.
        $members = $this->chat->repository()->membersOf(self::BAKERY, [$id])[$id] ?? [];
        self::assertNotContains(self::EMAD, array_map(static fn (array $m): int => (int) ($m['profile_id'] ?? 0), $members));
    }

    public function testOthersSeeNothingOfIt(): void
    {
        $id = $this->order();
        $other = $this->guests->open(self::BAKERY, 'acme_orders:order', '77', 'Order 77', [self::AMRO])['id'];
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');

        self::assertSame([], $this->guests->listFor(self::AHMAD));
        $this->refused(fn () => $this->guests->messages(self::AHMAD, $id, null, null), 404);
        $this->refused(fn () => $this->guests->post(self::AHMAD, $id, 'hello'), 404);
        // A guest sees that one conversation, not another of the same workspace.
        $this->refused(fn () => $this->guests->messages(self::IBRAHIM, $other, null, null), 404);
        // Nor a team chat of the workspace by id.
        $direct = $this->chat->directWithPerson(self::BAKERY, ChatViewer::person(self::AMRO), self::AWSS);
        $this->refused(fn () => $this->guests->show(self::IBRAHIM, $direct), 404);
    }

    public function testWhatAGuestSeesOfThePeopleIsNamesAndRolesOnly(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');
        $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');

        $people = $this->guests->show(self::IBRAHIM, $id)['people'];
        self::assertSame(
            [['Amro Saleh', 'staff', 'Example Bakery'], ['Ibrahim Mansour', 'customer', null], ['Emad Nasser', 'mover', 'Example Couriers']],
            array_map(static fn (array $p): array => [$p['name'], $p['role'], $p['workspace']], $people),
        );
        foreach ($people as $p) {
            self::assertSame(['profile_id', 'name', 'role', 'workspace', 'me'], array_keys($p), 'no email or phone');
        }
    }

    public function testWhoMayBeAGuest(): void
    {
        $id = $this->order();
        // A customer has no workspace; everyone else has one, where they are staff.
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', self::COURIERS, 'x'), 422);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', null, 'x'), 422);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::AHMAD, 'mover', self::COURIERS, 'x'), 403);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::AWSS, 'vendor', self::BAKERY, 'x'), 422);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'driver', self::COURIERS, 'x'), 422);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, 999, 'customer', null, 'x'), 422);
        // Only a conversation on a thing, in this workspace.
        $this->refused(fn () => $this->guests->addGuest(self::FLORIST, $id, self::IBRAHIM, 'customer', null, 'x'), 404);
        $direct = $this->chat->directWithPerson(self::BAKERY, ChatViewer::person(self::AMRO), self::AWSS);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $direct, self::IBRAHIM, 'customer', null, 'x'), 404);

        // Twice is once.
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'x');
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'x');
        self::assertCount(1, $this->guests->guests(self::BAKERY, $id));
    }

    public function testAGuestWhoLeftLosesItAndKeepsTheirName(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');
        $this->guests->post(self::EMAD, $id, 'Picked up.');
        $this->guests->removeGuest(self::BAKERY, $id, self::EMAD);

        self::assertSame([], $this->guests->listFor(self::EMAD));
        $this->refused(fn () => $this->guests->post(self::EMAD, $id, 'still here?'), 404);
        self::assertSame([], $this->guests->guests(self::BAKERY, $id));
        $staff = $this->chat->messages(self::BAKERY, ChatViewer::person(self::AMRO), $id, null, null, 100);
        $picked = array_values(array_filter($staff, static fn (array $m): bool => ($m['body'] ?? null) === 'Picked up.'))[0];
        self::assertSame('Emad Nasser', $picked['author']['name'] ?? null, 'the line keeps its writer');
        self::assertContains('Emad Nasser left.', array_map(static fn (array $m): string => (string) ($m['body'] ?? ''), $staff));
    }

    public function testAGuestWhoLeftTheCompanyTheyCameForLosesIt(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');
        self::assertCount(1, $this->guests->listFor(self::EMAD));
        $this->pdo->prepare('DELETE FROM memberships WHERE tenant_id = ? AND profile_id = ?')->execute([self::COURIERS, self::EMAD]);

        self::assertSame([], $this->guests->listFor(self::EMAD));
        $this->refused(fn () => $this->guests->messages(self::EMAD, $id, null, null), 404);
        self::assertSame([], $this->guests->guests(self::BAKERY, $id));
    }

    public function testAClosedConversationIsReadFor30DaysAndNotWritten(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');
        $this->guests->close(self::BAKERY, $id);
        $this->guests->close(self::BAKERY, $id);

        $listed = $this->guests->listFor(self::IBRAHIM)[0];
        self::assertTrue($listed['closed']);
        self::assertFalse($listed['can_post']);
        self::assertContains('This conversation was closed.', $this->bodies($this->guests->messages(self::IBRAHIM, $id, null, null)));
        $this->refused(fn () => $this->guests->post(self::IBRAHIM, $id, 'One more thing'), 403);
        $this->refused(fn () => $this->guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'x'), 409);
        // Staff still write.
        $this->chat->post(self::BAKERY, ChatViewer::person(self::AMRO), $id, 'Noted for next time.');

        $this->pdo->prepare('UPDATE chats SET closed_at = :at WHERE conversation_id = :id')
            ->execute([':at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400), ':id' => $id]);
        self::assertSame([], $this->guests->listFor(self::IBRAHIM));
        $this->refused(fn () => $this->guests->messages(self::IBRAHIM, $id, null, null), 404);
    }

    public function testSendingTheSameMessageTwiceKeepsOne(): void
    {
        $id = $this->order();
        $this->guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');
        $a = $this->guests->post(self::IBRAHIM, $id, 'Is it ready?', 'client-0001');
        $b = $this->guests->post(self::IBRAHIM, $id, 'Is it ready?', 'client-0001');

        self::assertSame($a['id'], $b['id']);
        $this->refused(fn () => $this->guests->post(self::IBRAHIM, $id, '   '), 422);
    }

    public function testThePluginServiceRunsInTheCallsWorkspace(): void
    {
        /** @var int|null $workspace */
        $workspace = self::BAKERY;
        $host = new HostObjectConversations(
            $this->guests,
            static fn (string $type): bool => $type === 'acme_orders:order',
            'acme_orders',
            static function () use (&$workspace): ?int {
                return $workspace;
            },
        );

        $id = $host->open('acme_orders:order', '42', 'Order 42', [self::AMRO]);
        $host->addGuest($id, self::IBRAHIM, ObjectConversations::CUSTOMER);
        self::assertSame($id, $host->find('acme_orders:order', '42'));
        self::assertCount(1, $this->guests->listFor(self::IBRAHIM));

        $this->reason(fn () => $host->open('other:thing', '1', 'x'), ConversationRefused::INVALID);
        $this->reason(fn () => $host->addGuest($id, self::AHMAD, ObjectConversations::MOVER, self::COURIERS), ConversationRefused::NOT_STAFF);
        $host->close($id);
        $this->reason(fn () => $host->addGuest($id, self::EMAD, ObjectConversations::MOVER, self::COURIERS), ConversationRefused::CLOSED);

        $workspace = self::FLORIST;
        $this->reason(fn () => $host->close($id), ConversationRefused::NOT_FOUND);
        $workspace = null;
        $this->reason(fn () => $host->find('acme_orders:order', '42'), ConversationRefused::NO_WORKSPACE);
    }

    private function order(): int
    {
        return $this->guests->open(self::BAKERY, 'acme_orders:order', '42', 'Order 42', [self::AMRO])['id'];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return list<string>
     */
    private function bodies(array $messages): array
    {
        return array_map(static fn (array $m): string => (string) $m['body'], $messages);
    }

    private function refused(callable $call, int $status): void
    {
        try {
            $call();
            self::fail('Expected a refusal with ' . $status);
        } catch (ChatException $e) {
            self::assertSame($status, $e->status(), $e->plain());
        }
    }

    private function reason(callable $call, string $reason): void
    {
        try {
            $call();
            self::fail('Expected ' . $reason);
        } catch (ConversationRefused $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
        }
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Couriers', 'couriers'), (3, 'Example Florist', 'florist')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        $people = [
            self::AMRO => ['Amro Saleh', self::BAKERY],
            self::AWSS => ['Awss Haddad', self::BAKERY],
            self::EMAD => ['Emad Nasser', self::COURIERS],
            self::AHMAD => ['Ahmad Khalil', self::FLORIST],
            self::IBRAHIM => ['Ibrahim Mansour', null],
        ];
        foreach ($people as $id => [$name, $tenant]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            if ($tenant !== null) {
                $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
            }
        }
    }
}
