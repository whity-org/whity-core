<?php

declare(strict_types=1);

namespace Whity\Core\Settings;

use Psr\Log\LoggerInterface;
use Whity\Sdk\Contribute\PluginSettingsGuardInterface;
use Whity\Sdk\PluginNamespace;
use Whity\Sdk\Settings\SettingAnswer;
use Whity\Sdk\Settings\SettingChange;

/**
 * Asks a plugin before one of its own settings changes (WHIT-2114).
 *
 * Only the plugin that declared a key is asked about it: a guard is kept under
 * its plugin's name and found by the key's source, so no plugin can answer for
 * another's settings. Core keys are never asked. A guard that throws or answers
 * slower than the limit counts as no answer, which stops the change.
 */
final class SettingsGuards
{
    public const LIMIT_SECONDS = 2.0;

    /** @var array<string, PluginSettingsGuardInterface> by plugin slug */
    private array $guards = [];

    /** @var \Closure(): float */
    private \Closure $clock;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        ?\Closure $clock = null,
        private readonly float $limitSeconds = self::LIMIT_SECONDS,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    private ?\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $workspaceGate = null;

    /** Plugins switched off for a workspace are not asked about its changes. */
    public function setWorkspaceGate(\Whity\Core\Plugin\Workspace\PluginWorkspaceGate $gate): void
    {
        $this->workspaceGate = $gate;
    }

    public function add(string $pluginName, PluginSettingsGuardInterface $guard): void
    {
        $this->guards[PluginNamespace::slug($pluginName)] = $guard;
    }

    /**
     * Ask each key's own plugin about the changes.
     *
     * The guard runs before anything is written, outside any transaction. PHP
     * cannot stop it while it runs, so its time is measured once it returns:
     * a slow answer is counted as no answer only afterwards.
     *
     * @param array<string, array{0: ?string, 1: ?string, 2?: ?string}> $changes full key => [before in effect, value asked for (null: cleared), in effect after], keys whose value in effect changes only
     * @return array{refused: array<string, string>, warnings: array<string, string>, unanswered: array<string, string>} messages by key, in $language
     */
    public function ask(SettingsCatalog $catalog, ?int $tenantId, array $changes, ?int $actorProfileId, string $language): array
    {
        $out = ['refused' => [], 'warnings' => [], 'unanswered' => []];
        foreach ($changes as $key => $change) {
            [$before, $after] = $change;
            $inEffect = $change[2] ?? $after;
            $source = $catalog->sourceOf($key);
            if ($source === null || $source === SettingsCatalog::CORE_SOURCE) {
                continue;
            }
            $guard = $this->guards[PluginNamespace::slug($source)] ?? null;
            if ($guard === null) {
                continue;
            }
            if ($tenantId !== null && $this->workspaceGate?->isPluginOffForWorkspace($source, $tenantId) === true) {
                continue;
            }
            $separator = strpos($key, PluginSettingsRegistry::NAMESPACE_SEPARATOR);
            $bare = $separator === false ? $key : substr($key, $separator + 1);
            $label = $this->label($catalog, $key, $bare, $language);
            $started = ($this->clock)();
            try {
                $answer = $guard->settingChanging(new SettingChange($tenantId, $bare, $before, $after, $actorProfileId, $inEffect));
            } catch (\Throwable $e) {
                $this->logger?->warning('[settings] the plugin that declared ' . $key . ' could not check a change: ' . $e->getMessage());
                $out['unanswered'][$key] = self::unanswered($label, $language);
                continue;
            }
            if (($this->clock)() - $started > $this->limitSeconds) {
                $this->logger?->warning('[settings] the plugin that declared ' . $key . ' took longer than ' . $this->limitSeconds . ' s to check a change.');
                $out['unanswered'][$key] = self::unanswered($label, $language);
                continue;
            }
            if ($answer->kind === SettingAnswer::REFUSE) {
                $out['refused'][$key] = $answer->message($language);
            } elseif ($answer->kind === SettingAnswer::WARN) {
                $out['warnings'][$key] = $answer->message($language);
            }
        }

        return $out;
    }

    private function label(SettingsCatalog $catalog, string $key, string $bare, string $language): string
    {
        $labels = $catalog->pluginDefinition($key)?->labels() ?? [];
        $short = strtolower(substr($language, 0, 2));

        return $labels[$language] ?? $labels[$short] ?? $labels['en'] ?? $bare;
    }

    private static function unanswered(string $label, string $language): string
    {
        return str_starts_with(strtolower($language), 'ar')
            ? 'تعذّر التحقق من تغيير «' . $label . '» الآن، فلم يُحفظ. حاولوا لاحقاً.'
            : 'The change to "' . $label . '" could not be checked right now, so it was not saved. Try again later.';
    }
}
