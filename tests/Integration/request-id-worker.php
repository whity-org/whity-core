<?php

declare(strict_types=1);

// One phone for CustomerMessageRequestIdPostgresTest: reads one job a line,
// says "ready", waits at the starting line (a shared advisory lock the test
// holds), sends the customer's message the way the customer area does, and
// writes the outcome as JSON.

use Whity\Core\Messaging\ConversationRepository;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessageRepository;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Messaging\RequestIdConflict;
use Whity\Core\Messaging\WebChat\WebChatChannel;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Sdk\Messaging\InboundMessage;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** @var list<string> $args */
$args = $_SERVER['argv'] ?? [];
[, $dsn, $schema] = $args;
$pdo = new PDO($dsn, (string) (getenv('PHPUNIT_PG_USER') ?: 'whity'), (string) (getenv('PHPUNIT_PG_PASSWORD') ?: ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO "' . $schema . '", public');
$channels = new MessageChannelRegistry();
$channels->registerCore(new WebChatChannel(new MessagingSettings($pdo, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'))));
$messaging = new MessagingService($pdo, new ConversationRepository($pdo), new MessageRepository($pdo), $channels, static fn (string $n, array $p, array $o): int => 1);
$told = 0;
$messaging->useChangeNotice(static function () use (&$told): void {
    $told++;
});

while (($line = fgets(STDIN)) !== false) {
    $job = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    $pdo->query('SELECT pg_advisory_lock_shared(' . (int) $job['gate'] . ')');
    // A phone told to wait goes second: one order on purpose.
    if (($job['wait_ms'] ?? 0) > 0) {
        usleep((int) $job['wait_ms'] * 1000);
    }
    $before = $told;
    $external = MessagingService::customerRequestId((int) $job['profile'], (string) $job['request_id']);
    try {
        $m = $messaging->ingest(1, WebChatChannel::KEY, new InboundMessage(from: 'profile:' . $job['profile'], fromName: null, body: $job['text'], externalId: $external), null, (int) $job['profile'])
            ?? $messaging->sentBefore(1, $external, (string) $job['text']);
        $out = ['ok' => $m !== null, 'id' => (int) ($m['id'] ?? 0), 'told' => $told - $before];
    } catch (RequestIdConflict) {
        $out = ['ok' => false, 'conflict' => true, 'told' => $told - $before];
    } catch (Throwable $e) {
        $out = ['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()];
    }
    $pdo->query('SELECT pg_advisory_unlock_shared(' . (int) $job['gate'] . ')');
    fwrite(STDOUT, json_encode($out) . "\n");
    fflush(STDOUT);
}
