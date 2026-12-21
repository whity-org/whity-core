<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\GuidedResults;
use Whity\Core\Form\GuidedRuns;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\Database;

/**
 * Turns the guided way on, off or into a test for one form, from the server
 * (WHIT-1707). Without `--mode` or `--share` it only shows where the form stands.
 *
 *   whity-cli forms:guided 12
 *   whity-cli forms:guided 12 --mode=test --share=50
 */
final class FormsGuidedCommand implements NamedSubcommand, CommandHelp
{
    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return ['--mode', '--share'];
    }

    /** @param list<string> $argv */
    public function execute(array $argv, string $commandName): int
    {
        return $this->run($argv, static fn (): PDO => Database::connect()->getPdo());
    }

    /**
     * @param list<string>    $argv
     * @param \Closure(): PDO $connect So bad arguments are refused before a connection is made.
     */
    public function run(array $argv, \Closure $connect): int
    {
        $formId = null;
        $changes = [];
        foreach ($argv as $arg) {
            if ($formId === null && ctype_digit($arg)) {
                $formId = (int) $arg;
            } elseif (preg_match('/^--mode=(off|offered|test|workspace)$/', $arg, $m) === 1) {
                $changes['guided_fill'] = $m[1] === 'workspace' ? null : $m[1];
            } elseif (preg_match('/^--share=([1-9][0-9]?)$/', $arg, $m) === 1) {
                $changes['guided_share'] = (int) $m[1];
            } else {
                echo "Not understood: {$arg}\n\n";
                $this->showHelp();

                return 2;
            }
        }
        if ($formId === null) {
            $this->showHelp();

            return 2;
        }

        $pdo = $connect();
        $forms = new FormRepository($pdo);
        $tenantId = $forms->tenantOf($formId);
        if ($tenantId === null) {
            echo "No form has the id {$formId}.\n";

            return 1;
        }

        if ($changes !== []) {
            $forms->update($tenantId, $formId, $changes);
            (new AuditLogger($pdo, null, AuditOrigin::cli('forms:guided')))->record('form.guided_changed', [
                'tenant_id' => $tenantId,
                'target_type' => 'form',
                'target_id' => $formId,
                'metadata' => $changes,
            ]);
            echo "Saved.\n";
        }

        $form = $forms->find($tenantId, $formId) ?? [];
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $mode = GuidedMode::modeFor($settings, $form);
        $results = GuidedResults::of(
            (new GuidedRuns($pdo))->listForForm($tenantId, $formId),
            FormRenderer::sectionsOf((new FormFieldRepository($pdo))->listForForm($tenantId, $formId)),
            time(),
        );
        printf("Form %d \"%s\" (%s), workspace %d\n", $formId, LocalizedText::resolve($form['name']), (string) $form['status'], $tenantId);
        printf("Guided way: %s%s\n", $mode, $form['guided_fill'] === null ? ' (follows the workspace)' : '');
        if ($mode === GuidedMode::TEST) {
            printf("Start in the guided way: %d%% of people\n", $form['guided_share']);
        }
        foreach ([GuidedRuns::NORMAL, GuidedRuns::GUIDED] as $version) {
            printf("Given the %s form: %d started, %d finished\n", $version, $results[$version]['started'], $results[$version]['finished']);
            $suggestions = $results[$version]['suggestions'];
            if ($suggestions !== null) {
                printf("  Suggested answers in each: %s kept, %s changed\n", $suggestions['kept_each'], $suggestions['changed_each']);
            }
        }

        return 0;
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli forms:guided <form-id> [--mode=off|offered|test|workspace] [--share=1-99]\n\n";
        echo "The guided way (beta) to fill one form: one question at a time.\n";
        echo "  --mode=off        nobody sees it\n";
        echo "  --mode=offered    everyone starts in the normal form and may switch\n";
        echo "  --mode=test       a share of people start in it, and both versions are timed\n";
        echo "  --mode=workspace  follow the workspace's own setting (the default)\n";
        echo "  --share=50        in a test, how many of every 100 people start in it\n\n";
        echo "With only the form's id it shows the current setting and changes nothing.\n";
    }
}
