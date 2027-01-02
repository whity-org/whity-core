<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * A `file` answer of a submission that came back, file by file (WHIT-2078).
 *
 * `{"files": [{"keep": 12}, "<reference of a new upload>"]}` says everything that
 * question holds from now on: which earlier files stay, by their id, and which new
 * ones join them. `{"file": "<reference>", "replaces": 13}` is a new one too, chosen with
 * Replace on the earlier file 13 (WHIT-2337). An empty list is the one way to say that the earlier files go.
 *
 * Nothing else removes a file. Any other shape is an answer as it always was: a
 * missing, empty or `true` one keeps what is there, and one or more references
 * replace it. So a page opened before this existed can't take a file away by silence.
 *
 * "Keep" reaches a file only through the newest answer to the same question on the
 * same submission. A file taken out stays stored with the submission: an earlier
 * version still names it.
 */
final class EarlierFiles
{
    /** Whether this answer says file by file what stays. */
    public static function isGiven(mixed $answer): bool
    {
        return is_array($answer) && array_keys($answer) === ['files']
            && is_array($answer['files']) && array_is_list($answer['files']);
    }

    /** @return list<string>|null the new uploads it names, or null when an entry is neither a file to keep nor a reference */
    public static function newReferences(mixed $answer): ?array
    {
        $new = [];
        foreach ($answer['files'] as $file) {
            $reference = self::newReference($file);
            if ($reference !== null) {
                $new[] = $reference;
            } elseif (self::keptId($file) === null) {
                return null;
            }
        }

        return $new;
    }

    /**
     * The same answer as storage references, the way the submission keeps it: null when
     * no file is left, one reference, or a list of them. False when it keeps a file
     * that this question doesn't hold, or names one of the submission's own files as new.
     *
     * @param mixed $before the question's newest answer
     * @param list<array{id: int, storage_key: string, ...}> $uploads the submission's own files
     * @return string|list<string>|false|null
     */
    public static function resolve(mixed $answer, mixed $before, array $uploads): string|array|false|null
    {
        $new = self::newReferences($answer);
        if ($new === null) {
            return false;
        }
        $held = self::held($before, $uploads);
        $own = array_column($uploads, 'storage_key');
        $references = [];
        foreach ($answer['files'] as $file) {
            $id = self::keptId($file);
            $reference = $id === null ? self::newReference($file) : ($held[$id] ?? null);
            if ($reference === null || ($id === null && in_array($reference, $own, true))) {
                return false;
            }
            $references[$reference] = true;
        }
        $references = array_map('strval', array_keys($references));

        return match (count($references)) {
            0 => null,
            1 => $references[0],
            default => $references,
        };
    }

    /**
     * Which earlier file each new one took the place of, where the person said so and it
     * is true: this question held that file until now and doesn't any more. A claim that
     * isn't is left out, and the new file is simply new.
     *
     * @param mixed $answer one that {@see resolve()} took
     * @param mixed $before the question's newest answer
     * @param list<array{id: int, storage_key: string, ...}> $uploads the submission's own files
     * @return array<string, int> storage reference of the new file => id of the earlier one
     */
    public static function replacements(mixed $answer, mixed $before, array $uploads): array
    {
        $gone = self::held($before, $uploads);
        foreach ($answer['files'] as $file) {
            unset($gone[self::keptId($file) ?? 0]);
        }
        $replaced = [];
        foreach ($answer['files'] as $file) {
            $id = is_array($file) ? ($file['replaces'] ?? 0) : 0;
            $reference = self::newReference($file);
            if ($reference !== null && isset($gone[$id]) && !isset($replaced[$reference])) {
                $replaced[$reference] = $id;
                unset($gone[$id]);
            }
        }

        return $replaced;
    }

    /**
     * The answer with only the files that are still there, for a page that reads it back.
     * Where an upload that was to take an earlier file's place is gone, that file stays.
     * When nothing is left although files were named, the earlier ones stay (`true`):
     * an upload that was cleaned up must not become a removal.
     *
     * @param \Closure(string): bool $isThere
     * @return array{files: list<mixed>}|true
     */
    public static function stillThere(mixed $answer, \Closure $isThere): array|bool
    {
        $left = [];
        foreach ($answer['files'] as $file) {
            $reference = self::newReference($file);
            if ($reference !== null && !$isThere($reference)) {
                $file = is_array($file) ? ['keep' => $file['replaces']] : null;
            }
            if ($file !== null && !in_array($file, $left, true)) {
                $left[] = $file;
            }
        }

        return $left === [] && $answer['files'] !== [] ? true : ['files' => $left];
    }

    /**
     * @param list<array{id: int, storage_key: string, ...}> $uploads
     * @return array<int, string> id => storage reference
     */
    private static function held(mixed $before, array $uploads): array
    {
        $named = array_filter(is_array($before) ? $before : [$before], 'is_string');
        $held = [];
        foreach ($uploads as $upload) {
            if (in_array($upload['storage_key'], $named, true)) {
                $held[$upload['id']] = $upload['storage_key'];
            }
        }

        return $held;
    }

    /** The upload an entry adds, whether or not it takes an earlier file's place; null when it adds none. */
    private static function newReference(mixed $file): ?string
    {
        if (is_array($file) && count($file) === 2 && is_int($file['replaces'] ?? null)) {
            $file = $file['file'] ?? null;
        }

        return is_string($file) && trim($file) !== '' ? trim($file) : null;
    }

    private static function keptId(mixed $file): ?int
    {
        return is_array($file) && array_keys($file) === ['keep'] && is_int($file['keep']) ? $file['keep'] : null;
    }
}
