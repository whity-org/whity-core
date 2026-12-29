<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Messaging\ConversationRepository;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessageRepository;
use Whity\Core\Messaging\MessagesPresenter;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Messaging\RequestIdConflict;
use Whity\Core\Messaging\WebChat\WebChatChannel;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Sdk\Messaging\InboundMessage;

/**
 * A signed-in customer's app gives its message a random `request_id`
 * (WHIT-2082), kept as the message's external id like the website form's
 * (WHIT-2072). Sending again after a lost answer files it once: the first
 * message comes back, and nobody is told twice. Other words under the same id
 * are refused. The id is never shown.
 *
 * Example Bakery (1); Ahmad Khalil (31) and Ibrahim Mansour (32) are customers.
 */
final class CustomerMessageRequestIdRealEngineTest extends TestCase
{
    private const ID = 'a1b2c3d4-e5f6-4a7b-8c9d-0123456789ab';

    private PDO $pdo;
    private MessagingService $messaging;

    /** @var list<int> */
    private array $told = [];

    /** @var list<int> */
    private array $bots = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([31 => 'Ahmad Khalil', 32 => 'Ibrahim Mansour'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        $channels = new MessageChannelRegistry();
        $channels->registerCore(new WebChatChannel(new MessagingSettings($this->pdo, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'))));
        $this->messaging = new MessagingService($this->pdo, new ConversationRepository($this->pdo), new MessageRepository($this->pdo), $channels, static fn (string $n, array $p, array $o): int => 1);
        $this->messaging->useChangeNotice(function (int $t, int $c): void {
            $this->told[] = $c;
        });
        $this->messaging->useInboundRules(null, function (MessagingService $m, int $t, int $c, bool $new): void {
            $this->bots[] = $c;
        });
    }

    public function testTheSameIdAndWordsAreTheFirstMessageAndNobodyIsToldAgain(): void
    {
        $first = $this->send(31, 'A reward was used and it was not me.', self::ID);
        $again = $this->send(31, 'A reward was used and it was not me.', self::ID);

        self::assertSame($first['id'], $again['id']);
        self::assertSame($first['conversation_id'], $again['conversation_id']);
        self::assertSame(1, $this->rows());
        self::assertCount(1, $this->told, 'the team is told once');
        self::assertCount(1, $this->bots, 'the bots hear it once');
    }

    public function testRepliesInAConversationAreHeldTheSameWay(): void
    {
        $conversation = (int) $this->send(31, 'Hello', null)['conversation_id'];
        $reply = $this->send(31, 'Are you open today?', self::ID, $conversation);
        self::assertSame($reply['id'], $this->send(31, 'Are you open today?', self::ID, $conversation)['id']);
        self::assertSame(2, $this->rows());
    }

    public function testOtherWordsUnderTheSameIdAreRefused(): void
    {
        $this->send(31, 'First words', self::ID);
        $this->expectException(RequestIdConflict::class);
        try {
            $this->send(31, 'Other words', self::ID);
        } finally {
            self::assertSame(1, $this->rows());
        }
    }

    public function testAnIdIsTheCustomersOwn(): void
    {
        $a = $this->send(31, 'Same words', self::ID);
        $b = $this->send(32, 'Same words', self::ID);
        self::assertNotSame($a['id'], $b['id'], 'another customer\'s id is theirs');
        self::assertSame(2, $this->rows());
    }

    public function testWithoutAnIdEverySendIsFiled(): void
    {
        $this->send(31, 'Hi', null);
        $this->send(31, 'Hi', null);
        self::assertSame(2, $this->rows());
    }

    public function testTheDatabaseHoldsOneMessagePerIdInAConversation(): void
    {
        $first = $this->send(31, 'Hi', self::ID);
        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO messages (tenant_id, conversation_id, kind, body_text, status, external_id, created_at)
            VALUES (1, {$first['conversation_id']}, 'inbound', 'Hi', 'received', '" . MessagingService::customerRequestId(31, self::ID) . "', CURRENT_TIMESTAMP)");
    }

    public function testTheIdIsNeverShown(): void
    {
        $m = $this->send(31, 'Hi', self::ID);
        $shown = (string) json_encode([
            MessagesPresenter::customerMessage($m),
            MessagesPresenter::message($m),
            array_map([MessagesPresenter::class, 'customerMessage'], $this->messaging->messages()->forConversation(1, (int) $m['conversation_id'], null, 50, true)),
            array_map([MessagesPresenter::class, 'message'], $this->messaging->messages()->shown(1, $this->messaging->messages()->forConversation(1, (int) $m['conversation_id'], null, 50))),
        ]);
        self::assertStringNotContainsString(self::ID, $shown);
    }

    /** @return array<string, mixed> */
    private function send(int $profile, string $text, ?string $id, ?int $conversation = null): array
    {
        $external = $id !== null ? MessagingService::customerRequestId($profile, $id) : null;
        $m = $this->messaging->ingest(1, WebChatChannel::KEY, new InboundMessage(from: 'profile:' . $profile, fromName: null, body: $text, externalId: $external), $conversation, $profile)
            ?? ($external !== null ? $this->messaging->sentBefore(1, $external, $text) : null);
        self::assertIsArray($m);

        return $m;
    }

    private function rows(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM messages');
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }
}
