<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Opinions somebody asked you for, in the Inbox (WHIT-1712).
 *
 * `meta.text` names the sentence so the app writes it in the reader's language;
 * the English here is what an older client shows.
 */
final class OpinionsInboxSource implements InboxSource
{
    public const KEY = 'opinions';

    public function __construct(
        private readonly RouteOpinionRepository $opinions,
        /** WHIT-1869: the form's name in the reader's language. */
        private readonly ?SubmissionNames $submissions = null,
    ) {
    }

    public function label(): string
    {
        return 'Opinions asked of you';
    }

    /** @return list<InboxItem> */
    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        $rows = $this->opinions->inbox($tenantId, $profileId, $openOnly, $limit, $offset);
        $formIds = array_column(
            array_filter($rows, static fn (array $row): bool => $row['subject_type'] === FormSubmissionRouteSubject::TYPE),
            'subject_id',
        );
        $forms = $this->submissions?->forms($tenantId, $formIds) ?? [];
        $sent = $this->submissions?->sentAt($tenantId, $formIds) ?? [];
        $about = $this->submissions?->about($tenantId, $formIds) ?? [];

        return array_map(static function (array $row) use ($forms, $sent, $about): InboxItem {
            $isForm = $row['subject_type'] === FormSubmissionRouteSubject::TYPE;
            $names = $isForm ? ($forms[$row['subject_id']] ?? []) : [];
            // What it is about, as on the review pages (WHIT-2355); never who sent it.
            $named = in_array($row['route_title'], $names, true);
            $headline = $named ? ($about[$row['subject_id']]['headline'] ?? null) : null;
            $asker = (string) ($row['asked_by'] ?? '');

            return new InboxItem(
                id: (string) $row['id'],
                title: $headline ?? $row['route_title'],
                subtitle: 'Your opinion is asked for',
                timestamp: (string) $row['requested_at'],
                status: $row['closed_at'] === null ? 'Waiting' : 'Done',
                resourceType: 'opinion',
                resourceId: (string) $row['subject_id'],
                meta: [
                    'text' => 'opinion_requested',
                    'subject_type' => $row['subject_type'],
                    'subject_id' => $row['subject_id'],
                    'due_at' => $row['due_at'],
                    'answered' => $row['answered_at'] !== null,
                    'sent_at' => $isForm ? ($sent[$row['subject_id']] ?? null) : null,
                ] + ($named ? ['names' => $names, 'headline' => $headline] : []),
                sender: $asker !== '' && $row['requested_by'] !== null
                    ? ['kind' => 'person', 'profile_id' => (int) $row['requested_by'], 'name' => $asker]
                    : null,
            );
        }, $rows);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return $this->opinions->inboxCount($tenantId, $profileId, $openOnly);
    }
}
