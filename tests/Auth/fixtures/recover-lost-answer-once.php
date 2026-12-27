<?php

declare(strict_types=1);

/**
 * One of several processes presenting the same old refresh token at the same
 * moment (RefreshLostAnswerRealEngineTest, WHIT-1981). Prints `recovered` or
 * `taken`, or the error.
 *
 * argv: dsn user password schema oldJti racer
 */

require __DIR__ . '/../../../vendor/autoload.php';

use Whity\Auth\SessionService;

/** @var list<string> $args */
$args = $_SERVER['argv'] ?? [];
[, $dsn, $user, $password, $schema, $oldJti, $racer, $tenant] = $args;
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO ' . $schema . ', public');

try {
    $won = (new SessionService($pdo))->recoverLostAnswer(
        $oldJti,
        'race-access-' . $racer,
        'race-refresh-' . $racer,
        (int) $tenant,
        0,
    );
    echo $won ? 'recovered' : 'taken';
} catch (Throwable $e) {
    echo 'error ' . $e->getMessage();
}
