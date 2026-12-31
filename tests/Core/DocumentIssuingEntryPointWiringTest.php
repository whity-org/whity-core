<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\TestCase;

/**
 * Both production entry points must register the issuing service and the
 * template slots (WHIT-742, DOCUMENT-AUTOMATION.md 3.5).
 *
 * Workspace automations run in `queue:work`, and plugin listeners in
 * `events:relay`. Registered over HTTP only, issuing from a slot would work in
 * a request and throw in the worker, which is exactly where an automation's
 * `issue_document` step runs: the divergence bug class #717 and #724 paid for.
 *
 * public/index.php and BaseCommand::setupKernel() can't run in a unit test,
 * so this pins the wiring by reading their source, as
 * SequenceAllocatorEntryPointWiringTest does.
 */
final class DocumentIssuingEntryPointWiringTest extends TestCase
{
    private const ENTRY_POINTS = ['public/index.php', 'src/Cli/Commands/BaseCommand.php'];

    public function testBothEntryPointsRegisterTheIssuingService(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            self::assertMatchesRegularExpression(
                '/register_service\(\s*\\\\?Whity\\\\Core\\\\Document\\\\Issuing\\\\TemplateIssuing::class/',
                $this->read($relative),
                "{$relative} must register TemplateIssuing, or an automation issuing a document works in one process and throws in the other."
            );
        }
    }

    public function testBothEntryPointsRegisterTheSlotsFromTheWorkspacesPlugins(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            $source = $this->read($relative);
            self::assertMatchesRegularExpression(
                '/register_service\(\s*\\\\?Whity\\\\Core\\\\Document\\\\Slots\\\\TemplateSlotRegistry::class/',
                $source,
                "{$relative} must register the slot registry."
            );
            self::assertMatchesRegularExpression(
                '/new\s+\\\\?Whity\\\\Core\\\\Document\\\\Slots\\\\TemplateSlotRegistry\(\s*(\$liveManifests|static fn \(int \$tenantId\): array => \$tenantManifestHost->manifestsFor\(\$tenantId\))/',
                $source,
                "{$relative} must read slots from the workspace's live plugins."
            );
        }
    }

    public function testBothEntryPointsServeWorkspacePluginRecordsToTemplates(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            self::assertMatchesRegularExpression(
                '/addTenantSource\(\s*static fn \(int \$tenantId\): array => \\\\?Whity\\\\Core\\\\Document\\\\Fields\\\\TenantRecordFieldProvider::forManifests\(/',
                $this->read($relative),
                "{$relative} must add the workspace record types to the field registry, or a template for a workspace plugin's record can't be issued there."
            );
        }
    }

    /**
     * `queue:work` is not a BaseCommand and never runs setupKernel(), so the
     * kernel's registrations don't reach it. It registers its own through
     * WorkerDocumentServices, and gives its plugin loader the registries.
     */
    public function testTheQueueWorkerRegistersItsOwnDocumentServices(): void
    {
        $worker = $this->read('src/Cli/Commands/QueueWorkCommand.php');
        self::assertMatchesRegularExpression('/\$documentRegistries = \\\\?Whity\\\\Core\\\\Document\\\\Issuing\\\\WorkerDocumentServices::register\(/', $worker);
        // The kill switch (WHIT-1338), the plugins' settings (WHIT-1526), the wallet cards (WHIT-1525) what KPIs count (WHIT-1511) and the workspaces' switches (WHIT-2042) may follow the registries.
        self::assertMatchesRegularExpression('/PluginJobs::register\([^;]*\$documentRegistries(, \$messageChannels)?(, static fn \(string \$name\): bool => \$activation->isKilled\(\$name\)(, \$pluginSettings(, \$walletIssuers(, \$metricRegistry(, \$activation)?)?)?)?)?\);/', $worker);
        self::assertStringContainsString(
            "\$loader->setDocumentRegistries(\$documentRegistries['slots'], \$documentRegistries['fields']);",
            $this->read('src/Core/Queue/PluginJobs.php'),
        );
    }

    /**
     * Background issuing trusts the worker, not the plugin, to say whose job is
     * running (WHIT-742 slice 3): the job's plugin is the registry's answer.
     */
    public function testTheQueueWorkerNamesAJobsPluginFromItsOwnRegistry(): void
    {
        $worker = $this->read('src/Cli/Commands/QueueWorkCommand.php');
        self::assertStringContainsString('$plugin = $registry->sourceOf($job);', $worker);
        self::assertMatchesRegularExpression('/WorkerDocumentServices::register\([^;]*\$jobPlugin,\s*(?:\$workerBranding,\s*)?\);/s', $worker);
    }

    public function testBothEntryPointsGiveTheLoaderTheDocumentRegistriesBeforeLoading(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            self::assertMatchesRegularExpression(
                '/\$pluginLoader->setDocumentRegistries\(\$templateSlotRegistry, \$documentFieldRegistry, \$documentBlockRegistry\);\s*\$pluginLoader->load\(\);/',
                $this->read($relative),
                "{$relative} must hand the loader the slot, field and block registries before load(), or code plugins' slots and blocks (SDK 1.103) never register there."
            );
        }
    }

    public function testBothEntryPointsRegisterTheSdkDocumentsService(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            self::assertMatchesRegularExpression(
                '/register_service\(\s*\\\\?Whity\\\\Sdk\\\\Documents\\\\Documents::class,\s*new \\\\?Whity\\\\Core\\\\Document\\\\Issuing\\\\SdkDocuments\(/',
                $this->read($relative),
                "{$relative} must register the SDK's Documents, or a plugin resolving it gets an exception."
            );
        }
    }

    /** WHIT-996 (SDK 1.82): the template reader, in both entry points and the worker. */
    public function testEveryEntryPointRegistersTheSdkTemplatesReader(): void
    {
        $pattern = '/register_service\(\s*\\\\?Whity\\\\Sdk\\\\Documents\\\\Templates::class,\s*\\\\?(Whity\\\\Core\\\\Document\\\\Issuing\\\\)?SdkTemplates::build\(/';
        foreach ([...self::ENTRY_POINTS, 'src/Core/Document/Issuing/WorkerDocumentServices.php'] as $relative) {
            self::assertMatchesRegularExpression(
                $pattern,
                $this->read($relative),
                "{$relative} must register the SDK's Templates, or a plugin resolving it gets an exception."
            );
        }
        self::assertMatchesRegularExpression(
            '/SdkTemplates::build\(\$pdo, \$roleChecker, \$resourceTypes, \$settings, \$slots, \$jobPlugin\)/',
            $this->read('src/Core/Document/Issuing/WorkerDocumentServices.php'),
            'The worker reads templates for the same caller it issues for: the job\'s plugin, from its own registry.'
        );
    }

    /** WHIT-997 (SDK 1.83): every entry point can start a bulk issue, and only the worker runs one. */
    public function testBulkIssuingIsWiredAndTheWorkerRunsIt(): void
    {
        foreach (self::ENTRY_POINTS as $relative) {
            self::assertMatchesRegularExpression(
                '/bulk: new \\\\?Whity\\\\Core\\\\Document\\\\Issuing\\\\BulkIssuing\(/',
                $this->read($relative),
                "{$relative} must give Documents its bulk issuing, or issueMany() refuses."
            );
        }
        $services = $this->read('src/Core/Document/Issuing/WorkerDocumentServices.php');
        self::assertStringContainsString('\\Whity\\register_service(BulkIssuing::class, $bulk);', $services);
        self::assertStringContainsString('new SdkDocuments($issuing, $roleChecker, $jobPlugin, $slots, $bulk)', $services);
        self::assertMatchesRegularExpression(
            '/\$registry->register\(\s*\\\\Whity\\\\Core\\\\Document\\\\Issuing\\\\IssueBatchJob::NAME,\s*new \\\\Whity\\\\Core\\\\Document\\\\Issuing\\\\IssueBatchJob\(\\\\Whity\\\\app\(\\\\Whity\\\\Core\\\\Document\\\\Issuing\\\\BulkIssuing::class\)\),\s*false\s*\)/',
            $this->read('src/Cli/Commands/QueueWorkCommand.php'),
            'queue:work must run the batches, and the job must not be API-submittable.'
        );
    }

    public function testTheWorkerReadsAFreshSetOfPluginsForEachIssue(): void
    {
        // A worker lives for many jobs; a manifest cached from the last job
        // would issue from a plugin the workspace has since switched off.
        self::assertMatchesRegularExpression(
            '/\$tenantManifestHost->resetRequest\(\);\s*return \$tenantManifestHost->manifestsFor\(\$tenantId\);/',
            $this->read('src/Cli/Commands/BaseCommand.php'),
        );
    }

    private function read(string $relative): string
    {
        $source = file_get_contents(__DIR__ . '/../../' . $relative);
        self::assertIsString($source, "Unable to read {$relative}");

        return $source;
    }
}
