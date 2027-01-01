<?php

declare(strict_types=1);

/**
 * Prints payloads the way one release's app would: with that release's own
 * RenderServiceClient, so its rule about which renderers it accepts is the one
 * under test. Used by check-across-contracts.js, which explains the whole check.
 *
 *   ... | RENDER_SHARED_SECRET=... php print-as-app.php <app's root> <render service's address>
 *
 * Reads the payloads from stdin; writes one JSON object a line: first the two
 * sides, then each payload's PDF or the reason it was refused.
 */

use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\RenderContract;
use Whity\Core\Document\Render\RenderServiceClient;

[, $root, $url] = $argv;
spl_autoload_register(static function (string $class) use ($root): void {
    $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen('Whity\\'))) . '.php';
    if (str_starts_with($class, 'Whity\\') && is_file($file)) {
        require $file;
    }
});

$say = static function (array $line): void {
    echo json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
};

// A version no renderer has: two builds of one release are always accepted, and
// that must not hide a contract that does not fit.
$client = new RenderServiceClient($url, (string) getenv('RENDER_SHARED_SECRET'), 60, 50 * 1024 * 1024, null, '0.0.1');
$readiness = $client->readiness(true);
$health = json_decode((string) file_get_contents($url . '/health'), true);
$say([
    'app' => RenderContract::CURRENT,
    'ordinary' => defined(RenderContract::class . '::ORDINARY') ? constant(RenderContract::class . '::ORDINARY') : RenderContract::CURRENT,
    'service' => $health['render_contract'] ?? null,
    'ready' => $readiness->isReady(),
    'why' => $readiness->isReady() ? null : $readiness->message . '. ' . $readiness->fix,
]);

foreach (json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as $name => ['route' => $route, 'payload' => $payload]) {
    $line = [
        'name' => $name,
        'needs' => method_exists(RenderContract::class, 'neededBy') ? RenderContract::neededBy($payload) : RenderContract::CURRENT,
    ];
    try {
        $document = match ($route) {
            '/render/flow' => $client->renderFlow($payload),
            '/render/labels' => $client->renderLabels($payload),
        };
        $line['pdf'] = base64_encode($document->bytes);
        $line['simplified'] = $document->simplified ?? false;
    } catch (DocumentRenderRejectedException $e) {
        $line['refused'] = $e->clientMessage;
        $line['reason'] = $e->reason ?? null;
    } catch (Throwable $e) {
        $line['failed'] = $e->getMessage();
    }
    $say($line);
}
