<?php

declare(strict_types=1);

namespace Whity\Core\Taskaat;

/**
 * Reads the text Taskaat's `get_task_activity` answers with.
 *
 * Only for a Taskaat that does not know `format: json` yet (WHIT-1701). It writes a task's activity
 * for a model, not as JSON:
 *
 *     # Agent sessions — Count the shelves
 *
 *     ▸ Session by Amro Saleh · active · opened 2026-12-20T09:15:02.123+00:00
 *       [progress] Counted twice.
 *       [question] Which shelf first?
 *
 * Sessions come newest first and the entries in each oldest first. An entry's text may run on
 * over several lines. A task with nothing logged answers `No agent sessions on "…" yet.`
 *
 * The text gives an author per session (not per entry) and the time a session opened, not the
 * time of each entry, so an entry carries its session's author and `session_opened_at`, and
 * `created_at` stays null.
 */
final class TaskActivityText
{
    private const SESSION = '/^▸ Session(?: by (.+?))? · ([a-z_]+) · opened (\S+)\s*$/u';
    private const ENTRY = '/^  \[([a-z_]+)\] ?(.*)$/su';

    /**
     * The activity in Taskaat's text, or null when the text is not an activity answer.
     *
     * @return array{
     *     sessions: list<array{actor: string|null, state: string, opened_at: string, activity: list<array{type: string, body: string}>}>,
     *     activity: list<array{id: string, type: string, body: string, actor: string|null, created_at: null, session_opened_at: string, session_state: string}>
     * }|null
     */
    public static function parse(string $text): ?array
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (preg_match('/^No agent sessions on .* yet\.$/su', $text) === 1) {
            return ['sessions' => [], 'activity' => []];
        }
        $lines = explode("\n", $text);
        if (preg_match('/^# Agent sessions\b/u', $lines[0]) !== 1) {
            return null;
        }

        // First the raw shape: a header per session and the lines of each entry.
        /** @var list<array{actor: string|null, state: string, opened_at: string, entries: list<array{type: string, lines: list<string>}>}> $raw */
        $raw = [];
        foreach (array_slice($lines, 1) as $line) {
            if (preg_match(self::SESSION, $line, $m) === 1) {
                $raw[] = ['actor' => $m[1] !== '' ? $m[1] : null, 'state' => $m[2], 'opened_at' => $m[3], 'entries' => []];
                continue;
            }
            $s = array_key_last($raw);
            if ($s === null) {
                continue; // the blank line under the heading
            }
            if (preg_match(self::ENTRY, $line, $m) === 1) {
                $raw[$s]['entries'][] = ['type' => $m[1], 'lines' => [$m[2]]];
                continue;
            }
            $e = array_key_last($raw[$s]['entries']);
            if ($e !== null) {
                // An entry written over several lines: the rest comes unindented.
                $raw[$s]['entries'][$e]['lines'][] = $line;
            }
        }

        $sessions = [];
        $activity = [];
        foreach ($raw as $i => $session) {
            $entries = [];
            foreach ($session['entries'] as $entry) {
                $body = rtrim(implode("\n", $entry['lines']));
                if ($body !== '') {
                    $entries[] = ['type' => $entry['type'], 'body' => $body];
                }
            }
            $sessions[] = ['actor' => $session['actor'], 'state' => $session['state'], 'opened_at' => $session['opened_at'], 'activity' => $entries];
            // Newest first, as the route promises: sessions already are, their entries are not.
            foreach (array_reverse($entries, true) as $j => $entry) {
                $activity[] = [
                    'id' => 's' . $i . '-' . $j,
                    'type' => $entry['type'],
                    'body' => $entry['body'],
                    'actor' => $session['actor'],
                    'created_at' => null,
                    'session_opened_at' => $session['opened_at'],
                    'session_state' => $session['state'],
                ];
            }
        }

        return ['sessions' => $sessions, 'activity' => $activity];
    }

    /** Whether Taskaat's text says the task does not exist. */
    public static function isMissingTask(string $text): bool
    {
        return preg_match('/^\s*Task not found\.?\s*$/u', $text) === 1;
    }
}
