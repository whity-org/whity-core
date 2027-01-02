<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use Closure;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Identity\PersonName;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Core\Inbox\InboxSourceInterface;
use Whity\Core\Inbox\WaitsForOthers;
use Whity\Core\RBAC\ResourceTypeRegistry;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Routing's recipients, presented as an #881 INBOX SOURCE (#947 item 3).
 *
 * This class is deliberately thin, and its thinness is the point: it adapts
 * rows {@see RouteRecipientRepository} already produces into
 * {@see InboxItem}s. There is no query here, no second definition of "awaiting
 * me", and no endpoint of its own.
 *
 * WHY THIS EXISTS AT ALL RATHER THAN A `/api/me/document-inbox`
 * ------------------------------------------------------------
 * `document_route_recipients` IS an inbox, so the tempting shape was an
 * endpoint beside the notification one. #947 rejects it in a line — "two inbox
 * surfaces would be the same mistake as two audit trails" — and the reasoning
 * is #881's: a person receiving work from several systems would open the app and
 * find several correct lists whose union exists nowhere. The moment routing owns
 * a surface, the aggregate becomes a migration rather than a read.
 *
 * So routing owns no surface. It owns a source, and
 * {@see \Whity\Api\MeInboxApiHandler} reads the registry.
 *
 * THE ITEM SHAPE IS NOT INVENTED HERE
 * -----------------------------------
 * `title` / `subtitle` / `timestamp` / `status` are the fields the `inbox` block
 * type already declares (#868). #881 notes that a source emitting items keyed to
 * those fields "conforms to the aggregate by construction", which is exactly why
 * they are used verbatim rather than mapped.
 *
 * `status` IS READ THROUGH THE TRAIL, NEVER STORED
 * -----------------------------------------------
 * It is `arrived_by` — the ACTION of the trail event that created the recipient
 * row, joined through `created_by_event_id`. So the qualifier a person reads in
 * their inbox ("forwarded to you", "returned to you") is the trail's own word for
 * what happened, and it cannot drift from it. There is no status column anywhere
 * in routing; migration 108 refused one on `documents` and migration 112 refused
 * one on the recipient row for the same reason.
 *
 * WHY `resourceType` IS THE DOCUMENT AND NOT THE RECIPIENT ROW
 * -----------------------------------------------------------
 * An `inbox` block's `scopedPermission` is resolved at
 * (`resourceType`, the item's id value), against `resource_role_assignments`.
 * The thing a person holds authority over is the DOCUMENT, not the assignment
 * row — grants are written against documents (which is why
 * {@see ResourceTypeRegistry::TYPE_DOCUMENT} exists), and scoping to the row id
 * would resolve every check against a type nobody grants on and quietly answer
 * "no" to all of them.
 *
 * `id` is therefore the recipient row (a person can hold the same document twice
 * over its life, and acting needs to name WHICH item), while `resource_id` is the
 * document. Keeping them separate is what lets both questions be answered.
 */
final class DocumentRoutingInboxSource implements InboxSourceInterface, WaitsForOthers
{
    /** As many as the aggregate reads of one source; a person holds far fewer. */
    private const MOST = 1000;

    public function __construct(
        private readonly RouteRecipientRepository $recipients,
        // WHIT-920: whether the person who sent a form may see who reviewed it
        // (`forms.show_reviewer_names`). Without it they never do.
        private readonly ?SettingsService $settings = null,
        /** WHIT-1869: the form's name in the reader's language. */
        private readonly ?SubmissionNames $submissions = null,
        /** WHIT-2355: who an item waits for, for the group of those with a reviewer. */
        private readonly ?RouteOpinionRepository $opinions = null,
        /** @var (Closure(): string)|null The time in UTC, `Y-m-d H:i:s`. */
        private readonly ?Closure $now = null,
    ) {
    }

    public function label(): string
    {
        return 'Documents awaiting you';
    }

    /**
     * @return list<InboxItem>
     */
    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        $showReviewers = $this->showsReviewerNames($tenantId);
        $covered = $this->recipients->coveredBy($tenantId, $profileId);
        if ($covered === []) {
            $rows = $this->held($tenantId, $profileId, $openOnly, $limit, $offset);

            return $this->items($tenantId, $profileId, $rows, $showReviewers);
        }

        // Merge map A2: while people who named this person are away, their open
        // items wait here too, each saying whom it is for. Merged newest first.
        $rows = $this->held($tenantId, $profileId, $openOnly, $limit + $offset, 0);
        foreach ($covered as $awayId) {
            // Not the ones at a step that leaves this person out.
            $not = $this->recipients->itemsLeavingOut($tenantId, $awayId, $profileId);
            foreach ($this->held($tenantId, $awayId, true, $limit + $offset + count($not), 0) as $row) {
                if (($row['role'] ?? RouteRecipientRepository::ROLE_STEP) === RouteRecipientRepository::ROLE_STEP
                    && !in_array((int) $row['id'], $not, true)) {
                    $rows[] = $row;
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

        return $this->items($tenantId, $profileId, array_slice($rows, $offset, $limit), $showReviewers);
    }

    /**
     * One person's items without the ones that wait for a reviewer, which are
     * nobody's to do for now (WHIT-2355).
     *
     * @return list<array<string, mixed>>
     */
    private function held(int $tenantId, int $holder, bool $openOnly, int $limit, int $offset): array
    {
        $elsewhere = $this->elsewhere($tenantId, $holder);
        if ($elsewhere === []) {
            return $this->recipients->listForProfile($tenantId, $holder, $openOnly, $limit, $offset);
        }
        $rows = $this->recipients->listForProfile($tenantId, $holder, $openOnly, $limit + $offset + count($elsewhere), 0);

        return array_slice(array_values(array_filter($rows, static fn (array $row): bool => !isset($elsewhere[(int) $row['id']]))), $offset, $limit);
    }

    /** @return array<int, int> {@see RouteRecipientRepository::withReviewers()} */
    private function elsewhere(int $tenantId, int $holder): array
    {
        return $this->recipients->withReviewers($tenantId, $this->now !== null ? ($this->now)() : gmdate('Y-m-d H:i:s'), $holder);
    }

    /** @return list<InboxItem> */
    public function withOthers(int $tenantId, int $profileId, int $limit): array
    {
        if ($this->opinions === null) {
            return [];
        }
        $rows = [];
        foreach ([$profileId, ...$this->recipients->coveredBy($tenantId, $profileId)] as $holder) {
            $elsewhere = $this->elsewhere($tenantId, $holder);
            if ($holder !== $profileId && $elsewhere !== []) {
                $elsewhere = array_diff_key($elsewhere, array_flip($this->recipients->itemsLeavingOut($tenantId, $holder, $profileId)));
            }
            if ($elsewhere === []) {
                continue;
            }
            foreach ($this->recipients->listForProfile($tenantId, $holder, true, self::MOST, 0) as $row) {
                // Their own first, when they also hold the same one for somebody away.
                if (isset($elsewhere[(int) $row['id']]) && ($row['document_withdrawn'] ?? false) !== true) {
                    $rows[(int) $row['route_id']] ??= $row;
                }
            }
        }
        if ($rows === []) {
            return [];
        }
        $waited = $this->opinions->waitedFor($tenantId, array_keys($rows));
        $rows = array_filter($rows, static fn (array $row): bool => isset($waited[(int) $row['route_id']]));
        usort($rows, static fn (array $a, array $b): int => [$waited[(int) $a['route_id']]['due_at'], (int) $a['id']] <=> [$waited[(int) $b['route_id']]['due_at'], (int) $b['id']]);

        return $this->items($tenantId, $profileId, array_slice($rows, 0, $limit), $this->showsReviewerNames($tenantId), $waited);
    }

    /**
     * WHIT-1856: an item the reader dealt with also says where it is now, and
     * whether they can still take it back. Asked once for the whole page.
     *
     * @param array<array-key, array<string, mixed>> $rows
     * @param array<int, array{people: list<string>, answered: int, due_at: string}> $waited by route, for those with a reviewer
     * @return list<InboxItem>
     */
    private function items(int $tenantId, int $profileId, array $rows, bool $showReviewers, array $waited = []): array
    {
        $dealtWith = array_filter($rows, self::isDealtWith(...));
        $routeIds = array_values(array_unique(array_map(static fn (array $row): int => (int) $row['route_id'], $dealtWith)));
        $now = $routeIds === [] ? [] : $this->recipients->whereabouts()->now($tenantId, $routeIds);
        // WHIT-1856: what they still have, and the sender changed since it came.
        $waiting = array_filter($rows, static fn (array $row): bool => $row['closed_by_event_id'] === null);
        $changed = $waiting === []
            ? []
            : $this->recipients->whereabouts()->changedAt($tenantId, array_values(array_unique(array_map(static fn (array $row): int => (int) $row['route_id'], $waiting))));
        $takeable = $routeIds === [] ? [] : $this->recipients->whereabouts()->takeable($tenantId, $profileId, $routeIds);

        $isForm = static fn (array $row): bool => ($row['subject_type'] ?? null) === FormSubmissionRouteSubject::TYPE;
        $formIds = array_map(static fn (array $row): int => (int) $row['subject_id'], array_values(array_filter($rows, $isForm)));
        $forms = $this->submissions?->forms($tenantId, $formIds) ?? [];
        $sent = $this->submissions?->sentAt($tenantId, $formIds) ?? [];
        $about = $this->submissions?->about($tenantId, $formIds) ?? [];

        $for = [];
        $items = [];
        foreach ($rows as $row) {
            $holder = (int) $row['profile_id'];
            if ($holder !== $profileId) {
                $for[$holder] ??= ['profile_id' => $holder, 'name' => $this->recipients->memberName($tenantId, $holder)];
            }
            $routeId = (int) $row['route_id'];
            $dealt = self::isDealtWith($row);
            $items[] = self::toItem($row, $showReviewers, $for[$holder] ?? null, [
                'now' => $dealt ? ($now[$routeId] ?? null) : null,
                // They passed it on themselves, rather than a colleague settling it.
                'sent_on' => $dealt && $row['closed_by_action'] === RouteAction::FORWARDED && $row['closed_by_profile'] === $profileId,
                'can_take_back' => $dealt && ($takeable[$routeId] ?? null) === (int) $row['closed_by_event_id'],
                'changed_at' => $row['closed_by_event_id'] === null ? ($changed[$routeId] ?? null) : null,
                'names' => $isForm($row) ? ($forms[(int) $row['subject_id']] ?? []) : [],
                // WHIT-2151: when the form was first sent, which is what "Oldest first" goes by.
                'sent_at' => $isForm($row) ? ($sent[(int) $row['subject_id']] ?? null) : null,
                'with_reviewers' => $waited[$routeId] ?? null,
            ], $isForm($row) ? ($about[(int) $row['subject_id']] ?? null) : null);
        }

        return $items;
    }

    /** @param array<string, mixed> $row */
    private static function isDealtWith(array $row): bool
    {
        return $row['closed_by_event_id'] !== null
            && $row['role'] === RouteRecipientRepository::ROLE_STEP
            && !RouteSatisfaction::isDelivery($row['step_satisfied_by'] ?? null);
    }

    /** WHIT-920: `forms.show_reviewer_names`, off unless the workspace turned it on. */
    private function showsReviewerNames(int $tenantId): bool
    {
        if ($this->settings === null) {
            return false;
        }
        $value = $this->settings->effective($tenantId)[SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES] ?? null;

        return $value === 'true';
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        $count = $this->recipients->countForProfile($tenantId, $profileId, $openOnly) - count($this->elsewhere($tenantId, $profileId));
        foreach ($this->recipients->coveredBy($tenantId, $profileId) as $awayId) {
            $not = array_flip($this->recipients->itemsLeavingOut($tenantId, $awayId, $profileId)) + $this->elsewhere($tenantId, $awayId);
            $count += $this->recipients->countOpenStepItems($tenantId, $awayId) - count($not);
        }

        return $count;
    }

    /**
     * One recipient row as an inbox item.
     *
     * @param array<string, mixed> $row A row from {@see RouteRecipientRepository::listForProfile()}.
     * @param array{profile_id: int, name: string}|null $for Merge map A2: the
     *        person who is away, when the reader decides this item for them.
     * @param array{now: array<string, mixed>|null, sent_on: bool, can_take_back: bool, changed_at: ?string, names: array<string, string>, sent_at: ?string, with_reviewers: array{people: list<string>, answered: int, due_at: string}|null} $after
     * @param array{headline: ?string, reference: ?string, applicant_id: ?int, applicant: ?string}|null $about of a form
     */
    private static function toItem(array $row, bool $showReviewers, ?array $for, array $after, ?array $about): InboxItem
    {
        // WHIT-920 (A9): an item sent back to the person who SENT a form, on a
        // route with no document, comes from a reviewer the applicant does not
        // see by default. Unnamed unless the workspace shows reviewer names, and
        // even then never by e-mail address.
        $toApplicant = ($row['role'] ?? RouteRecipientRepository::ROLE_STEP) === RouteRecipientRepository::ROLE_AUTHOR
            && $row['document_id'] === null;
        $hideSender = $toApplicant && !$showReviewers;

        // The person whose act put it here. The query names them only if they belong
        // to this workspace; a profile's name elsewhere is not this tenant's to read.
        $sender = isset($row['sender_profile_id']) && !$hideSender
            ? [
                'kind' => 'person',
                'profile_id' => (int) $row['sender_profile_id'],
                'name' => PersonName::of(
                    (string) ($row['sender_display_name'] ?? ''),
                    $toApplicant ? '' : (string) ($row['sender_email'] ?? ''),
                ),
            ]
            : null;

        $arrivedBy = (string) ($row['arrived_by'] ?? RouteAction::ISSUED);
        // WHIT-2355: nobody sent it on, so it is from whoever filled it in.
        if ($sender === null && $about !== null && !$toApplicant && $arrivedBy === RouteAction::ISSUED) {
            $sender = match (true) {
                $about['applicant_id'] === null => ['kind' => 'public'],
                $about['applicant'] !== null => ['kind' => 'person', 'profile_id' => $about['applicant_id'], 'name' => $about['applicant']],
                default => null,
            };
        }
        // What the form is about, in place of a name all of them share; a title
        // somebody chose for the route stays.
        $named = in_array((string) $row['document_title'], $after['names'], true);
        $headline = $named ? ($about['headline'] ?? null) : null;
        $reference = $named && $headline === null ? ($about['reference'] ?? null) : null;
        $decision = ($row['step_decision'] ?? false) === true;
        $delivery = RouteSatisfaction::isDelivery($row['step_satisfied_by'] ?? null);

        return new InboxItem(
            // A string, because the aggregate will eventually mix sources whose
            // ids are not integers, and a source that emits an int today would
            // force a widening later on the one field every client keys on.
            id: (string) $row['id'],
            title: $headline ?? trim($row['document_title'] . ($reference !== null ? ' · ' . $reference : '')),
            // The template it came from, which is the most useful single line of
            // context available without a second query: "Purchase order" tells a
            // person what KIND of thing is waiting, where the title tells them
            // which one.
            subtitle: $headline !== null ? (string) $row['document_title'] : (string) $row['document_template_name'],
            timestamp: (string) $row['created_at'],
            status: ($row['document_withdrawn'] ?? false) === true
                // First, because "Done" would tell a person they dealt with an item
                // that was taken away from them.
                ? 'Withdrawn'
                : self::statusFor($arrivedBy, $row['closed_by_event_id'] !== null, $decision, $delivery),
            // WHIT-920: a route on a subject without a document (a form
            // submission) has no resource to scope a grant to.
            resourceType: $row['document_id'] !== null ? ResourceTypeRegistry::TYPE_DOCUMENT : null,
            resourceId: $row['document_id'] !== null ? (string) $row['document_id'] : null,
            meta: ($named ? ['names' => $after['names'], 'headline' => $headline, 'reference' => $reference] : []) + [
                // Enough for a client to offer the right actions without a
                // second request: which route to act on, and whether the item is
                // still open. `meta` deliberately, not named fields — these are
                // routing's own detail, and #881's aggregate must not come to
                // depend on them.
                'route_id' => (int) $row['route_id'],
                'step_id' => (int) $row['step_id'],
                // Null on a route whose subject has no document yet (WHIT-920);
                // the subject then says what to open.
                'document_id' => $row['document_id'] !== null ? (int) $row['document_id'] : null,
                'subject_type' => (string) ($row['subject_type'] ?? DocumentRouteSubject::TYPE),
                'subject_id' => (int) ($row['subject_id'] ?? $row['document_id'] ?? 0),
                // WHIT-919/920: `author` on the item a send-back opened for the
                // person who sent it, so a client offers Edit and resubmit.
                'role' => (string) ($row['role'] ?? RouteRecipientRepository::ROLE_STEP),
                'open' => $row['closed_by_event_id'] === null,
                'document_withdrawn' => ($row['document_withdrawn'] ?? false) === true,
                'arrived_by' => $arrivedBy,
                'arrived_from_profile_id' => $hideSender ? null : ($row['arrived_from'] ?? null),
                // How it was closed, so a client can say "You approved" and not just
                // "Done". Null while it is open.
                'closed_by' => $row['closed_by_action'] ?? null,
                'closed_verdict' => $row['closed_by_verdict'] ?? null,
                'ou_id' => $row['ou_id'] ?? null,
                // #1014: whether this item is a DECISION. A client needs it
                // before it renders anything, because the acts available differ —
                // a gate takes a verdict and refuses a forward. Without it the
                // inbox offers the wrong buttons and the person discovers the
                // difference from a 422 after clicking, which is the worst place
                // to learn what kind of thing you are holding.
                'decision' => $decision,
                // #1054: whether this item was SENT TO THEM or is ASKED OF them.
                // A client needs it before it renders anything, for a sharper
                // version of the reason `decision` is here: on a delivery item
                // every act is a 422, because the row was closed the instant it
                // was created. Offering Forward / Acknowledge / Return on one is
                // offering three buttons that cannot work.
                'satisfied_by' => $delivery ? RouteSatisfaction::DELIVERY : RouteSatisfaction::ACT,
                // Merge map A2: set when the reader decides this for someone
                // who is away ("For Amro Saleh"); null on their own items.
                'on_behalf_of' => $for,
            ] + $after,
            sender: $sender,
        );
    }

    /**
     * The short qualifier line, derived from the trail.
     *
     * A closed item reads as done rather than as however it arrived: once you
     * have acted, "forwarded to you" is no longer the useful fact. The words are
     * chosen from the reader's side — the trail's verb is what HAPPENED, and this
     * is what happened TO THEM.
     *
     * WITH ONE EXCEPTION, AND IT IS THE REASON #1054's COLUMN EXISTS. A DELIVERY
     * item is closed too, and "Done" would be a lie about it — the person did
     * nothing, was asked for nothing, and closing it was the engine recording
     * that they had been told. "Sent to you" is what actually happened, and it is
     * the only line here that describes an item nobody has to do anything about.
     *
     * A DELIVERY ITEM IS NEVER IN THE OPEN INBOX AT ALL (#1054), and that is the
 * whole point of the step. Its row is closed by the event that created it, so
 * `openOnly` — which is what an inbox IS — excludes it, and a stage resolving to
 * every instructor in a faculty leaves no item in hundreds of inboxes that no
 * act could clear. It appears only in the HISTORY (`openOnly = false`), where it
 * has to be told apart from work somebody did: see {@see statusFor()}.
 *
 * The telling itself is a NOTIFICATION, not an inbox item. The recipient row
 * records who was reached; {@see RoutingNotifications} is what actually reaches
 * them, over whichever channels the tenant configured.
 *
 * A DECISION ITEM SAYS SO (#1014), and says it in place of how it arrived
     * rather than beside it. "Forwarded to you" and "awaiting your approval"
     * compete for the same one line, and only the second changes what the person
     * has to do — an approval that reads identically to a circulation is one
     * people clear at the same speed as a circulation, which is the entire
     * failure a sign-off step exists to prevent.
     */
    private static function statusFor(string $arrivedBy, bool $closed, bool $decision, bool $delivery): string
    {
        // #1054, AND THIS BRANCH COMES FIRST FOR A REASON. A delivery item is
        // ALWAYS closed — its row is closed by the event that created it — so
        // the `Done` branch below would swallow every one of them and tell each
        // person they had finished something they were never asked to do. It is
        // the one place in the inbox where a closed item is not an item somebody
        // dealt with, and the word has to say so.
        if ($delivery) {
            return 'Sent to you';
        }

        if ($closed) {
            return 'Done';
        }

        if ($decision) {
            return 'Awaiting your decision';
        }

        return match ($arrivedBy) {
            RouteAction::RETURNED => 'Returned to you',
            RouteAction::FORWARDED => 'Forwarded to you',
            default => 'Awaiting you',
        };
    }
}
