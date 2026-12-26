<?php

declare(strict_types=1);

/**
 * One of two processes doing the same learning write at the same moment
 * (LearningRaceRealEngineTest). Waits at the gate the test holds, then does
 * its part and prints what happened as JSON.
 *
 * argv: dsn user password schema action arg1 arg2
 *   finish <test uuid> <answer uuid>  a phone sending a finished test
 *   tag <topic value> <skill or ->    a plugin tagging question q1
 *   topic <key>                       a plugin naming a new topic group
 */

require __DIR__ . '/../../../../vendor/autoload.php';

use Whity\Core\Learning\Items;
use Whity\Core\Learning\Practice;
use Whity\Core\Learning\Results;
use Whity\Core\Plugin\HostWorkspaceLearning;

[, $dsn, $user, $password, $schema, $action, $one, $two] = $argv;
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO ' . $schema . ', public');
$pdo->query('SELECT pg_advisory_lock_shared(4242)');
$pdo->query('SELECT pg_advisory_unlock_shared(4242)');

$said = static fn (\Throwable $e): string => (property_exists($e, 'status') ? (string) $e->status : get_class($e)) . ' ' . $e->getMessage();
$out = [];
if ($action === 'finish') {
    $practice = new Practice($pdo, new Items($pdo));
    try {
        $s = $practice->startSession(1, 1, 61, $one, 'timed', [1], [], 600);
        $out['session'] = (int) $s['id'];
        $out['stored'] = $practice->answer(1, 1, 61, $two, (int) $s['id'], 1, 1, ['choices' => ['true']], true, 5, false, new DateTimeImmutable('-1 minute'))['stored'];
    } catch (\Throwable $e) {
        $out['error'] = $said($e);
    }
    if (isset($s)) {
        try {
            $practice->updateSession(1, 61, (int) $s['id'], (int) $s['version'], 30, 'submitted');
            $out['submit'] = 'ok';
        } catch (\Throwable $e) {
            $out['submit'] = $said($e);
        }
    }
} else {
    $learning = (new HostWorkspaceLearning($pdo, new Results($pdo, 'test-secret'), static fn (): ?int => null))
        ->pinnedTo(static fn (): int => 1, static fn (string $permission, int $t): bool => true);
    try {
        if ($action === 'tag') {
            $learning->tag(1, 'q1', ['chapter' => [$one]], $two === '-' ? [] : [$two]);
        } else {
            $learning->saveTopic(1, $one, ['en' => 'Group ' . $one], [['key' => 'a', 'name' => ['en' => 'A']], ['key' => 'b', 'name' => ['en' => 'B']]]);
        }
        $out['ok'] = true;
    } catch (\Throwable $e) {
        $out['error'] = $said($e);
    }
}
echo json_encode($out);
