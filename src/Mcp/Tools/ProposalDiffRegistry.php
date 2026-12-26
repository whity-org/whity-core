<?php

declare(strict_types=1);

namespace Whity\Mcp\Tools;

use Whity\Core\Agent\ProposalList;
use Whity\Core\Container\HostWiredService;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * What an agent's proposal would change, by tool (WHIT-833; register 7.5a; MCP-
 * TOOL-SURFACE §5.11, proposals item 3).
 *
 * A tool can register a preview: a read-only dry run that returns what the
 * call would change. When an agent's call becomes a proposal, its preview is
 * stored as the proposal's `diff`, and the approvals card shows it, so the
 * person sees the effect before approving. A tool without one stores only its
 * arguments.
 *
 * A plugin's authored tool declares its own `preview` (SDK 1.78, WHIT-991). The
 * host runs it through {@see ReadOnlyRun}, so nothing it writes survives, and
 * keeps only the rows the approvals card shows: `label`, `before` and `after`,
 * as short text, and the mark `peopleOnly` (SDK 1.249): a row the agent never
 * gets back. A plugin's preview only informs the person: it can't approve,
 * decline or change the proposal.
 *
 * A preview never blocks the agent from asking. One that returns nothing leaves
 * the proposal without a diff. One that FAILED is kept on the proposal as failed
 * ({@see self::preview()}): the person can't approve what nobody could show them.
 *
 * A plugin's preview and version run as the app's own call would (WHIT-1849):
 * `get_proposal` hands the rows to the app, so core's services tell them only
 * what the app may read, also when the person has the preview made again. One
 * rule at every reading also keeps a version the same when nothing changed.
 *
 * Registered while the worker boots and read-only after that: worker-safe.
 */
final class ProposalDiffRegistry implements HostWiredService
{
    /** Rows kept from a plugin's preview, and the length of each text in them. */
    public const MAX_ROWS = 50;
    public const MAX_TEXT = 500;

    private const FAILED = ['diff' => null, 'failed' => true];

    /** @var array<string, callable(array<string, mixed>, int, ?McpToolContext): ?array<array-key, mixed>> */
    private array $previews = [];

    private ?AuthoredToolRegistry $authored = null;

    private ?ReadOnlyRun $readOnly = null;

    /**
     * @param callable(array<string, mixed> $arguments, int $tenantId, ?McpToolContext $context): ?array<array-key, mixed> $preview
     */
    public function register(string $tool, callable $preview): void
    {
        $this->previews[$tool] = $preview;
    }

    /**
     * Use the `preview` plugins declare on their authored tools, run read-only
     * (WHIT-991). Without this, plugin previews are never run.
     */
    public function useAuthoredTools(AuthoredToolRegistry $authored, ReadOnlyRun $readOnly): void
    {
        $this->authored = $authored;
        $this->readOnly = $readOnly;
    }

    /**
     * The tool's preview of a call, or null when it has none or it failed.
     *
     * @param array<string, mixed> $arguments
     * @return array<array-key, mixed>|null
     */
    public function diffFor(string $tool, array $arguments, int $tenantId, ?McpToolContext $context = null, ?object $caller = null): ?array
    {
        return $this->preview($tool, $arguments, $tenantId, $context, $caller)['diff'];
    }

    /**
     * The same, saying apart "nothing to show" and "it could not be shown": the
     * preview threw, ran out of time, or answered something that is no preview.
     *
     * @param array<string, mixed> $arguments
     * @param object|null          $caller    the app that asks, for {@see McpCallerScope}; a plugin's preview needs it
     * @return array{diff: array<array-key, mixed>|null, failed: bool}
     */
    public function preview(string $tool, array $arguments, int $tenantId, ?McpToolContext $context = null, ?object $caller = null): array
    {
        $preview = $this->previews[$tool] ?? null;
        if ($preview !== null) {
            try {
                $diff = $preview($arguments, $tenantId, $context);
            } catch (\Throwable $e) {
                error_log("[mcp] proposal preview for {$tool} failed (tenant {$tenantId}): " . $e->getMessage());
                return self::FAILED;
            }
            return ['diff' => is_array($diff) ? $diff : null, 'failed' => false];
        }

        return $this->pluginPreview($tool, $arguments, $tenantId, $context, $caller);
    }

    /**
     * The version of what a call acts on, as its plugin's `version` gives it
     * (SDK 1.249), or null when the tool names none for it. Run read-only.
     *
     * @param array<string, mixed> $arguments
     * @throws \RuntimeException when the tool names versions and this one can't be read
     */
    public function versionFor(string $tool, array $arguments, int $tenantId, ?McpToolContext $context, ?object $caller): ?string
    {
        $declared = $this->authored?->get($tool);
        $version  = $declared['version'] ?? null;
        if ($declared === null || !is_callable($version)) {
            return null;
        }
        if ($this->readOnly === null || $caller === null || $context === null || $context->tenantId !== $tenantId) {
            throw new \RuntimeException('no read-only run for a version');
        }
        try {
            $value = ($this->readOnly)(static fn (): mixed => McpCallerScope::runAs($caller, static fn (): mixed => $version($arguments, $context)));
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure("[mcp] plugin '{$declared['plugin']}' version for {$tool} (tenant {$tenantId})", $e);
            throw new \RuntimeException('the version could not be read');
        }
        if ($value !== null && !is_string($value) && !is_int($value)) {
            throw new \RuntimeException('the version is not text or a whole number');
        }

        // Hashed, so any length fits and a stored version says nothing by itself.
        return $value === null ? null : hash('sha256', (string) $value);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{diff: list<array{label: string, before?: string, after: string, peopleOnly?: true}>|null, failed: bool}
     */
    private function pluginPreview(string $tool, array $arguments, int $tenantId, ?McpToolContext $context, ?object $caller): array
    {
        $declared = $this->authored?->get($tool);
        $preview  = $declared['preview'] ?? null;
        if ($declared === null || !is_callable($preview) || $this->readOnly === null) {
            return ['diff' => null, 'failed' => false];
        }
        if ($caller === null || $context === null || $context->tenantId !== $tenantId) {
            return self::FAILED;
        }
        try {
            $diff = ($this->readOnly)(static fn (): mixed => McpCallerScope::runAs($caller, static fn (): mixed => $preview($arguments, $context)));
        } catch (\Throwable $e) {
            error_log("[mcp] plugin '{$declared['plugin']}' preview for {$tool} failed (tenant {$tenantId}): " . $e->getMessage());
            return self::FAILED;
        }
        $rows = self::rows($diff);

        // Rows that can't be read are no preview either; none at all is an answer.
        return ['diff' => $rows, 'failed' => $rows === null && $diff !== null && $diff !== []];
    }

    /**
     * Only what the approvals card shows: a list of rows with a `label`, an
     * optional `before` and an `after`, each as short text. What is left out is
     * counted where it was, `… (+400)`, so nobody approves a part of something
     * as if it were all of it (WHIT-2015).
     *
     * @return list<array{label: string, before?: string, after: string, peopleOnly?: true}>|null
     */
    public static function rows(mixed $diff): ?array
    {
        if (!is_array($diff) || !array_is_list($diff)) {
            return null;
        }
        $rows = [];
        foreach (array_slice($diff, 0, self::MAX_ROWS) as $row) {
            if (!is_array($row) || !is_string($row['label'] ?? null) || trim($row['label']) === '' || !array_key_exists('after', $row)) {
                continue;
            }
            $kept = ['label' => self::text($row['label'])];
            if (array_key_exists('before', $row) && $row['before'] !== null) {
                $kept['before'] = self::text($row['before']);
            }
            $kept['after'] = self::text($row['after']);
            // SDK 1.249: anything but a plain false keeps it from the agent.
            if (ProposalList::isForPeopleOnly($row)) {
                $kept['peopleOnly'] = true;
            }
            $rows[] = $kept;
        }

        if ($rows !== [] && count($diff) > count($rows)) {
            $rows[] = ['label' => '…', 'after' => '(+' . (count($diff) - count($rows)) . ')'];
        }

        return $rows === [] ? null : $rows;
    }

    private static function text(mixed $value): string
    {
        $text = match (true) {
            is_string($value)            => $value,
            is_bool($value)              => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            $value === null              => '',
            default                      => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };

        $length = mb_strlen($text);
        if ($length <= self::MAX_TEXT) {
            return $text;
        }
        $short = LocalizedText::shorten($text, self::MAX_TEXT - 40);
        $cut   = json_decode($short, true);
        if (is_array($cut)) {
            // One text in several languages: each says how much of it is missing.
            foreach (LocalizedText::decode($text) as $language => $whole) {
                $left = mb_strlen($whole) - mb_strlen((string) ($cut[$language] ?? ''));
                if ($left > 0) {
                    $cut[$language] = ($cut[$language] ?? '') . "… (+{$left})";
                }
            }

            return LocalizedText::encode($cut);
        }

        return $short . '… (+' . ($length - mb_strlen($short)) . ')';
    }
}
