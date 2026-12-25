<?php

declare(strict_types=1);

namespace Tests\Integration\Loyalty;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\WalletCardsApiHandler;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Loyalty\Loyalty;
use Whity\Core\Loyalty\LoyaltyWalletJob;
use Whity\Core\Loyalty\WalletIssuers;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Loyalty\WalletPass;
use Whity\Sdk\Loyalty\WalletPassException;
use Whity\Sdk\Loyalty\WalletPassIssuer;
use Whity\Sdk\Loyalty\WalletPassServer;
use Whity\Sdk\Testing\FakeWalletPassIssuer;

/**
 * Loyalty cards in a phone's wallet (WHIT-1525, design section 45 §11, MK.29):
 * what a card shows, that it follows the balance through a job, and what happens
 * when a wallet doesn't answer. The issuer is the SDK's fake.
 */
final class LoyaltyWalletsRealEngineTest extends TestCase
{
    private const EMAD = 41;
    private const AWSS = 42;

    private PDO $pdo;
    private WalletIssuers $issuers;
    private FakeWalletPassIssuer $wallet;
    private Loyalty $loyalty;
    private int $card;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', FALSE, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, kind, email, mobile, is_customer, is_supplier) VALUES (41, 1, 'Emad Nasser', 'person', '', '', true, false), (42, 1, 'Awss Haddad', 'person', '', '', true, false)");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->wallet = new FakeWalletPassIssuer([1 => [WalletPassIssuer::GOOGLE, WalletPassIssuer::APPLE]]);
        $this->issuers = new WalletIssuers();
        self::assertNull($this->issuers->offer('Cards', $this->wallet));
        $this->loyalty = Loyalty::of(new InventoryDb($this->pdo), static fn (int $t): string => 'Asia/Amman', $this->issuers, new QueueService(new JobRepository($this->pdo)), fn (): \DateTimeImmutable => $this->now);
        $this->card = $this->loyalty->programs->create(1, ['kind' => 'stamps', 'name' => ['en' => 'Coffee card', 'ar' => 'بطاقة القهوة'], 'status' => 'live', 'expire_days' => 30, 'tiers' => [['name' => 'Regular', 'from' => 5]]], null)['id'];
        $this->loyalty->programs->addReward(1, $this->card, ['name' => 'A biscuit', 'cost' => 3]);
        $this->loyalty->programs->addReward(1, $this->card, ['name' => 'A free coffee', 'cost' => 9]);
        $this->runJobs();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testACardShowsWhatTheCustomerHasAndFollowsIt(): void
    {
        self::assertSame(['apple', 'google'], $this->loyalty->wallets->wallets(1));
        self::assertSame([], $this->loyalty->wallets->wallets(2));
        $emad = $this->earn(self::EMAD, 6);
        self::assertStringStartsWith('https://apple.wallet.example/', $this->loyalty->wallets->link(1, $emad['id'], 'apple'));

        $shown = $this->shown($emad['id']);
        self::assertNotNull($shown);
        self::assertSame(
            [6, 'stamps', $emad['code'], 'Emad Nasser', 'بطاقة القهوة', ['en' => 'Regular'], ['en' => 'A free coffee'], 9, $emad['expires_next']['on']],
            [$shown->balance, $shown->kind, $shown->code, $shown->customerName, $shown->programNames['ar'] ?? null, $shown->tierNames, $shown->nextRewardNames, $shown->nextRewardCost, $shown->expiresOn]
        );

        self::assertSame('program-' . $this->card, $shown->programId);

        // Every kind of change, and nothing is shown before the job has run.
        $last = $this->earn(self::EMAD, 4);
        self::assertSame(6, $this->shown($emad['id'])?->balance);
        $this->runJobs();
        self::assertSame([10, 9], [$this->shown($emad['id'])?->balance, $this->shown($emad['id'])?->nextRewardCost], 'with enough for all, the dearest');
        $reward = $this->loyalty->programs->rewards(1, $this->card)[1]['id'];
        $given = $this->loyalty->accounts->redeem(1, ['reward_id' => $reward, 'contact_id' => self::EMAD, 'checked' => 'name'], 11, true);
        $this->runJobs();
        self::assertSame(1, $this->shown($emad['id'])?->balance);
        $this->loyalty->accounts->reverse(1, $given['entry']['id'], [], null, true);
        $this->loyalty->accounts->adjust(1, $emad['id'], ['points' => -2, 'note' => 'Counted twice'], null);
        $this->runJobs();
        self::assertSame(8, $this->shown($emad['id'])?->balance);

        // What ran out is taken off by the hourly job.
        $this->now = $this->now->modify('+40 days');
        $this->loyalty->accounts->expire(1, $emad['id']);
        $this->runJobs();
        self::assertSame([0, null], [$this->shown($emad['id'])?->balance, $this->shown($emad['id'])?->expiresOn]);
        self::assertGreaterThan(0, $last['id']);
    }

    public function testANewCodeReachesTheSavedCardAndTheOldOneFindsNobody(): void
    {
        $emad = $this->earn(self::EMAD, 6);
        $awss = $this->earn(self::AWSS, 2);
        $this->loyalty->wallets->link(1, $emad['id'], 'apple');
        $this->runJobs();

        self::assertSame([$emad['id']], $this->loyalty->accounts->newCodes(1, [self::EMAD]));
        $now = $this->loyalty->accounts->get(1, $emad['id']);
        self::assertNotSame($emad['code'], $now['code']);
        self::assertSame([6, 6], [$now['balance'], $now['lifetime']]);
        self::assertNull($this->loyalty->accounts->idForCode(1, $emad['code']));
        self::assertSame($emad['id'], $this->loyalty->accounts->idForCode(1, $now['code']));
        $this->runJobs();
        self::assertSame($now['code'], $this->shown($emad['id'])?->code);
        self::assertSame($awss['code'], $this->loyalty->accounts->get(1, $awss['id'])['code'], 'nobody else\'s');
        self::assertSame([], $this->loyalty->accounts->newCodes(2, [self::EMAD]), 'another workspace changes nothing');
    }

    public function testTheSameRequestSentAgainUpdatesNothing(): void
    {
        foreach ([1, 0] as $jobs) {
            $this->loyalty->accounts->earn(1, ['program_id' => $this->card, 'contact_id' => self::EMAD, 'points' => 1, 'external_ref' => 'till-1'], null);
            self::assertSame($jobs, $this->runJobs());
        }
    }

    public function testAChangedProgrammeReachesEveryCardAndAnEndedOneWithdrawsThem(): void
    {
        $emad = $this->earn(self::EMAD, 2);
        $awss = $this->earn(self::AWSS, 1);
        $this->loyalty->wallets->link(1, $emad['id'], 'apple');
        $this->loyalty->wallets->link(1, $awss['id'], 'google');
        $this->runJobs();

        $this->loyalty->programs->update(1, $this->card, ['name' => 'Cup card']);
        $this->loyalty->programs->updateReward(1, $this->loyalty->programs->rewards(1, $this->card)[0]['id'], ['cost' => 4]);
        $this->runJobs();
        self::assertSame([['en' => 'Cup card'], 4], [$this->shown($emad['id'])?->programNames, $this->shown($emad['id'])?->nextRewardCost]);
        self::assertSame(['en' => 'Cup card'], $this->shown($awss['id'], 'google')?->programNames);

        $this->loyalty->programs->update(1, $this->card, ['status' => 'ended']);
        $this->runJobs();
        self::assertNull($this->shown($emad['id']));
        self::assertNull($this->shown($awss['id'], 'google'));
        // Live again: it is there once they add it again.
        $this->loyalty->programs->update(1, $this->card, ['status' => 'live']);
        $this->runJobs();
        self::assertNull($this->shown($emad['id']));
        $this->loyalty->wallets->link(1, $emad['id'], 'apple');
        self::assertSame(2, $this->shown($emad['id'])?->balance);
    }

    public function testABigProgrammeIsDoneInPages(): void
    {
        $insert = $this->pdo->prepare("INSERT INTO contacts (tenant_id, name, kind, email, mobile, is_customer, is_supplier) VALUES (1, 'Someone', 'person', '', '', true, false)");
        $account = $this->pdo->prepare('INSERT INTO loy_accounts (tenant_id, program_id, contact_id, code) VALUES (1, :program, :contact, :code)');
        for ($i = 0; $i < 201; $i++) {
            $insert->execute();
            $account->execute([':program' => $this->card, ':contact' => (int) $this->pdo->lastInsertId(), ':code' => sprintf('C%07d', $i)]);
        }
        $this->loyalty->programs->update(1, $this->card, ['name' => 'Cup card']);
        self::assertSame(1 + 201 + 1, $this->runJobs(), 'the first page, each customer, and the second page');
    }

    public function testAWalletThatDoesNotAnswerIsAskedAgainAndOneThatRefusesIsNot(): void
    {
        $emad = $this->earn(self::EMAD, 1);
        $this->runJobs();
        $answers = [WalletPassException::refused('update: HTTP 400'), WalletPassException::unreachable('update: no answer')];
        $fails = $this->createStub(WalletPassIssuer::class);
        $fails->method('key')->willReturn('failing');
        $fails->method('label')->willReturn(['en' => 'Failing', 'ar' => 'معطل']);
        $fails->method('wallets')->willReturn(['apple']);
        $fails->method('update')->willReturnCallback(static function () use (&$answers): void {
            throw array_shift($answers);
        });
        $this->issuers = new WalletIssuers();
        $this->issuers->offer('Failing', $fails);
        $this->issuers->offer('Cards', $this->wallet);
        $this->loyalty = Loyalty::of(new InventoryDb($this->pdo), static fn (int $t): string => 'UTC', $this->issuers, new QueueService(new JobRepository($this->pdo)));
        $job = new LoyaltyWalletJob($this->loyalty->wallets);
        $this->loyalty->wallets->link(1, $emad['id'], 'google');

        TenantContext::setTenantId(1);
        $this->pdo->exec('UPDATE loy_accounts SET balance = 5');
        self::assertSame(['shown' => false, 'why' => 'refused'], $job->handle(['account_id' => $emad['id']]));
        self::assertSame(5, $this->shown($emad['id'], 'google')?->balance, 'the other wallet was told');
        $this->expectException(WalletPassException::class);
        $job->handle(['account_id' => $emad['id']]);
    }

    public function testNothingIsQueuedWithoutAnIssuerOrWithItsPluginOff(): void
    {
        $gate = $this->createStub(PluginWorkspaceGate::class);
        $gate->method('isPluginOffForWorkspace')->willReturn(true);
        $this->issuers->setWorkspaceGate($gate);
        $emad = $this->earn(self::EMAD, 1);
        self::assertSame(0, $this->runJobs());
        self::assertSame([], $this->loyalty->wallets->wallets(1));
        $this->expectException(WalletPassException::class);
        $this->loyalty->wallets->link(1, $emad['id'], 'apple');
    }

    public function testAnIssuerIsRefusedWhenItsKeyIsTakenOrItHasNoName(): void
    {
        self::assertNull($this->issuers->offer('Cards', new FakeWalletPassIssuer([])), 'the same plugin, loaded again');
        self::assertSame("another wallet card issuer is called 'fake-wallet'", $this->issuers->offer('Other', new FakeWalletPassIssuer([])));
        foreach ([['Bad Key', ['en' => 'A', 'ar' => 'ب']], ['good', ['en' => 'A']]] as [$key, $label]) {
            $issuer = $this->createStub(WalletPassIssuer::class);
            $issuer->method('key')->willReturn($key);
            $issuer->method('label')->willReturn($label);
            self::assertNotNull($this->issuers->offer('Other', $issuer));
        }
    }

    public function testAPhoneReachesOnlyAnIssuerThatAnswersPhones(): void
    {
        $server = new class () implements WalletPassServer {
            public function key(): string
            {
                return 'answers';
            }

            public function label(): array
            {
                return ['en' => 'Answers', 'ar' => 'يجيب'];
            }

            public function wallets(int $tenantId): array
            {
                return [];
            }

            public function issue(WalletPass $pass, string $wallet): string
            {
                return '';
            }

            public function update(WalletPass $pass): void
            {
            }

            public function withdraw(int $tenantId, string $passId): void
            {
            }

            public function answer(int $tenantId, string $path, array $query, \Whity\Sdk\Http\Request $request): Response
            {
                return $path === 'fails' ? throw new \RuntimeException('secret') : new Response(200, json_encode([$tenantId, $path, $query, $request->getMethod()], JSON_THROW_ON_ERROR));
            }
        };
        $this->issuers->offer('Answers', $server);
        $api = new WalletCardsApiHandler($this->issuers, new DatabaseSharedStore($this->pdo));
        $ask = static fn (string $issuer, string $path, string $body = '', string $workspace = '2'): Response => $api->answer(
            new Request('POST', "/api/v1/public/wallet-cards/{$workspace}/{$issuer}/{$path}?since=7", [], $body),
            ['workspace' => $workspace, 'issuer' => $issuer, 'path' => $path]
        );
        self::assertSame('[2,"v1\/passes\/x",{"since":"7"},"POST"]', $ask('answers', 'v1/passes/x')->getBody());
        self::assertSame(404, $ask('fake-wallet', 'x')->getStatusCode(), 'an issuer that answers no phones');
        self::assertSame(404, $ask('nobody', 'x')->getStatusCode());
        self::assertSame(404, $ask('answers', 'x', '', '0')->getStatusCode());
        self::assertSame(404, $ask('answers', 'x', str_repeat('x', 70_000))->getStatusCode());
        $failed = $ask('answers', 'fails');
        self::assertSame(503, $failed->getStatusCode());
        self::assertStringNotContainsString('secret', $failed->getBody());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function earn(int $contact, int $stamps): array
    {
        return $this->loyalty->accounts->earn(1, ['program_id' => $this->card, 'contact_id' => $contact, 'points' => $stamps], null)['account'];
    }

    /** @phpstan-impure */
    private function shown(int $accountId, string $wallet = 'apple'): ?WalletPass
    {
        return $this->wallet->shown(1, 'loyalty-' . $accountId, $wallet);
    }

    /** Runs what is queued, as the worker does; how many jobs. */
    private function runJobs(): int
    {
        $repository = new JobRepository($this->pdo);
        $job = new LoyaltyWalletJob($this->loyalty->wallets);
        for ($ran = 0; ($next = $repository->reserve()) !== null; $ran++) {
            self::assertSame([LoyaltyWalletJob::NAME, 1], [$next['name'], (int) $next['tenant_id']]);
            TenantContext::setTenantId(1);
            $payload = $next['payload'];
            $job->handle(is_array($payload) ? $payload : json_decode((string) $payload, true, 8, JSON_THROW_ON_ERROR));
            $repository->markCompleted((int) $next['id']);
            TenantContext::reset();
        }

        return $ran;
    }
}
