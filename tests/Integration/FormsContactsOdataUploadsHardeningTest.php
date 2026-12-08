<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\CustomFields\CustomFieldImportTargets;
use Whity\Core\CustomFields\CustomFieldRepository;
use Whity\Core\CustomFields\CustomFieldService;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\FeedDataset;
use Whity\Core\Report\Feed\FeedQueryException;
use Whity\Core\Report\Feed\FeedRequestParser;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\S3\StreamObjectHttpTransport;

/**
 * Security regression tests for PR E:
 * - #2665: CustomFieldImportTargets enforces field-level edit_permission
 * - #2673: OData FeedRequestParser $filter length/depth caps & FeedAccess workspace concurrency cap
 * - #2675: StreamObjectHttpTransport blocks CRLF header injection
 */
final class FormsContactsOdataUploadsHardeningTest extends TestCase
{
    private PDO $pdo;
    private int $tenantId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->prepare("INSERT INTO tenants (name, slug) VALUES ('PR E Hardening', ?)")
            ->execute(['pre-' . bin2hex(random_bytes(4))]);
        $this->tenantId = (int) $this->pdo->lastInsertId();
        TenantContext::setTenantId($this->tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testCustomFieldImportTargetsEnforcesEditPermission(): void
    {
        $repo = new CustomFieldRepository($this->pdo);
        $service = new CustomFieldService($this->pdo, $repo, new \Whity\Core\CustomFields\CustomFieldRecordTypes());
        $repo->insert($this->tenantId, [
            'record_type' => 'contact',
            'field_key' => 'credit_tier',
            'label' => (string) json_encode(['en' => 'Credit Tier']),
            'kind' => 'text',
            'options_json' => '[]',
            'show_in_list' => false,
            'is_required' => false,
            'edit_permission' => 'settings:write',
            'sort_order' => 0,
            'created_by_profile_id' => null,
            'owner_plugin' => null,
        ], null);

        $targets = new CustomFieldImportTargets($service, $repo, 'contact');

        // Unset checker MUST fail closed (#2665).
        self::assertArrayNotHasKey('field:credit_tier', $targets->targets($this->tenantId));
        self::assertArrayHasKey('error', $targets->check($this->tenantId, 'field:credit_tier', 'gold'));

        // Caller lacking settings:write MUST be refused on write() too.
        $denied = false;
        try {
            CustomFieldImportTargets::runWithPermissionChecker(
                static fn (string $perm): bool => $perm !== 'settings:write',
                fn (): null => $this->invokeWrite($targets, 1, ['field:credit_tier' => 'gold']),
            );
        } catch (ContactRejectedException $e) {
            $denied = $e->status === 403;
        }
        self::assertTrue($denied, 'write() must throw 403 when caller lacks edit_permission (#2665)');

        // Caller holding settings:write sees and validates the field normally.
        $allowedTargets = CustomFieldImportTargets::runWithPermissionChecker(
            static fn (string $perm): bool => $perm === 'settings:write',
            fn (): array => $targets->targets($this->tenantId),
        );
        self::assertArrayHasKey('field:credit_tier', $allowedTargets);
    }

    public function testFeedAccessEnforcesWorkspaceConcurrencyCap(): void
    {
        $access = new FeedAccess(new DatabaseSharedStore($this->pdo), 'pepper-test');

        // Admit up to WORKSPACE_AT_ONCE across distinct keys.
        for ($k = 1; $k <= FeedAccess::WORKSPACE_AT_ONCE; $k++) {
            self::assertNull($access->admit($this->tenantId, $k));
        }

        // The next concurrent request on a brand-new key MUST be rejected with retry wait (#2673).
        $wait = $access->admit($this->tenantId, FeedAccess::WORKSPACE_AT_ONCE + 1);
        self::assertNotNull($wait, 'Workspace concurrency cap must reject excess parallel feed requests (#2673)');

        // Releasing one slot allows the next request in.
        $access->release(1, $this->tenantId);
        self::assertNull($access->admit($this->tenantId, FeedAccess::WORKSPACE_AT_ONCE + 2));
    }

    public function testFeedRequestParserBoundsFilterLengthAndDepth(): void
    {
        $dataset = new \Whity\Core\Report\Feed\Datasets\InvoicesDataset(new PDO('sqlite::memory:'));

        // Over 2048 chars MUST be rejected (#2673).
        $tooLong = "status eq '" . str_repeat('a', 2100) . "'";
        try {
            FeedRequestParser::parse($dataset, ['$filter' => $tooLong]);
            self::fail('Expected FeedQueryException for oversized $filter');
        } catch (FeedQueryException $e) {
            self::assertSame(400, $e->status);
        }

        // Nesting depth > 10 MUST be rejected (#2673).
        $deep = str_repeat('(', 12) . "status eq 'x'" . str_repeat(')', 12);
        try {
            FeedRequestParser::parse($dataset, ['$filter' => $deep]);
            self::fail('Expected FeedQueryException for deeply nested $filter');
        } catch (FeedQueryException $e) {
            self::assertSame(400, $e->status);
        }
    }

    public function testS3TransportRejectsCrlfHeaderInjection(): void
    {
        $transport = new StreamObjectHttpTransport();
        $this->expectException(\InvalidArgumentException::class);
        $transport->send('GET', 'https://example.com/bucket/key', ['X-Custom' => "ok\r\nX-Injected: evil"], null);
    }

    /** @param array<string, mixed> $values */
    private function invokeWrite(CustomFieldImportTargets $targets, int $contactId, array $values): null
    {
        $targets->write($this->tenantId, $contactId, $values);

        return null;
    }
}
