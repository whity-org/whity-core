<?php

declare(strict_types=1);

/**
 * One of several processes racing for the last uses of a code
 * (PromotionsRealEngineTest). Prints `used`, the reason it was refused, or the
 * error.
 *
 * argv: dsn user password schema now code orderId guest
 */

require __DIR__ . '/../../../../vendor/autoload.php';

use Tests\Integration\Catalogue\PromotionsFixture;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\PromotionRejected;

[, $dsn, $user, $password, $schema, $now, $code, $order, $guest] = $argv;
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO ' . $schema . ', public');
$promotions = PromotionsFixture::service($pdo, $now);
$customer = new Customer(guestKey: $guest);

try {
    $off = $promotions->discounts(1, new Basket('USD', [new BasketLine(1, 1000)], 0, $code, $customer));
    if ($off->code !== null) {
        throw $off->code;
    }
    $pdo->beginTransaction();
    $promotions->redeem(1, $off, 'order', (int) $order, $customer);
    // The rest of placing an order, while the others wait.
    usleep(50_000);
    $pdo->commit();
    echo 'used';
} catch (PromotionRejected $e) {
    echo $e->reason;
} catch (Throwable $e) {
    echo 'error ' . $e->getMessage();
}
