<?php

declare(strict_types=1);

namespace Tests\Ops;

use PHPUnit\Framework\TestCase;

/**
 * A value somebody types or names (a run's inputs, a branch or tag, a pull
 * request's or an issue's text) reaches a workflow's shell through `env`, so
 * the shell reads it as a value and never as part of the script (WHIT-1966).
 * `images.yml` is only called by other workflows, with tags they made.
 */
final class WorkflowTypedValuesTest extends TestCase
{
    private const TYPED = '/\$\{\{[^}]*(?:\binputs\.|github\.(?:head_ref|ref_name|event\.(?:inputs|issue|comment|review|head_commit|pull_request\.(?:title|body|head\.(?:ref|label)))))/';

    public function testNoWorkflowPutsATypedValueIntoAScript(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') ?: [];
        self::assertNotEmpty($files, 'no workflow files found; the test is looking in the wrong place');

        $scripts = 0;
        $found = [];
        foreach ($files as $file) {
            $text = (string) file_get_contents($file);
            if (preg_match('/^  (?:workflow_dispatch|pull_request|pull_request_target|issues|issue_comment|push):/m', $text) !== 1) {
                continue;
            }
            foreach (self::scriptLines($text) as $number => $line) {
                $scripts++;
                if (preg_match(self::TYPED, $line) === 1) {
                    $found[] = basename($file) . ':' . $number . ' ' . trim($line);
                }
            }
        }

        self::assertGreaterThan(500, $scripts, 'no scripts found; the pattern stopped matching');
        self::assertSame([], $found, "Pass these through env:\n" . implode("\n", $found));
    }

    public function testTheCheckSeesATypedValueInBothKindsOfRun(): void
    {
        $lines = self::scriptLines("  - run: echo \${{ inputs.a }}\n    env:\n      A: \${{ inputs.b }}\n  - run: |\n      echo\n\n      echo \${{ github.ref_name }}\n    if: \${{ inputs.c }}\n");

        self::assertSame([1, 7], array_keys(array_filter($lines, static fn (string $l): bool => preg_match(self::TYPED, $l) === 1)));
    }

    /** @return array<int, string> line number => line, for what a `run:` hands to the shell */
    private static function scriptLines(string $yaml): array
    {
        $out = [];
        $block = null;
        foreach (explode("\n", $yaml) as $i => $line) {
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            if ($block !== null && (trim($line) === '' || $indent > $block)) {
                $out[$i + 1] = $line;
                continue;
            }
            $block = null;
            if (preg_match('/^(\s*(?:-\s+)?)run:\s*(.*)$/', rtrim($line), $m) === 1) {
                if (preg_match('/^[|>]/', $m[2]) === 1) {
                    $block = strlen($m[1]);
                } else {
                    $out[$i + 1] = $line;
                }
            }
        }

        return $out;
    }
}
