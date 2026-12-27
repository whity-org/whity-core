<?php

declare(strict_types=1);

/**
 * One request that PHP stops for its memory, as the worker of public/index.php
 * serves it (WHIT-2049). It runs in its own process, because the stop ends it.
 * argv: the table, then `saved` or `halfway`.
 */

require __DIR__ . '/../../vendor/autoload.php';

[, $table, $when] = $_SERVER['argv'];
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
    $_ENV[$name] = (string) getenv($name);
}

register_shutdown_function(static fn () => \Whity\Http\FatalAnswer::send(error_get_last()));
\Whity\Http\FatalAnswer::begin(new \Whity\Sdk\Http\Request('POST', '/api/v1/things'), []);

$pdo = \Whity\Database\Database::connectForWeb()->getPdo();
$pdo->beginTransaction();
$pdo->exec("INSERT INTO {$table} VALUES ('whole')");
$pdo->commit();
if ($when === 'halfway') {
    $pdo->beginTransaction();
    $pdo->exec("INSERT INTO {$table} VALUES ('half')");
}
$all = [];
for (;;) {
    $all[] = str_repeat('x', 100_000);
}
