<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * One activity on a deal or a contact (SDK 1.180, WHIT-1455, register
 * CR.22-CR.23): a note, a call, an email, a meeting or a task. `planned` is
 * true while it has a due time and isn't done; `occurredAt` is when it
 * happened. Times are UTC, `YYYY-MM-DD HH:MM:SS`.
 */
final class Activity
{
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly ?int $dealId,
        public readonly ?int $contactId,
        public readonly string $subject,
        public readonly string $body,
        public readonly string $outcome,
        public readonly bool $planned,
        public readonly ?string $occurredAt,
        public readonly ?string $dueAt,
        public readonly ?int $assigneeProfileId,
        public readonly ?int $createdByProfileId,
        public readonly bool $deleted,
    ) {
    }

    /** @param array<string, mixed> $data the API's `CrmActivity` */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key] : null;
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

        return new self(
            id: $int('id') ?? 0,
            kind: $text('kind') ?? 'note',
            dealId: $int('deal_id'),
            contactId: $int('contact_id'),
            subject: $text('subject') ?? '',
            body: $text('body') ?? '',
            outcome: $text('outcome') ?? '',
            planned: ($data['planned'] ?? false) === true,
            occurredAt: $text('occurred_at'),
            dueAt: $text('due_at'),
            assigneeProfileId: $int('assignee_profile_id'),
            createdByProfileId: $int('created_by_profile_id'),
            deleted: ($data['deleted_at'] ?? null) !== null,
        );
    }
}
