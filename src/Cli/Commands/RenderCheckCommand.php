<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use Throwable;
use Whity\Core\Document\Render\RenderContract;
use Whity\Core\Document\Render\RenderReadiness;
use Whity\Core\Document\Render\RenderServiceClient;
use Whity\Core\Document\Render\RenderServiceClientInterface;

/**
 * `php bin/whity-cli render:check [--url=<address>] [--print]` (WHIT-1001, WHIT-1720)
 *
 * Can this deployment print documents? Asks the render service the same
 * questions the print paths ask ({@see RenderServiceClient::readiness()}) and
 * prints the answer with the exact fix. Run it inside the app container, where
 * RENDER_SERVICE_URL resolves the way it does for the app:
 *
 *   docker compose exec -u www-data frankenphp php bin/whity-cli render:check
 *
 * --url=<address>  Ask about THAT renderer instead of RENDER_SERVICE_URL, with
 *                  this app's own secret: would this app accept it? Changes
 *                  nothing. Run it in every app that shares a renderer BEFORE
 *                  moving them to a new one.
 * --print          Also print one small real PDF there, in English and Arabic.
 *
 * It does not read `documents.render_enabled`: that is the operator's own
 * switch, shown on the admin screen, and this command needs no database.
 *
 * Exit codes, for a deploy script: 0 this app can print there, 1 it can't (the
 * output says why and what to change), 2 the command was not understood.
 */
final class RenderCheckCommand implements CliCommand
{
    /** @var \Closure(string|null): RenderServiceClientInterface */
    private readonly \Closure $client;

    /**
     * @param (\Closure(string|null): RenderServiceClientInterface)|null $client
     *        The client for an address, or for the app's own when null. Tests replace it.
     */
    public function __construct(?\Closure $client = null)
    {
        $env = static fn (string $key, string $default): string
            => (string) ($_ENV[$key] ?? (getenv($key) !== false ? getenv($key) : $default));

        $this->client = $client ?? static fn (?string $url): RenderServiceClientInterface => new RenderServiceClient(
            $url ?? $env('RENDER_SERVICE_URL', 'http://render:8130'),
            $env('RENDER_SHARED_SECRET', ''),
        );
    }

    /**
     * @param array<int, string> $argv Remaining CLI arguments.
     */
    public function execute(array $argv): int
    {
        $url = null;
        $print = false;
        foreach ($argv as $arg) {
            if ($arg === '--print') {
                $print = true;
            } elseif (preg_match('#^--url=(https?://[^\s/@]+/?)$#D', $arg, $m) === 1) {
                $url = $m[1];
            } else {
                // Never carry on without an option: a deploy script that asked
                // about the new renderer must not be told about the old one.
                echo 'Not understood: ' . $arg . "\n"
                    . "Usage: render:check [--url=http://<host>:<port>] [--print]\n";

                return 2;
            }
        }

        $client = ($this->client)($url);
        $readiness = $client->readiness(true);

        if ($url !== null) {
            echo 'Renderer asked:   ' . $url . "\n";
        }
        echo 'App version:      ' . $readiness->appVersion . ' (render contract ' . RenderContract::CURRENT . ")\n";
        echo 'Renderer version: ' . ($readiness->renderVersion ?? 'unknown') . "\n";

        if (!$readiness->isReady()) {
            return self::no($readiness->message . ' (' . self::label($readiness->state) . ')', $readiness->fix);
        }
        if ($print && ($problem = self::printOne($client)) !== null) {
            return self::no(
                'The document renderer accepted this app but did not print: ' . $problem,
                'Read the render service\'s log. Until it prints, keep using the renderer that does.',
            );
        }

        echo "\n\033[0;32m✓ The document renderer is connected, prints for this app's version, and accepts the shared secret.\033[0m\n";
        if ($print) {
            echo "  A test page in English and Arabic was printed.\n";
        }
        echo "  Printing follows the documents.render_enabled switch (on unless an administrator turned it off).\n";

        return 0;
    }

    /** One small page through the client a document uses; null when it came out right. */
    private static function printOne(RenderServiceClientInterface $client): ?string
    {
        try {
            $document = $client->renderFlow([
                'title' => 'Print test',
                'page' => ['preset' => 'a4'],
                'content' => [
                    ['type' => 'heading', 'level' => 1, 'text' => 'Print test'],
                    ['type' => 'paragraph', 'text' => 'اختبار الطباعة'],
                ],
            ]);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return $document->pageCount === 1 ? null : 'the test page came out as ' . $document->pageCount . ' pages';
    }

    private static function no(string $message, string $fix): int
    {
        echo "\n\033[1;31m✗ " . $message . "\033[0m\n";
        echo '  Fix: ' . $fix . "\n";

        return 1;
    }

    private static function label(string $state): string
    {
        return match ($state) {
            RenderReadiness::NOT_CONFIGURED => 'RENDER_SERVICE_URL is empty',
            RenderReadiness::SECRET_MISSING => 'RENDER_SHARED_SECRET is missing or too short on the app',
            RenderReadiness::UNREACHABLE => 'nothing answered',
            RenderReadiness::SECRET_MISMATCH => 'shared secret refused',
            RenderReadiness::VERSION_MISMATCH => 'version mismatch',
            default => $state,
        };
    }
}
