<?php

declare(strict_types=1);

/**
 * The second of two people at once, for RemovedWhileAcceptingPostgresTest: takes
 * somebody out of a workspace, or accepts their invitation, on its own connection.
 * What to do comes on stdin; the answer goes to stdout.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Whity\Api\UsersApiHandler;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;

/** @var array{dsn: string, user: string, password: string, schema: string, do: string, tenant: int, admin: int, person: int, token: string} $job */
$job = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$pdo = new PDO($job['dsn'], $job['user'], $job['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO "' . $job['schema'] . '", public');
$pdo->exec("SET application_name = 'second-at-once'");

try {
    if ($job['do'] === 'accept') {
        echo (new InvitationService($pdo, new ProfileProvisioner($pdo)))->accept($job['token'], null)['result'];
    } else {
        TenantContext::setTenantId($job['tenant']);
        $request = new Request('DELETE', '/api/users/' . $job['person'], [], '');
        $request->user = (object) ['profile_id' => $job['admin'], 'active_tenant_id' => $job['tenant']];
        echo (new UsersApiHandler($pdo, new HookManager()))->delete($request, ['id' => (string) $job['person']])->getStatusCode();
    }
} catch (Throwable $e) {
    echo 'failed: ' . $e->getMessage();
}
