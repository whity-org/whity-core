<?php

declare(strict_types=1);

/**
 * The second press of Continue, for AppSignInAtOncePostgresTest, on its own
 * connection. What to answer comes on stdin; the status goes to stdout.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Whity\Api\AppSignInHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\NativeSignInCodes;
use Whity\Core\Request;

/** @var array{dsn: string, user: string, password: string, schema: string, secret: string, cookie: string, body: string} $job */
$job = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$pdo = new PDO($job['dsn'], $job['user'], $job['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO "' . $job['schema'] . '", public');
$pdo->exec("SET application_name = 'second-press'");

$_COOKIE['app_sign_in_token'] = $job['cookie'];
$page = new AppSignInHandler($pdo, new JwtParser($job['secret']), new NativeSignInCodes($pdo), 'https://app.example.test', static fn (int $profileId): string => 'en');
echo $page->answer(new Request('POST', AppSignInHandler::PAGE, [], $job['body']))->getStatusCode();
