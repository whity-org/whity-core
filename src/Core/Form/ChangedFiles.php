<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * What happened to the files of a submission since the version a reviewer last acted
 * on (WHIT-2337): new, replaced, removed or unchanged, question by question.
 *
 * "Replaced" is only ever what the applicant said by pressing Replace
 * ({@see FormUploadRepository::tookThePlaceOf()}). It is followed back through the
 * versions in between to the file the reviewer saw under that same question. Anything
 * less clear is one file removed and one new.
 *
 * @phpstan-type Upload array{id: int, storage_key: string, content_type: string, byte_size: int, client_filename: ?string, replaces_id: ?int}
 * @phpstan-type Shown array{id: int, filename: ?string, content_type: string, byte_size: int}
 * @phpstan-type Row array{status: string, id: int, filename: ?string, content_type: string, byte_size: int, earlier: Shown|null}
 */
final class ChangedFiles
{
    public const NEW = 'new';
    public const REPLACED = 'replaced';
    public const REMOVED = 'removed';
    public const UNCHANGED = 'unchanged';

    /** @var array<int, Upload> */
    private array $byId = [];

    /** @var array<string, Upload> */
    private array $byKey = [];

    /** @param list<Upload> $uploads the submission's own files */
    public function __construct(array $uploads)
    {
        foreach ($uploads as $upload) {
            $this->byId[$upload['id']] = $upload;
            $this->byKey[$upload['storage_key']] = $upload;
        }
    }

    /**
     * The changes as a reviewer may read them. An answer that isn't files passes as it
     * is. One that is gets its files instead of storage references, which never leave
     * the server; files under a question that is no longer on the form are left out.
     *
     * @param list<string> $questions the keys of the file questions they may read
     * @param list<array{key: string, before: mixed, after: mixed}> $changes
     * @param list<array<mixed>> $versions the answers of every version, oldest first
     * @return list<array{key: string, before: mixed, after: mixed, files?: list<Row>}>
     */
    public function in(array $questions, array $changes, array $versions): array
    {
        $out = [];
        foreach ($changes as $change) {
            if (!in_array($change['key'], $questions, true)) {
                if ($this->held($change['before']) === [] && $this->held($change['after']) === []) {
                    $out[] = $change;
                }
                continue;
            }
            $ever = [];
            foreach ($versions as $answers) {
                $ever += $this->held($answers[$change['key']] ?? null);
            }
            $rows = $this->rows($this->held($change['before']), $this->held($change['after']), $ever);
            // The same files in another order.
            if (array_diff(array_column($rows, 'status'), [self::UNCHANGED]) === []) {
                continue;
            }
            $out[] = [
                'key' => $change['key'],
                'before' => $this->names($change['before']),
                'after' => $this->names($change['after']),
                'files' => $rows,
            ];
        }

        return $out;
    }

    /**
     * The files as they stand now, in their order, then the ones taken out.
     *
     * @param array<int, Upload> $before
     * @param array<int, Upload> $after
     * @param array<int, Upload> $ever every file any version held under this question
     * @return list<Row>
     */
    private function rows(array $before, array $after, array $ever): array
    {
        $gone = array_diff_key($before, $after);
        $rows = [];
        foreach ($after as $id => $file) {
            $earlier = isset($before[$id]) ? null : $this->seenBefore($file, $before, $gone, $ever);
            if ($earlier !== null) {
                unset($gone[$earlier['id']]);
            }
            $rows[] = [
                'status' => isset($before[$id]) ? self::UNCHANGED : ($earlier === null ? self::NEW : self::REPLACED),
                ...self::shown($file),
                'earlier' => $earlier === null ? null : self::shown($earlier),
            ];
        }
        foreach ($gone as $file) {
            $rows[] = ['status' => self::REMOVED, ...self::shown($file), 'earlier' => null];
        }

        return $rows;
    }

    /**
     * The file the reviewer saw that this one stands for now, if the applicant said so
     * at every step since.
     *
     * @param Upload $file
     * @param array<int, Upload> $before
     * @param array<int, Upload> $gone what they saw and is no longer there, not yet spoken for
     * @param array<int, Upload> $ever
     * @return Upload|null
     */
    private function seenBefore(array $file, array $before, array $gone, array $ever): ?array
    {
        $passed = [];
        $id = $file['replaces_id'];
        while ($id !== null && isset($ever[$id]) && !isset($passed[$id])) {
            if (isset($before[$id])) {
                return $gone[$id] ?? null;
            }
            $passed[$id] = true;
            $id = $this->byId[$id]['replaces_id'];
        }

        return null;
    }

    /** @return array<int, Upload> this submission's files that an answer names, by id */
    private function held(mixed $answer): array
    {
        $held = [];
        foreach (is_array($answer) ? $answer : [$answer] as $reference) {
            if (is_string($reference) && isset($this->byKey[$reference])) {
                $held[$this->byKey[$reference]['id']] = $this->byKey[$reference];
            }
        }

        return $held;
    }

    /** @return list<string>|null */
    private function names(mixed $answer): ?array
    {
        $names = array_values(array_map(static fn (array $file): string => $file['client_filename'] ?? '', $this->held($answer)));

        return $names === [] ? null : $names;
    }

    /**
     * @param Upload $file
     * @return Shown
     */
    private static function shown(array $file): array
    {
        return ['id' => $file['id'], 'filename' => $file['client_filename'], 'content_type' => $file['content_type'], 'byte_size' => $file['byte_size']];
    }
}
