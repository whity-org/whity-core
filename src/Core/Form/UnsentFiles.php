<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * The `file` answers among answers somebody has not sent yet: a new form's draft
 * (WHIT-1684), or changes to a submission that came back (WHIT-2110).
 *
 * A file answer is a reference to an upload, so each one has to be the person's own
 * unsent upload on this form, when it is kept and again when it is read back.
 */
final class UnsentFiles
{
    public function __construct(private readonly FormUploadRepository $uploads)
    {
    }

    /**
     * The answers to these questions, and the question with a file that isn't theirs, if any.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<mixed> $data
     * @param bool $attached whether `true` is an answer: the file already on the submission stays
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    public function answers(int $tenantId, int $formId, int $profileId, array $fields, array $data, bool $attached = false): array
    {
        $kept = [];
        $fileAnswers = [];
        foreach ($fields as $field) {
            $key = (string) $field['field_key'];
            if (!array_key_exists($key, $data)) {
                continue;
            }
            if ($field['field_type'] === FieldType::FILE && !($attached && $data[$key] === true)) {
                $references = self::references($data[$key]);
                if ($references === null) {
                    return [[], $key];
                }
                if ($references === []) {
                    continue;
                }
                $fileAnswers[$key] = $references;
            }
            $kept[$key] = $data[$key];
        }
        if ($fileAnswers !== []) {
            $own = $this->uploads->ownUnclaimed($tenantId, $formId, $profileId, array_merge(...array_values($fileAnswers)));
            foreach ($fileAnswers as $key => $references) {
                foreach ($references as $reference) {
                    if (!isset($own[$reference])) {
                        return [[], $key];
                    }
                }
            }
        }

        return [$kept, null];
    }

    /**
     * Kept answers as they can be shown: a reference whose upload has gone (sent,
     * swept) is dropped, and each file still there comes with its name and size.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     * @return array{data: array<string, mixed>|\stdClass, files: array<string, array{filename: ?string, byte_size: int}>|\stdClass}
     */
    public function named(int $tenantId, int $formId, int $profileId, array $fields, array $data): array
    {
        $wanted = [];
        foreach ($fields as $field) {
            $key = (string) $field['field_key'];
            // `true` names no upload: it is the file already on the submission.
            if ($field['field_type'] === FieldType::FILE && array_key_exists($key, $data) && $data[$key] !== true) {
                $wanted[$key] = self::references($data[$key]) ?? [];
            }
        }
        $own = $wanted === [] ? [] : $this->uploads->ownUnclaimed($tenantId, $formId, $profileId, array_merge(...array_values($wanted)));

        $files = [];
        foreach ($wanted as $key => $references) {
            $kept = array_values(array_filter($references, static fn (string $ref): bool => isset($own[$ref])));
            foreach ($kept as $reference) {
                $files[$reference] = ['filename' => $own[$reference]['filename'], 'byte_size' => $own[$reference]['byte_size']];
            }
            if ($kept === []) {
                unset($data[$key]);
            } else {
                $data[$key] = is_array($data[$key]) ? $kept : $kept[0];
            }
        }

        return ['data' => $data === [] ? new \stdClass() : $data, 'files' => $files === [] ? new \stdClass() : $files];
    }

    /**
     * A `file` answer's references: one string, or a list of them. Empty means no
     * file; null means the answer isn't shaped like one.
     *
     * @return list<string>|null
     */
    private static function references(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                return null;
            }
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }
}
