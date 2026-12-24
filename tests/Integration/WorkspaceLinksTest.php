<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Tenant\CoreTables;
use Whity\Core\Tenant\Deletion\PurgeTables;
use Whity\Core\Tenant\Deletion\WorkspacePurge;

/**
 * Deleting a workspace (WHIT-1368) names it in every delete. A foreign key does
 * not: ON DELETE CASCADE or SET NULL reaches whatever row points there, in any
 * workspace. So every such key is listed in workspace-links.txt, and a new one
 * fails here until somebody has asked: can a row of one workspace point at a
 * row of another by it?
 *
 *  - No, it is meant to link rows of one workspace: add the line. If it
 *    happens all the same, the deletion waits and says which key it is.
 *  - Yes: add the line, and what is meant to happen to
 *    {@see WorkspacePurge::linksFromOthers()}, with a row in
 *    WorkspacePurgeRealEngineTest.
 */
final class WorkspaceLinksTest extends TestCase
{
    private const LIST = __DIR__ . '/workspace-links.txt';

    public function testEveryKeyThatCouldReachAnotherWorkspaceIsListed(): void
    {
        $db = SchemaFromMigrations::make();
        $tables = new PurgeTables($db);
        $real = [];
        foreach ($tables->linksBetweenWorkspaces() as $key => $link) {
            // SQLite keeps two tables that migration 165 drops on PostgreSQL.
            if (in_array($link['rule'], ['CASCADE', 'SET NULL', 'SET DEFAULT'], true) && CoreTables::isCoreTable($link['child']) && CoreTables::isCoreTable($link['parent'])) {
                $real[] = "{$key} -> {$link['parent']} {$link['rule']}";
            }
        }
        $isPostgres = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
        $listed = [];
        foreach (explode("\n", str_replace("\r", '', (string) file_get_contents(self::LIST))) as $line) {
            $key = str_replace(' (PostgreSQL)', '', $line);
            if ($line !== '' && $line[0] !== '#' && ($isPostgres || $key === $line)) {
                $listed[] = $key;
            }
        }

        // New: can a row of one workspace point at another's by these? See the top of this test. Gone: take them off the list.
        self::assertSame(['new' => [], 'gone' => []], ['new' => array_values(array_diff($real, $listed)), 'gone' => array_values(array_diff($listed, $real))]);
        self::assertSame([], array_diff_key(WorkspacePurge::linksFromOthers(), $tables->linksBetweenWorkspaces()));
    }

    /** What belongs to a person or to the installation, and goes when the workspace's row does. */
    public function testWhatNoWorkspaceOwnsAndGoesWithOne(): void
    {
        self::assertSame([
            // A person's consent to one platform means nothing without it.
            'customer_consents.scope_platform_id' => 'CASCADE',
            // A code that works for minutes, for a form that is gone.
            'email_sign_in_codes.form_id' => 'CASCADE',
            // The phone is signed out with the session.
            'push_devices.session_id' => 'CASCADE',
        ], (new PurgeTables(SchemaFromMigrations::make()))->linksFromNobodys());
    }
}
