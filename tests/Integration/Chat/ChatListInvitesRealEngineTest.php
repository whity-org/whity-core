<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Document\Print\WorkspaceName;
use Whity\Core\Branding\BrandingService;
use Whity\Api\PrivateChatInvitesApiHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Invites\ChatListInviteLimits;
use Whity\Core\Chat\Invites\ChatListInviteMailer;
use Whity\Core\Chat\Invites\ChatListInvites;
use Whity\Core\Chat\Invites\ChatListInviteSending;
use Whity\Core\Chat\Invites\ChatListInvitesJob;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatSwitch;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListInvitee;
use Whity\Sdk\Chat\ChatListInviteSource;
use Whity\Sdk\Chat\ChatListStaff;

/**
 * Inviting the people on a plugin's list (WHIT-1749, design section 51 §11).
 *
 * Learnco (1): Carla (10) and Omar (11) manage class 4B and hold
 * `chat:invite-list`; Adam (30) and Mona (31) handle reports. Lina (20) is a
 * learner with an account. Sara, Zaid and Mira are on the list without one.
 */
final class ChatListInvitesRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const CARLA = 10;
    private const OMAR = 11;
    private const LINA = 20;
    private const ADAM = 30;
    private const MONA = 31;
    private const LEARNER = 101;
    private const CLASS_TYPE = 'acme_classes:class';

    private PDO $pdo;
    private SettingsService $all;
    private PrivateChatSettings $settings;
    private PrivateGroups $groups;
    private ChatListInvites $invites;
    private ChatListRegistry $registry;
    private PrivateChatRule $rule;
    private InvitationService $invitations;
    private int $list;
    /** @var list<int> who holds `chat:invite-list` */
    private array $may = [self::CARLA, self::OMAR];
    /** @var list<ChatListInvitee> what the plugin answers */
    private array $on4b = [];
    /** @var list<array{to: string, subject: string, text: string}> */
    private array $mail = [];
    private bool $mailFails = false;
    /** @var list<array<string, mixed>> */
    private array $joined = [];

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->on4b = [
            new ChatListInvitee('s-20', 'Lina Learner', 'lina@learn.test'),
            new ChatListInvitee('s-1', 'Sara Haddad', 'Sara@Learn.test'),
            new ChatListInvitee('s-2', 'Zaid Omari', 'zaid@learn.test'),
            new ChatListInvitee('s-3', 'Mira Nasser', 'mira@elsewhere.test'),
        ];
        $this->all = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->registry = new ChatListRegistry();
        $this->registry->register('Acme Classes', [$this->source()]);
        $this->rule = new PrivateChatRule($this->pdo, $this->registry);
        $moderators = new PrivateChatModerators($this->rule, static fn (int $tenantId, int $who): bool => in_array($who, [self::ADAM, self::MONA], true));
        $this->settings = new PrivateChatSettings($this->pdo, $moderators, $this->all);
        $this->groups = new PrivateGroups($this->pdo, new ChatRepository($this->pdo), $this->rule, $this->settings, $this->registry, new ChatListCopy($this->pdo, $this->registry));
        $this->invites = $this->invites();
        $hooks = new HookManager();
        $hooks->listen('membership.customer_joined', function (array $payload): void {
            $this->joined[] = $payload + ['workspace' => TenantContext::getTenantId()];
        });
        $this->invitations = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo), $hooks);
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true, 'may_invite' => true, 'invite_role_id' => self::LEARNER, 'invite_any_address' => true]);
        $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42');
        $this->list = $this->int('SELECT id FROM chat_lists');
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testAManagerSeesThreeStatesAndNoAddress(): void
    {
        $seen = $this->invites->show(self::LEARNCO, self::CARLA, $this->list);

        self::assertTrue($seen['on']);
        self::assertSame(['Lina Learner' => 'account', 'Sara Haddad' => 'not_invited', 'Zaid Omari' => 'not_invited', 'Mira Nasser' => 'not_invited'], array_column($seen['people'], 'state', 'name'));
        self::assertSame([3, 0, 0], [$seen['new'], $seen['again'], $seen['waiting']]);
        self::assertStringNotContainsString('@', (string) json_encode($seen));

        $this->ask(3);
        self::assertSame('waiting', $this->state('Sara Haddad'));
        $this->send();
        self::assertSame('invited', $this->state('Sara Haddad'));
    }

    public function testItIsOffUntilTheWorkspaceAllowsItAndOnlyForAManagerWhoMay(): void
    {
        $on = fn (int $who): bool => $this->invites->show(self::LEARNCO, $who, $this->list)['on'];
        self::assertTrue($on(self::CARLA));
        self::assertFalse($on(self::LINA), 'a learner on the list');
        self::assertFalse($on(self::ADAM), 'an administrator who isn\'t on it');
        $this->may = [self::OMAR, self::LINA, self::ADAM];
        self::assertFalse($on(self::CARLA), 'without the permission');
        self::assertFalse($on(self::LINA), 'the permission alone is not enough');
        $this->refused(403, fn () => $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, 'new', 3));

        $this->settings->change(self::LEARNCO, self::ADAM, ['may_invite' => false]);
        self::assertFalse($on(self::OMAR), 'switched off');
        $this->settings->change(self::LEARNCO, self::ADAM, ['may_invite' => true]);
        self::assertTrue($on(self::OMAR));
        $this->all->setTenant(self::LEARNCO, SettingsRegistry::CUSTOMER_AREA_ENABLED, 'false');
        self::assertFalse($on(self::OMAR), 'they would have nowhere to go');
        $this->all->setTenant(self::LEARNCO, SettingsRegistry::CUSTOMER_AREA_ENABLED, null);
        $this->pdo->exec('UPDATE roles SET private_set_by = NULL WHERE id = ' . self::LEARNER);
        self::assertFalse($on(self::OMAR), 'the role is not private any more');
    }

    public function testTheWorkspaceStartsWithItOffAndRolesThatChangeSettingsHoldThePermission(): void
    {
        self::assertFalse($this->settings->get(2)['may_invite']);
        // Somebody must hold a permission to give it to a manager's role.
        $holders = function (string $name): array {
            $stmt = $this->pdo->query("SELECT rp.role_id FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id JOIN roles r ON r.id = rp.role_id WHERE p.name = '{$name}' AND r.name = 'admin' ORDER BY 1");

            return $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN);
        };
        self::assertNotEmpty($holders('chat:invite-list'));
        self::assertSame($holders('settings:write'), $holders('chat:invite-list'));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id JOIN roles r ON r.id = rp.role_id WHERE p.name = 'chat:invite-list' AND r.private_set_by IS NOT NULL"));
    }

    public function testTheRoleTheyGetIsPrivateAndSafeForCustomers(): void
    {
        self::assertSame([['id' => self::LEARNER, 'name' => 'learner']], $this->settings->inviteRoles(self::LEARNCO));
        $this->refused(422, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['invite_role_id' => 100]), 'a staff role');
        $this->refused(422, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['invite_role_id' => 102]), 'a private role that manages people');
        $this->refused(409, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['invite_role_id' => null]), 'on, with no role');
        self::assertSame(self::LEARNER, $this->settings->get(self::LEARNCO)['invite_role_id']);
    }

    /** Any address is something somebody chooses, never what an empty box means. */
    public function testInvitingNeedsADomainOrAnExplicitAnyAddress(): void
    {
        $change = fn (array $changes): array => $this->settings->change(self::LEARNCO, self::ADAM, $changes);
        $this->refused(409, fn () => $change(['invite_any_address' => false]), 'on, and nothing left to say where');
        $change(['may_invite' => false, 'invite_any_address' => false]);
        $this->refused(409, fn () => $change(['may_invite' => true]), 'an empty box');
        $this->refused(409, fn () => $change(['may_invite' => true, 'invite_domains' => ' , ']), 'nothing in the box');

        $change(['may_invite' => true, 'invite_domains' => 'learn.test']);
        $this->refused(409, fn () => $change(['invite_domains' => '']), 'emptied later');
        self::assertSame('learn.test', $this->settings->get(self::LEARNCO)['invite_domains']);
        self::assertSame(1, $this->invites->show(self::LEARNCO, self::CARLA, $this->list)['not_allowed']);

        // However the row came to say so, nothing chosen lets nobody in.
        $this->pdo->exec("UPDATE private_chat_settings SET invite_domains = '' WHERE tenant_id = " . self::LEARNCO);
        $seen = $this->invites->show(self::LEARNCO, self::CARLA, $this->list);
        self::assertSame([0, 3], [$seen['new'], $seen['not_allowed']]);

        $change(['invite_any_address' => true]);
        self::assertSame(3, $this->invites->show(self::LEARNCO, self::CARLA, $this->list)['new']);
    }

    public function testTheDomainOfferedIsTheAdministratorsOwnAndNeverAPublicMailService(): void
    {
        $emails = function (array $all): void {
            $this->pdo->exec('DELETE FROM profile_emails WHERE profile_id = ' . self::ADAM);
            foreach ($all as [$email, $verified, $primary]) {
                $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (?, ?, ?, ?)')->execute([self::ADAM, $email, $verified, $primary]);
            }
        };
        $emails([['adam@Learn.test', 1, 1]]);
        self::assertSame('learn.test', $this->settings->suggestedDomain(self::ADAM));
        $emails([['adam@gmail.com', 1, 1], ['adam@yahoo.co.uk', 1, 0]]);
        self::assertNull($this->settings->suggestedDomain(self::ADAM));
        $emails([['adam@learn.test', 0, 1]]);
        self::assertNull($this->settings->suggestedDomain(self::ADAM), 'not confirmed');
        $emails([['adam@gmail.com', 1, 1], ['adam@learn.test', 1, 0]]);
        self::assertSame('learn.test', $this->settings->suggestedDomain(self::ADAM));
    }

    public function testTheWorkspaceCanKeepToItsOwnDomains(): void
    {
        self::assertSame('learn.test other.test', $this->settings->change(self::LEARNCO, self::ADAM, ['invite_domains' => 'Learn.test, other.test', 'invite_any_address' => false])['invite_domains']);
        $this->refused(422, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['invite_domains' => 'not a domain']));
        $this->refused(422, fn () => $this->settings->change(self::LEARNCO, self::ADAM, ['invite_domains' => '@learn.test']));

        $seen = $this->invites->show(self::LEARNCO, self::CARLA, $this->list);
        self::assertSame([2, 1], [$seen['new'], $seen['not_allowed']], 'Mira is elsewhere');
        $this->ask(2);
        $this->send();
        self::assertSame(['sara@learn.test', 'zaid@learn.test'], array_column($this->mail, 'to'));
    }

    /** WHIT-1779. */
    public function testTheEmailAndThePageNameTheWorkspaceInTheReadersLanguage(): void
    {
        $this->pdo->exec("INSERT INTO localized_texts (tenant_id, entity_type, entity_id, field, language_code, value) VALUES (1, 'tenant', 1, 'name', 'ar', 'أكاديمية التعلّم')");
        $this->ask(3);
        $this->send();
        self::assertStringContainsString('at Learnco', $this->mail[0]['subject']);
        self::assertEquals(['en' => 'Learnco', 'ar' => 'أكاديمية التعلّم'], $this->invitations->preview($this->token(0))['tenant_names'] ?? null);

        self::assertSame('Example Bakery', (new WorkspaceName($this->pdo))->in(2, 'ar'), 'as first written when there is no other');
    }

    public function testAnArabicEmailCarriesTheArabicName(): void
    {
        $this->pdo->exec("INSERT INTO localized_texts (tenant_id, entity_type, entity_id, field, language_code, value) VALUES (1, 'tenant', 1, 'name', 'ar', 'أكاديمية التعلّم')");
        $this->all->setTenant(1, SettingsRegistry::LOCALE, 'ar');
        $this->ask(3);
        $this->send();
        self::assertStringContainsString('لدى أكاديمية التعلّم', $this->mail[0]['subject']);
        self::assertStringNotContainsString('Learnco', str_replace('learnco', '', $this->mail[0]['text']));
    }

    public function testAcceptingMakesACustomerAndThePluginHearsWhoItIs(): void
    {
        $this->ask(3);
        $this->send();
        self::assertCount(3, $this->mail);
        self::assertStringContainsString('Class 4B', $this->mail[0]['subject']);
        self::assertStringContainsString('Carla Coach', $this->mail[0]['text']);
        $token = $this->token(0);
        $preview = $this->invitations->preview($token);
        self::assertSame(['sara@learn.test', true, '/@learnco/home'], [$preview['email'] ?? null, $preview['customer_account'] ?? null, $preview['customer_area_path'] ?? null]);
        self::assertTrue($preview['for_chats'] ?? null);

        $done = $this->invitations->accept($token, 'hash');
        self::assertSame(InvitationService::ACCEPT_JOINED, $done['result']);
        $stmt = $this->pdo->query('SELECT m.kind, m.role_id, m.status, p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id WHERE m.profile_id = ' . (int) $done['profile_id']);
        self::assertEquals(['kind' => 'customer', 'role_id' => self::LEARNER, 'status' => 'active', 'display_name' => 'Sara Haddad'], $stmt === false ? null : $stmt->fetch(PDO::FETCH_ASSOC));
        self::assertSame(['type' => self::CLASS_TYPE, 'id' => '42', 'person' => 's-1', 'name' => 'Sara Haddad'], $this->joined[0]['annotations']['chat_list'] ?? null);
        self::assertSame($done['profile_id'], $this->joined[0]['profile_id']);
        // Nobody is signed in on the link's page, and the plugin still calls ChatLists::changed().
        self::assertSame(self::LEARNCO, $this->joined[0]['workspace'] ?? null);
        self::assertNull(TenantContext::getTenantId());
        self::assertSame('account', $this->state('Sara Haddad'));

        self::assertSame(InvitationService::ACCEPT_INVALID, $this->invitations->accept($token, 'hash')['result']);
        self::assertSame(InvitationService::LINK_USED, $this->invitations->whyNot($token));
    }

    public function testAnInvitationIsForItsOwnAddressAlone(): void
    {
        $this->ask(3);
        $this->send();
        $id = $this->int("SELECT id FROM invitations WHERE email = 'sara@learn.test'");

        self::assertSame(InvitationService::ACCEPT_INVALID, $this->invitations->acceptAsPerson($id, self::LINA)['result']);
        self::assertNull($this->invitations->resend($id, self::LEARNCO), 'the staff\'s own Resend has other limits');

        $done = $this->invitations->accept($this->token(0), 'hash');
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM profile_emails WHERE email = 'sara@learn.test' AND profile_id = " . (int) $done['profile_id']));
    }

    public function testALinkStopsWorkingWithTheSwitchTheRoleOrTheList(): void
    {
        $this->ask(3);
        $this->send();
        $token = $this->token(0);
        $closed = function (string $why) use ($token): void {
            self::assertSame(InvitationService::ACCEPT_INVALID, $this->invitations->accept($token, 'hash')['result'], $why);
            self::assertSame(InvitationService::LINK_CLOSED, $this->invitations->whyNot($token), $why);
            self::assertNull($this->invitations->preview($token), $why);
        };
        $this->settings->change(self::LEARNCO, self::ADAM, ['may_invite' => false]);
        $closed('inviting is off');
        $this->settings->change(self::LEARNCO, self::ADAM, ['may_invite' => true]);

        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 101, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'users:write'");
        $closed('the role may now manage people');
        $this->pdo->exec('DELETE FROM role_permissions WHERE role_id = 101');

        $this->pdo->exec('UPDATE chat_lists SET gone_at = CURRENT_TIMESTAMP');
        $closed('the class is gone');
        $this->pdo->exec('UPDATE chat_lists SET gone_at = NULL');

        $this->pdo->exec("UPDATE invitations SET expires_at = '2020-01-01 00:00:00'");
        self::assertSame(InvitationService::LINK_EXPIRED, $this->invitations->whyNot($token));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM profiles WHERE display_name = 'Sara Haddad'"));
    }

    public function testALinkWorksForFourteenDays(): void
    {
        $this->ask(3);
        $this->send();
        $stmt = $this->pdo->query("SELECT expires_at FROM invitations WHERE email = 'sara@learn.test'");
        $ends = (int) strtotime((string) ($stmt === false ? '' : $stmt->fetchColumn()) . ' UTC');
        self::assertEqualsWithDelta(time() + 14 * 86400, $ends, 5);
    }

    public function testOnceAWeekAndThreeTimesInAll(): void
    {
        $this->on4b = [new ChatListInvitee('s-1', 'Sara Haddad', 'sara@learn.test')];
        $this->ask(1);
        $this->send();
        $first = $this->token(0);
        self::assertSame([0, 0], $this->counts(), 'not again this week');
        $this->refused(409, fn () => $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, 'again', 1));

        foreach ([2, 3] as $time) {
            $this->age(7);
            self::assertSame([0, 1], $this->counts());
            $this->ask(1, 'again');
            $this->send();
            self::assertCount($time, $this->mail);
        }
        self::assertSame(InvitationService::LINK_REPLACED, $this->invitations->whyNot($first), 'the newest link is the one that works');
        $this->age(7);
        self::assertSame([0, 0], $this->counts(), 'three in all');
        self::assertSame('invited', $this->state('Sara Haddad'));
    }

    public function testTheNumberTheManagerConfirmedHasToBeRight(): void
    {
        $this->refused(409, fn () => $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, 'new', 4));
        $this->refused(422, fn () => $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, 'new', null));
        $this->refused(422, fn () => $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, 'everyone', 3));
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM chat_list_invites'));
    }

    public function testTheRestWaitWhenALimitIsReached(): void
    {
        $this->ask(3);
        $limits = $this->limits(perManager: 2);
        self::assertSame(['sent' => 2, 'skipped' => 0, 'failed' => 0], $this->send($limits));
        $this->invites = $this->invites($limits);
        $seen = $this->invites->show(self::LEARNCO, self::CARLA, $this->list);
        self::assertSame(1, $seen['waiting']);
        self::assertEqualsWithDelta(time() + 86400, (int) strtotime((string) $seen['next_at']), 5);
        self::assertSame(0, $this->send($limits)['sent'], 'still full');
        $this->age(1);
        self::assertSame(1, $this->send($limits)['sent'], 'a day later');
        self::assertCount(3, $this->mail);
    }

    public function testOneManagersLimitHoldsUpNobodyElse(): void
    {
        $this->ask(3);
        $limits = $this->limits(perManager: 1);
        $this->pdo->exec('UPDATE chat_list_invites SET invited_by_profile_id = ' . self::OMAR . " WHERE person_key = 's-3'");
        self::assertSame(2, $this->send($limits)['sent']);
        self::assertSame(['sara@learn.test', 'mira@elsewhere.test'], array_column($this->mail, 'to'));
    }

    public function testTheWorkspaceAndTheInstallationHaveALimitToo(): void
    {
        $this->ask(3);
        self::assertSame(1, $this->send($this->limits(perWorkspace: 1))['sent']);
        self::assertSame(1, $this->invites($this->limits(perWorkspace: 1))->waiting(self::LEARNCO)['next_at'] === null ? 0 : 1);

        // Another workspace's emails count for the installation.
        $this->pdo->exec("INSERT INTO chat_lists (id, tenant_id, list_type, list_key, name_en, defaults) VALUES (900, 2, 'acme_classes:class', '7', 'Bread', '{}')");
        $this->pdo->exec("INSERT INTO chat_list_invites (tenant_id, chat_list_id, person_key, email_hash, state, sent_at) VALUES (2, 900, 'x', 'x', 'sent', '" . gmdate('Y-m-d H:i:s') . "')");
        $this->all->setGlobal(SettingsRegistry::PRIVATE_CHATS_INVITATIONS_PER_DAY, '2');
        self::assertSame(0, $this->send()['sent']);
        $this->all->setGlobal(SettingsRegistry::PRIVATE_CHATS_INVITATIONS_PER_DAY, '0');
        $this->send();
        self::assertSame(2, $this->int('SELECT COUNT(*) FROM chat_list_invites WHERE sent_at IS NOT NULL'));
        $this->all->setGlobal(SettingsRegistry::PRIVATE_CHATS_INVITATIONS_PER_DAY, '3');
        self::assertSame(1, $this->send()['sent']);
    }

    public function testEveryRuleIsAskedAgainBeforeEachEmail(): void
    {
        $this->ask(3);
        array_splice($this->on4b, 1, 1);
        self::assertSame(['sent' => 2, 'skipped' => 1, 'failed' => 0], $this->send(), 'Sara left the class');
        self::assertNotContains('sara@learn.test', array_column($this->mail, 'to'));

        $this->on4b[] = new ChatListInvitee('s-4', 'Tala Aziz', 'tala@learn.test');
        $this->ask(1);
        $this->may = [];
        self::assertSame(['sent' => 0, 'skipped' => 1, 'failed' => 0], $this->send(), 'Carla may not invite any more');
    }

    public function testAnAdministratorStopsWhatWaits(): void
    {
        $this->ask(3);
        $waiting = $this->invites->waiting(self::LEARNCO);
        self::assertSame([3, [['name' => ['en' => 'Class 4B', 'ar' => null], 'waiting' => 3]], null], [$waiting['waiting'], $waiting['lists'], $waiting['next_at']]);
        self::assertSame(3, $this->invites->stop(self::LEARNCO, self::ADAM));
        self::assertSame(0, $this->send()['sent']);
        self::assertSame(3, $this->invites->show(self::LEARNCO, self::CARLA, $this->list)['new'], 'nobody was invited');
    }

    public function testAnEmailThatDidNotGoIsNotCountedAndWaits(): void
    {
        $this->ask(3);
        $this->mailFails = true;
        self::assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 1], $this->send(), 'it stops at the first');
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM chat_list_invites WHERE sent_at IS NOT NULL'));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM invitations WHERE status = 'pending'"));
        $this->mailFails = false;
        self::assertSame(0, $this->send()['sent'], 'a few minutes of quiet first');
        $this->pdo->exec("UPDATE chat_list_invites SET tried_at = '2020-01-01 00:00:00' WHERE tried_at IS NOT NULL");
        self::assertSame(3, $this->send()['sent']);
        self::assertSame('sara@learn.test', $this->mail[2]['to'], 'the one that failed goes last');
    }

    public function testNothingIsCountedWhereNoEmailLeaves(): void
    {
        $this->ask(3);
        $this->all->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'false');
        self::assertSame(['sent' => 0, 'skipped' => 0, 'failed' => 0], $this->send());
        self::assertSame(3, $this->invites->show(self::LEARNCO, self::CARLA, $this->list)['waiting']);
    }

    public function testSomebodyElsesInvitationAndAnAnswerOfNoStay(): void
    {
        $admins = $this->invitations->invite(self::LEARNCO, 'sara@learn.test', 100);
        self::assertSame([2, 0], $this->counts());
        self::assertSame('invited', $this->state('Sara Haddad'));
        self::assertSame(InvitationService::INVITE_NOT_SENT, $this->invitations->inviteFromList(self::LEARNCO, $this->list, 'sara@learn.test', self::LEARNER, self::CARLA, [], 14)['result']);
        self::assertNotNull($this->invitations->preview($admins['token']));

        $this->ask(2);
        $this->send();
        $this->pdo->exec("UPDATE invitations SET status = 'declined' WHERE email = 'zaid@learn.test'");
        $this->age(8);
        self::assertSame([0, 1], $this->counts(), 'Zaid said no; Mira may hear again');
    }

    public function testSomebodyWhoBelongsHereInAnyWayIsNotInvited(): void
    {
        foreach (['suspended', 'invited'] as $status) {
            $this->pdo->exec("UPDATE memberships SET status = '{$status}' WHERE profile_id = " . self::LINA);
            self::assertSame('account', $this->state('Lina Learner'), $status);
        }
        $this->on4b = [new ChatListInvitee('s-20', 'Lina Learner', 'lina@home.test', self::LINA)];
        self::assertSame([0, 0], $this->counts(), 'the plugin knows her account; her address there is another');
    }

    public function testEverySendingIsInTheAuditLogWithoutTheAddress(): void
    {
        $this->ask(3);
        $this->send();
        $stmt = $this->pdo->query("SELECT action, actor_user_id, metadata FROM audit_log WHERE action LIKE 'private_chat.invite%' ORDER BY id");
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertSame(['private_chat.invites_asked', 'private_chat.invited', 'private_chat.invited', 'private_chat.invited'], array_column($rows, 'action'));
        self::assertSame([self::CARLA], array_values(array_unique(array_map(intval(...), array_column($rows, 'actor_user_id')))));
        self::assertStringNotContainsString('@', (string) json_encode($rows));
    }

    public function testAConnectedAppIsRefused(): void
    {
        $handler = new PrivateChatInvitesApiHandler($this->groups, $this->invites, static fn (int $tenantId, int $who): bool => $who === self::ADAM);
        TenantContext::setTenantId(self::LEARNCO);
        $ask = static function (string $method, string $call, int $who, array $extra = []) use ($handler): int {
            $request = new Request($method, '/api/me/private-chats/1/invitations', [], '{"who":"new","count":3}');
            $request->user = (object) (['profile_id' => $who] + $extra);

            $response = match ($call) {
                'show' => $handler->show($request, ['id' => '1']),
                'stop' => $handler->stop($request),
                default => $handler->waiting($request),
            };

            return $response->getStatusCode();
        };
        self::assertSame(403, $ask('GET', 'show', self::CARLA, ['type' => 'mcp']));
        self::assertSame(403, $ask('DELETE', 'stop', self::ADAM, ['type' => 'mcp']));
        self::assertSame(200, $ask('GET', 'waiting', self::ADAM));
        self::assertSame(403, $ask('GET', 'waiting', self::CARLA), 'only administrators');
        self::assertSame(403, $ask('DELETE', 'stop', self::CARLA));
    }

    public function testTheJobAsksForEachWorkspaceBehindEverythingElse(): void
    {
        $sending = $this->sending();
        $job = new ChatListInvitesJob(fn (): array => ChatListInviteSending::workspaces($this->pdo), static fn (): ChatListInviteSending => $sending, new QueueService(new JobRepository($this->pdo)));
        self::assertFalse(ChatListInviteSending::anyWaiting($this->pdo));
        $this->ask(3);
        self::assertTrue(ChatListInviteSending::anyWaiting($this->pdo));
        // A workspace that is closing invites nobody; its rows wait in case it opens again.
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'closing', deletion_purge_at = '2099-01-01 00:00:00' WHERE id = 1");
        self::assertFalse(ChatListInviteSending::anyWaiting($this->pdo));
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'active', deletion_purge_at = NULL WHERE id = 1");
        self::assertSame(['workspaces' => 1], $job->handle([]));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM jobs WHERE name = 'core.chat.invites' AND tenant_id = 1 AND priority = 50"));
        TenantContext::setTenantId(self::LEARNCO);
        $job->handle([]);
        self::assertSame(3, $this->int("SELECT COUNT(*) FROM chat_list_invites WHERE state = 'sent'"));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function limits(int $perManager = 600, int $perWorkspace = 1000): ChatListInviteLimits
    {
        return new ChatListInviteLimits($this->pdo, $this->all, $perManager, $perWorkspace);
    }

    private function invites(?ChatListInviteLimits $limits = null): ChatListInvites
    {
        return new ChatListInvites(
            $this->pdo,
            $this->registry,
            $this->rule,
            new PrivateChatSwitch($this->pdo, $this->registry, $this->settings),
            $this->settings,
            $this->all,
            $limits ?? $this->limits(),
            fn (int $tenantId, int $who): bool => in_array($who, $this->may, true),
            new AuditLogger($this->pdo),
        );
    }

    private function sending(?ChatListInviteLimits $limits = null): ChatListInviteSending
    {
        $mailer = new class (function (string $to, string $subject, string $text): void {
            if ($this->mailFails) {
                throw new \RuntimeException('550 refused');
            }
            $this->mail[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
        }) implements Mailer {
            /** @param \Closure(string, string, string): void $to */
            public function __construct(private readonly \Closure $to)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->to)($toEmail, $subject, $textBody);
            }
        };

        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->all);
        $sender->useBranding(new BrandingService($this->all));
        $sender->useWorkspaceNames(new WorkspaceName($this->pdo));

        return new ChatListInviteSending(
            $this->pdo,
            $this->invites,
            $limits ?? $this->limits(),
            $this->settings,
            $this->invitations,
            new ChatListInviteMailer($sender, 'https://app.whity.test/accept-invitation'),
            new AuditLogger($this->pdo),
        );
    }

    /** @return array{sent: int, skipped: int, failed: int} */
    private function send(?ChatListInviteLimits $limits = null): array
    {
        return $this->sending($limits)->run(self::LEARNCO);
    }

    private function ask(int $count, string $who = 'new'): void
    {
        $this->invites->ask(self::LEARNCO, self::CARLA, $this->list, $who, $count);
    }

    /** @return array{0: int, 1: int} */
    private function counts(): array
    {
        $seen = $this->invites->show(self::LEARNCO, self::CARLA, $this->list);

        return [$seen['new'], $seen['again']];
    }

    private function state(string $name): ?string
    {
        return array_column($this->invites->show(self::LEARNCO, self::CARLA, $this->list)['people'], 'state', 'name')[$name] ?? null;
    }

    /** Everything sent so far happened this many days earlier. */
    private function age(int $days): void
    {
        $stmt = $this->pdo->query('SELECT id, sent_at FROM chat_list_invites WHERE sent_at IS NOT NULL');
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $this->pdo->prepare('UPDATE chat_list_invites SET sent_at = ? WHERE id = ?')
                ->execute([gmdate('Y-m-d H:i:s', (int) strtotime($row['sent_at'] . ' UTC') - $days * 86400 - 1), $row['id']]);
        }
    }

    private function token(int $mail): string
    {
        self::assertSame(1, preg_match('/token=([0-9a-f]{64})&lang=en\b/', $this->mail[$mail]['text'], $m), 'the page opens in the email\'s language');

        return $m[1] ?? '';
    }

    /** @param \Closure(): mixed $call */
    private function refused(int $status, \Closure $call, string $why = ''): void
    {
        try {
            $call();
        } catch (ChatException $e) {
            self::assertSame($status, $e->status(), $e->plain() . ' ' . $why);

            return;
        }
        self::fail('it was allowed. ' . $why);
    }

    private function int(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    private function source(): ChatListInviteSource
    {
        return new class (fn (): array => $this->on4b) implements ChatListInviteSource {
            /** @param \Closure(): list<ChatListInvitee> $people */
            public function __construct(private readonly \Closure $people)
            {
            }

            public function type(): string
            {
                return 'acme_classes:class';
            }

            public function list(string $id): ?ChatList
            {
                return $id === '42' ? new ChatList('Class 4B', [new ChatListStaff(10), new ChatListStaff(11)], [20], 3) : null;
            }

            public function openIds(): iterable
            {
                return ['42'];
            }

            public function invitees(string $id): iterable
            {
                return $id === '42' ? ($this->people)() : [];
            }
        };
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco'), (2, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (100, 'coach', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'plugin', CURRENT_TIMESTAMP), (102, 'monitor', '', 1, 'plugin', CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT 102, id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'users:write'");
        $people = [
            self::CARLA => ['Carla Coach', 100, 'member'], self::OMAR => ['Omar Coach', 100, 'member'], self::LINA => ['Lina Learner', 101, 'customer'],
            self::ADAM => ['Adam Admin', 100, 'member'], self::MONA => ['Mona Admin', 100, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
        $pdo->exec('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (' . self::LINA . ", 'lina@learn.test', true, true, CURRENT_TIMESTAMP)");
    }
}
