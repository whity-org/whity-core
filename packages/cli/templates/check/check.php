<?php

declare(strict_types=1);

/**
 * Written by `whity check`, which runs it inside the product's app image. It
 * loads the plugin the way that Whity release does and prints what the release
 * would refuse or leave out. No database and no web server.
 */

use Psr\Log\AbstractLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\Router;
use Whity\Core\Settings\PluginSettingsRegistry;
use Whity\Core\Settings\ProductFile;
use Whity\Core\Settings\SettingsCatalog;
use Whity\Core\Theme\ThemeLibrary;

$name = (string) $argv[1];
$folder = "/app/plugins/{$name}";
$problems = [];
$notes = [];
$finish = static function () use (&$problems, &$notes): never {
    echo "\nWHITY-CHECK " . json_encode(['problems' => array_values(array_unique($problems)), 'notes' => $notes], JSON_THROW_ON_ERROR) . "\n";
    exit(0);
};

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    try {
        token_get_all((string) file_get_contents($file->getPathname()), TOKEN_PARSE);
    } catch (ParseError $error) {
        $problems[] = 'plugin' . substr($file->getPathname(), strlen($folder)) . ':' . $error->getLine() . ' ' . $error->getMessage();
    }
}
if ($problems !== []) {
    $finish();
}

$log = (string) tempnam(sys_get_temp_dir(), 'check');
ini_set('error_log', $log);
require '/app/vendor/autoload.php';
require_once '/app/src/helpers.php';

$logger = new class extends AbstractLogger {
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (!in_array($level, ['debug', 'info', 'notice'], true)) {
            $this->lines[] = (string) $message;
        }
    }
};
$hooks = new HookManager();
\Whity\register_service(HookManager::class, $hooks);
$settings = new PluginSettingsRegistry();
$loader = new PluginLoader('/app/plugins', new Router(''), hookManager: $hooks, logger: $logger, pluginSettingsRegistry: $settings);
$loader->load();

$plugin = null;
foreach ($loader->getPlugins() as $loaded) {
    if ($loaded->getName() === $name || str_ends_with($loaded::class, "\\{$name}Plugin")) {
        $plugin = $loaded;
    }
}
foreach ($loader->getPluginStatuses() as $status) {
    if ($status['last_error'] !== null) {
        $problems[] = "{$status['name']} did not start: {$status['last_error']['message']}";
    }
}
foreach ($loader->getDroppedFrontendFeatures() as $dropped) {
    $problems[] = "Menu entry {$dropped['featureId']} is left out: {$dropped['reason']}";
}
if ($plugin === null && $problems === []) {
    $problems[] = "{$name}Plugin was not found or did not load.";
}
foreach ($plugin?->getMigrations() ?? [] as $migration) {
    if (!is_string($migration) || !class_exists($migration)) {
        $problems[] = 'getMigrations() names a class that does not exist: ' . (is_string($migration) ? $migration : get_debug_type($migration));
    }
}

$product = json_decode((string) file_get_contents('/app/product.json'), true, flags: JSON_THROW_ON_ERROR);
if (!class_exists(ProductFile::class)) {
    $notes[] = 'This release ignores product.json: Whity\'s own name, theme, home page and menu show. It needs the release after v0.2.40.';
} else {
    $catalog = new SettingsCatalog($settings);
    foreach (array_keys($product['settings'] ?? []) as $key) {
        if (!$catalog->isKnown((string) $key)) {
            $problems[] = "product.json sets {$key}, which is not a setting of this release or the plugin.";
        }
    }
    // Reading every default writes a [product] line for each value refused.
    $catalog->defaults();

    $features = array_column($loader->getFrontendFeatures(), 'id');
    if (preg_match('#^/admin/x/([^/?]+)#', (string) ($product['home'] ?? ''), $home) === 1 && !in_array($home[1], $features, true)) {
        $problems[] = "product.json opens {$product['home']}, but the plugin has no menu entry {$home[1]}.";
    }
    $themes = [...array_keys(ThemeLibrary::builtIn()), ...array_map(static fn (array $entry): string => (string) $entry['theme']['id'], $loader->getPluginThemes())];
    if (($product['theme'] ?? '') !== '' && !in_array($product['theme'], $themes, true)) {
        $problems[] = "product.json uses the theme {$product['theme']}, which the plugin does not ship.";
    }
    if (($product['skin'] ?? '') !== '') {
        if (!method_exists($loader, 'getPluginSkins')) {
            $notes[] = 'This release has no skins yet, so product.json\'s skin is ignored.';
        } else {
            $skins = array_map(static fn (string $folder): string => (string) (json_decode((string) file_get_contents($folder . '/skin.json'), true)['id'] ?? ''), $loader->getPluginSkins());
            if (!in_array($product['skin'], $skins, true)) {
                $problems[] = "product.json uses the skin {$product['skin']}, which the plugin does not ship.";
            }
            // What a skin names and this release doesn't have is left out without a word, so say it here.
            $schema = json_decode((string) file_get_contents('/app/sdk/resources/skin.schema.json'), true);
            $menu = [...($schema['$defs']['menuId']['anyOf'][1]['enum'] ?? []), ...array_map(static fn (string $id): string => "plugin-{$id}", $features)];
            foreach ($loader->getPluginSkins() as $skinFolder) {
                $skin = json_decode((string) file_get_contents($skinFolder . '/skin.json'), true);
                foreach ($skin['shell']['menus'] ?? [] as $entries) {
                    foreach (array_diff(array_column($entries['items'], 'id'), $menu) as $id) {
                        $notes[] = "The skin {$skin['id']} puts {$id} in the menu, and there is no such entry.";
                    }
                }
                foreach (array_keys($skin['words']['strings'] ?? []) as $key) {
                    [$domain, $text] = explode(':', (string) $key, 2);
                    $file = "/app/database/i18n/{$domain}.json";
                    if (is_file($file) && !isset(json_decode((string) file_get_contents($file), true)['keys'][$text])) {
                        $notes[] = "The skin {$skin['id']} changes the text {$key}, which this release does not have.";
                    }
                }
            }
        }
    }
}

// Lines about other things, such as the database this check runs without, are not the product's.
foreach ([...$logger->lines, ...(file($log, FILE_IGNORE_NEW_LINES) ?: [])] as $line) {
    $line = (string) preg_replace('/^\[[^\]]*\d\d:\d\d:\d\d[^\]]*\] /', '', $line);
    if (str_contains($line, $name) || str_starts_with($line, '[product]')) {
        $problems[] = $line;
    }
}
$finish();
