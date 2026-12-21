<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Form\AnswerSuggestions;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRepository;
use Whity\Core\i18n\LocalizedText;
use Whity\Database\Database;

/**
 * Loads the suggested answers of one form from a JSON file, on the server (WHIT-1710).
 * The questions, the form's version, drafts and submissions are not touched.
 *
 *   whity-cli forms:suggestions 12                         show what is set, as JSON
 *   whity-cli forms:suggestions 12 --file=answers.json     replace it with the file
 *   whity-cli forms:suggestions 12 --file=- < answers.json from the caller's machine
 *   whity-cli forms:suggestions 12 --clear                 remove it all
 */
final class FormsSuggestionsCommand implements NamedSubcommand, CommandHelp
{
    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return ['--file', '--check', '--clear'];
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
        $file = null;
        $check = $clear = false;
        foreach ($argv as $arg) {
            if ($formId === null && ctype_digit($arg)) {
                $formId = (int) $arg;
            } elseif (str_starts_with($arg, '--file=') && strlen($arg) > 7) {
                $file = substr($arg, 7);
            } elseif ($arg === '--check') {
                $check = true;
            } elseif ($arg === '--clear') {
                $clear = true;
            } else {
                echo "Not understood: {$arg}\n\n";
                $this->showHelp();

                return 2;
            }
        }
        if ($formId === null || ($clear && $file !== null) || ($check && $file === null)) {
            $this->showHelp();

            return 2;
        }

        $given = [];
        if ($file !== null) {
            $json = @file_get_contents($file === '-' ? 'php://stdin' : $file);
            $read = $json === false ? null : json_decode($json, true);
            if (!is_array($read) || !is_array($read['fields'] ?? null)) {
                echo "Could not read {\"fields\": {...}} from {$file}.\n";

                return 1;
            }
            $given = $read['fields'];
        }

        $pdo = $connect();
        $forms = new FormRepository($pdo);
        $fields = new FormFieldRepository($pdo);
        $tenantId = $forms->tenantOf($formId);
        if ($tenantId === null) {
            echo "No form has the id {$formId}.\n";

            return 1;
        }

        $rows = $fields->listForForm($tenantId, $formId);
        if ($file === null && !$clear) {
            $set = array_filter(array_column($rows, 'suggestions', 'field_key'));
            echo json_encode(
                ['fields' => $set === [] ? new \stdClass() : $set],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) . "\n";

            return 0;
        }

        try {
            $after = AnswerSuggestions::forForm($rows, $given);
        } catch (FormRejectedException $e) {
            echo "Nothing was changed. {$e->clientMessage}.\n";

            return 1;
        }
        $set = array_filter(array_column($after, 'suggestions', 'field_key'));
        if (!$check) {
            $fields->setSuggestions($tenantId, $formId, $set);
            (new AuditLogger($pdo, null, AuditOrigin::cli('forms:suggestions')))->record('form.suggestions_changed', [
                'tenant_id' => $tenantId,
                'target_type' => 'form',
                'target_id' => $formId,
                'metadata' => ['questions' => count($set)],
            ]);
        }

        $form = $forms->find($tenantId, $formId) ?? [];
        printf(
            "%s form %d \"%s\", workspace %d: %d questions suggested an answer, %d with quick answers, %d for the person alone.\n",
            $check ? 'Checked, not saved:' : 'Saved.',
            $formId,
            LocalizedText::resolve($form['name'] ?? []),
            $tenantId,
            count(array_filter($set, static fn (array $one): bool => isset($one['suggest']))),
            count(array_filter($set, static fn (array $one): bool => isset($one['quick']))),
            count(array_filter($set, static fn (array $one): bool => isset($one['own_answer']))),
        );
        foreach (AnswerSuggestions::warnings($after) as $warning) {
            printf(
                "Check this: suggesting %s for %s %s: %s\n",
                $warning['value'] === null ? 'an answer' : (string) json_encode($warning['value'], JSON_UNESCAPED_UNICODE),
                $warning['field_key'],
                $warning['value'] === null ? 'may leave required questions unasked' : 'leaves required questions unasked',
                implode(', ', $warning['hides']),
            );
        }

        return 0;
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli forms:suggestions <form-id> [--file=<path or ->] [--check] [--clear]\n\n";
        echo "Suggested and quick answers in the guided way to fill one form, by question key.\n";
        echo "  --file=x.json  replace them all with this file: {\"fields\": {\"<question key>\": {...}}}\n";
        echo "  --file=-       read the file from standard input\n";
        echo "  --check        with --file: say what would happen and change nothing\n";
        echo "  --clear        remove them all\n\n";
        echo "With only the form's id it prints what is set, in the same shape.\n";
    }
}
