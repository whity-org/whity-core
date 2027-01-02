<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteSeen;
use Whity\Core\Document\Routing\RouteStepExclusions;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectPeopleInterface;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\ReaderLanguage;

/**
 * Asking for opinions on a form submission while it is on a step (WHIT-1712).
 *
 * The person holding a step that names an `opinion_role_id` (the coordinator)
 * reviews alone, or asks one or more named holders of that role. Each reviewer
 * reads the submission and sends one opinion back. The coordinator keeps, edits
 * or removes each note, and the kept ones fill the note to the applicant, which
 * the coordinator can still change before sending it.
 *
 * WHO SEES WHAT. Only people who hold or held such a step read opinions. A
 * reviewer reads the submission and their own opinion, never the trail or
 * anybody else's. The person who sent the form reads none of it, even when they
 * hold the step or the role themselves.
 *
 * WHAT AN OPINION NEVER DOES. It moves nothing, approves nothing and prints
 * nowhere: it is not a step, an item or a trail entry.
 *
 * Requests end with the step: passing it on, sending it back or withdrawing it
 * closes the ones nobody answered ({@see RouteOpinionRepository::closeOvertaken()}).
 *
 * @phpstan-import-type About from OpinionNotifier
 * @phpstan-type OpinionStep array{id: int, opinion_role_id: int, opinion_days: int, exclude_named_in: list<string>}
 */
final class RouteOpinions
{
    public const MAX_TEXT = 4000;
    public const MAX_AT_ONCE = 20;
    /** Applications in one go (WHIT-2173). */
    public const MAX_APPLICATIONS = 50;

    /** Why nobody, or this person, was asked about one of them. */
    public const SKIPPED_WITHDRAWN = 'withdrawn';
    public const SKIPPED_GONE = 'gone';
    public const SKIPPED_ASKED = 'asked';
    public const SKIPPED_LEFT_OUT = 'left_out';
    public const SKIPPED_FAILED = 'failed';

    /** Before a question's key, where a note is about one question rather than a section (WHIT-2156). */
    public const FIELD = 'field:';
    /** The column's own limit. */
    private const MAX_PART = 255;

    /** What a reviewer thinks of the whole application, in one word (WHIT-1864). */
    public const GOOD = 'good';
    public const OVERALL = [self::GOOD, 'changes', 'against'];

    /** The reminder goes when one day is left, or after half the time given when that is shorter. */
    private const REMIND_BEFORE_SECONDS = 86400;

    private const SWEEP_BATCH = 500;

    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly RouteOpinionRepository $opinions,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteSubjectRegistry $subjects,
        private readonly RouteSubjectVersionRepository $versions,
        private ?OpinionNotifier $notifier = null,
        private readonly ?AuditLoggerInterface $audit = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now');
    }

    /** @var (\Closure(int, int, int): void)|null */
    private ?\Closure $answered = null;

    /**
     * What else happens in the transaction an opinion is sent in: the reviewer's
     * own notes are put away (WHIT-1864). Called with the workspace, the route and the reviewer.
     *
     * @param \Closure(int, int, int): void $then
     */
    public function whenAnswered(\Closure $then): void
    {
        $this->answered = $then;
    }

    /** Boot builds the notifications after the routes, so they arrive here. */
    public function notifyWith(OpinionNotifier $notifier): void
    {
        $this->notifier = $notifier;
    }

    /**
     * What the caller sees and may do about opinions on a route, or null when
     * they are none of their business.
     *
     * @param bool $seesInvitations Whether they may read who was invited here
     *
     * @return array<string, mixed>|null
     */
    public function forCoordinator(int $tenantId, int $callerId, int $routeId, bool $seesInvitations = false): ?array
    {
        $route = $this->route($tenantId, $routeId);
        if ($route === null || !$this->mayRead($tenantId, $callerId, $route)) {
            return null;
        }
        $step = $this->heldStep($tenantId, $callerId, $routeId);
        // WHIT-1856: whoever sent it on still decides on the notes for as long as
        // they can change what they sent.
        $deciding = $step['id'] ?? $this->sentStep($tenantId, $callerId, $routeId);

        $rows = $this->opinions->listForRoute($routeId, $tenantId);
        $notes = $this->opinions->notesForRoute($routeId, $tenantId);
        $people = [];
        foreach ($rows as $row) {
            array_push($people, $row['reviewer_profile_id'], (int) $row['requested_by']);
            foreach ($notes[$row['id']] ?? [] as $note) {
                $people[] = (int) $note['by'];
            }
        }
        $names = $this->opinions->namesShown($tenantId, array_values(array_filter($people)));
        $person = static fn (?int $id): ?array => $id === null ? null : ['profile_id' => $id, 'name' => $names[$id] ?? ''];

        $list = [];
        $kept = [];
        $undecided = 0;
        foreach ($rows as $row) {
            $history = $notes[$row['id']] ?? [];
            $parts = OpinionParts::of($history);
            $state = OpinionParts::whole($parts);
            // A note already sent to the applicant belongs to an earlier round.
            $current = $row['used_event_id'] === null;
            $atMyStep = $step !== null && $row['step_id'] === $step['id'];
            // An opinion may be only "good as it is": then there is nothing to decide.
            $decidable = $row['step_id'] === $deciding && $current && $parts !== [];
            if ($atMyStep && $decidable && $state['decision'] === null) {
                $undecided++;
            } elseif ($atMyStep && $decidable && $state['text'] !== null) {
                $kept[] = $state['text'];
            }
            $list[] = [
                'id' => $row['id'],
                'reviewer' => $person($row['reviewer_profile_id']),
                'requested_by' => $person($row['requested_by']),
                'requested_at' => $row['requested_at'],
                'message' => $row['message'],
                'due_at' => $row['due_at'],
                'late' => $this->isLate($row),
                'status' => $row['closed_reason'] ?? 'waiting',
                'answered_at' => $row['answered_at'],
                'subject_version' => $row['subject_version'],
                'used' => !$current,
                'can_cancel' => $atMyStep && $row['closed_at'] === null,
                'can_decide' => $decidable,
                'decision' => $state['decision'],
                'text' => $state['text'],
                'original' => $state['original'],
                // WHIT-1864: what they think in one word, and each part by itself.
                'overall' => $row['overall'],
                'parts' => $parts,
                // A choice about it sends this back as `seen`.
                'state' => $history === [] ? 0 : $history[count($history) - 1]['id'],
                'history' => array_map(static fn (array $note): array => [
                    'kind' => $note['kind'],
                    'text' => $note['body'],
                    'part' => $note['part'],
                    'title' => $note['title'],
                    'by' => $person($note['by']),
                    'at' => $note['at'],
                ], $history),
            ];
        }

        $reviewers = [];
        if ($step !== null) {
            foreach ($this->eligible($tenantId, $callerId, $route, $step, false) as $id => $name) {
                $reviewers[] = ['profile_id' => $id, 'name' => $name];
            }
        }

        return [
            'can_ask' => $step !== null,
            'default_days' => $step['opinion_days'] ?? RouteStepOpinions::DEFAULT_DAYS,
            'reviewers' => $reviewers,
            'opinions' => $list,
            'undecided' => $undecided,
            'note' => implode("\n\n", $kept),
            // WHIT-1856: why nobody can be asked, for whoever would ask.
            'nobody' => $step !== null && $reviewers === [] ? $this->whyNobody($tenantId, $callerId, $route, $step, $seesInvitations) : null,
        ];
    }

    /**
     * The people the caller could ask now, for the page that asks before sending
     * (WHIT-1863). Null for somebody who holds no stage here that asks.
     *
     * @return array{role_id: int, days: int, people: array<int, string>, asked: list<int>}|null
     *         Names by profile, as the caller may see them; `asked` is who has it open.
     */
    public function askable(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->route($tenantId, $routeId);
        $step = $route === null || $this->isAuthor($tenantId, $callerId, $route) ? null : $this->heldStep($tenantId, $callerId, $routeId);
        if ($route === null || $step === null) {
            return null;
        }
        $people = $this->eligible($tenantId, $callerId, $route, $step, true);

        return [
            'role_id' => $step['opinion_role_id'],
            'days' => $step['opinion_days'],
            'people' => $people,
            'asked' => array_values(array_diff(array_keys($people), array_keys($this->eligible($tenantId, $callerId, $route, $step, false)))),
        ];
    }

    /**
     * The email a request made now on the easy review pages would send this
     * person, or null when they get none. Made by what sends it, so what is read
     * is what goes.
     *
     * @return array{language: string, subject: string, body: string, button: string}|null
     */
    public function requestEmail(int $tenantId, int $callerId, int $routeId, int $days, int $reviewerId): ?array
    {
        $route = $this->route($tenantId, $routeId);
        if ($route === null || $this->notifier === null || !$this->notifier->emailsReviewer($tenantId, $reviewerId)) {
            return null;
        }

        return $this->notifier->requestEmail($tenantId, [
            'form' => $this->formOf($tenantId, $route),
            'due_at' => $this->now()->modify("+{$days} days")->format('Y-m-d H:i:s'),
            'requested_by' => $this->opinions->namesShown($tenantId, [$callerId])[$callerId] ?? '',
        ], ReaderLanguage::of($this->db, $reviewerId));
    }

    /**
     * The same about several applications asked in one go (WHIT-2173).
     *
     * @param int $count two or more; about one it is {@see requestEmail()}
     * @return array{language: string, subject: string, body: string, button: string}|null
     */
    public function severalEmail(int $tenantId, int $callerId, int $count, int $days, int $reviewerId): ?array
    {
        if ($this->notifier === null || !$this->notifier->emailsReviewer($tenantId, $reviewerId)) {
            return null;
        }

        return $this->notifier->requestEmail($tenantId, [
            'form' => [],
            'several' => $count,
            'due_at' => $this->now()->modify("+{$days} days")->format('Y-m-d H:i:s'),
            'requested_by' => $this->opinions->namesShown($tenantId, [$callerId])[$callerId] ?? '',
        ], ReaderLanguage::of($this->db, $reviewerId));
    }

    /**
     * How the last request to somebody ended without an answer, on the easy
     * review pages (WHIT-1871), for the page their email still opens. Null when
     * one is open or answered, or when nobody asked them.
     *
     * @return 'cancelled'|'moved_on'|null
     */
    public function endedFor(int $tenantId, string $subjectType, int $subjectId, int $callerId): ?string
    {
        $last = $this->opinions->lastForReviewer($tenantId, $subjectType, $subjectId, $callerId);
        if ($last === null || $last['closed_at'] === null || $last['answered_at'] !== null
            || $this->opinions->listForReviewer($tenantId, $subjectType, $subjectId, $callerId) !== []) {
            return null;
        }
        $route = $this->route($tenantId, $last['route_id']);
        if ($route === null || !$this->easy($tenantId, $route)) {
            return null;
        }

        return $last['closed_reason'] === RouteOpinionRepository::CANCELLED ? RouteOpinionRepository::CANCELLED : RouteOpinionRepository::MOVED_ON;
    }

    /**
     * Whether the route is read on the easy review pages now.
     *
     * @param array<string, mixed> $route
     */
    private function easy(int $tenantId, array $route): bool
    {
        $routeId = (int) $route['id'];

        return (new GuidedReview(new RouteTemplateRepository($this->db)))->appliesTo(
            $tenantId,
            $route,
            $this->steps->listForRoute($routeId, $tenantId),
            (new RouteEdgeRepository($this->db))->listForRoute($routeId, $tenantId),
        );
    }

    /**
     * The form's own name by language, and nothing that was answered on it.
     *
     * @param array<string, mixed> $route
     * @return array<string, string>
     */
    private function formOf(int $tenantId, array $route): array
    {
        $id = (int) $route['subject_id'];

        return (new SubmissionNames($this->db))->forms($tenantId, [$id])[$id] ?? [];
    }

    /**
     * Ask people for an opinion.
     *
     * @param list<int> $reviewerIds
     *
     * @throws RoutingRejectedException
     */
    public function ask(int $tenantId, int $callerId, int $routeId, array $reviewerIds, ?int $days, ?string $message, ?int $seen = null): void
    {
        $reviewerIds = array_values(array_unique($reviewerIds));
        if ($reviewerIds === []) {
            throw RoutingRejectedException::because('Choose at least one person to ask.', ['code' => 'choose_who_to_ask']);
        }
        if (count($reviewerIds) > self::MAX_AT_ONCE) {
            throw RoutingRejectedException::because('Ask at most ' . self::MAX_AT_ONCE . ' people at once.', ['code' => 'ask_fewer', 'limit' => self::MAX_AT_ONCE]);
        }
        $message = self::text($message, 'The message', false);

        $asked = $this->locked($tenantId, $routeId, function (array $route) use ($tenantId, $callerId, $reviewerIds, $days, $message, $seen): array {
            $step = $this->requireStep($tenantId, $callerId, $route, null);
            // WHIT-1856: they ask about what they read. Answering needs no such check:
            // a reviewer never sees the sender's part, and it can't change once somebody was asked here.
            $held = $this->recipients->findOpenForProfile($tenantId, (int) $route['id'], $callerId);
            (new RouteSeen($this->db))->assertCurrent($tenantId, (int) $route['id'], $callerId, $held === null ? null : (int) $held['created_by_event_id'], $seen);
            $days ??= $step['opinion_days'];
            try {
                RouteStepOpinions::assertDays($days);
            } catch (InvalidArgumentException $e) {
                throw RoutingRejectedException::because($e->getMessage(), ['code' => 'answer_days', 'limit' => RouteStepOpinions::MAX_DAYS]);
            }
            $eligible = $this->eligible($tenantId, $callerId, $route, $step, true);
            $now = $this->now();
            $asked = [];
            foreach ($reviewerIds as $reviewerId) {
                if (!isset($eligible[$reviewerId])) {
                    throw RoutingRejectedException::because('One of these people cannot be asked for an opinion here.', ['code' => 'can_not_be_asked']);
                }
                $id = $this->opinions->create(
                    $tenantId,
                    (int) $route['id'],
                    $step['id'],
                    $reviewerId,
                    $callerId,
                    $message,
                    $now->format('Y-m-d H:i:s'),
                    $now->modify("+{$days} days")->format('Y-m-d H:i:s'),
                );
                if ($id === null) {
                    throw RoutingRejectedException::because("{$eligible[$reviewerId]} has already been asked and has not answered yet.", ['code' => 'asked_already', 'name' => $eligible[$reviewerId]]);
                }
                $asked[] = $id;
            }

            return $asked;
        });

        foreach ($asked as $id) {
            $this->tell($tenantId, $id, OpinionNotifier::REQUESTED);
            $this->record($tenantId, $callerId, 'route.opinion_requested', $id);
        }
    }

    /**
     * Ask the same people about several applications in one go, on the easy
     * review pages (WHIT-2173). Each person is told once, whatever the number.
     *
     * Every application is asked about by itself, so one that can't be, or one
     * somebody was already asked about, is left out and named, and stops none of
     * the others. All of them get the same two times, which is how the reminder
     * and the late notice find what belongs together ({@see sweep()}).
     *
     * @param list<int> $routeIds
     * @param list<int> $reviewerIds
     * @return array{asked: list<array{id: int, route_id: int, reviewer_profile_id: int}>, skipped: list<array{route_id: int, reviewer_profile_id: int|null, reason: string}>}
     *         `reviewer_profile_id` is null where nobody was asked about that application
     *
     * @throws RoutingRejectedException when nothing could be asked as it stands
     */
    public function askSeveral(int $tenantId, int $callerId, array $routeIds, array $reviewerIds, int $days, ?string $message): array
    {
        $routeIds = array_values(array_unique($routeIds));
        $reviewerIds = array_values(array_unique($reviewerIds));
        if ($routeIds === []) {
            throw RoutingRejectedException::because('Choose at least one application.', ['code' => 'choose_applications']);
        }
        if (count($routeIds) > self::MAX_APPLICATIONS) {
            throw RoutingRejectedException::because('Choose at most ' . self::MAX_APPLICATIONS . ' applications at once.', ['code' => 'fewer_applications', 'limit' => self::MAX_APPLICATIONS]);
        }
        if ($reviewerIds === []) {
            throw RoutingRejectedException::because('Choose at least one person to ask.', ['code' => 'choose_who_to_ask']);
        }
        if (count($reviewerIds) > self::MAX_AT_ONCE) {
            throw RoutingRejectedException::because('Ask at most ' . self::MAX_AT_ONCE . ' people at once.', ['code' => 'ask_fewer', 'limit' => self::MAX_AT_ONCE]);
        }
        $message = self::text($message, 'The message', false);
        try {
            RouteStepOpinions::assertDays($days);
        } catch (InvalidArgumentException $e) {
            throw RoutingRejectedException::because($e->getMessage(), ['code' => 'answer_days', 'limit' => RouteStepOpinions::MAX_DAYS]);
        }
        $now = $this->now();
        $at = $now->format('Y-m-d H:i:s');
        $dueAt = $now->modify("+{$days} days")->format('Y-m-d H:i:s');

        $asked = [];
        $skipped = [];
        foreach ($routeIds as $routeId) {
            try {
                [$made, $left] = $this->locked($tenantId, $routeId, function (array $route) use ($tenantId, $callerId, $reviewerIds, $message, $at, $dueAt): array {
                    $step = $this->requireStep($tenantId, $callerId, $route, null);
                    if (!$this->easy($tenantId, $route)) {
                        throw RoutingRejectedException::because('This application is not on the easy review pages.', ['code' => 'not_easy_review']);
                    }
                    $eligible = $this->eligible($tenantId, $callerId, $route, $step, true);
                    $made = [];
                    $left = [];
                    foreach ($reviewerIds as $reviewerId) {
                        $id = isset($eligible[$reviewerId])
                            ? $this->opinions->create($tenantId, (int) $route['id'], $step['id'], $reviewerId, $callerId, $message, $at, $dueAt)
                            : null;
                        if ($id !== null) {
                            $made[] = ['id' => $id, 'route_id' => (int) $route['id'], 'reviewer_profile_id' => $reviewerId];
                        } else {
                            $left[] = ['route_id' => (int) $route['id'], 'reviewer_profile_id' => $reviewerId, 'reason' => isset($eligible[$reviewerId]) ? self::SKIPPED_ASKED : self::SKIPPED_LEFT_OUT];
                        }
                    }

                    return [$made, $left];
                });
                array_push($asked, ...$made);
                array_push($skipped, ...$left);
            } catch (RoutingRejectedException) {
                $skipped[] = ['route_id' => $routeId, 'reviewer_profile_id' => null, 'reason' => $this->wasWithdrawn($tenantId, $callerId, $routeId) ? self::SKIPPED_WITHDRAWN : self::SKIPPED_GONE];
            } catch (Throwable $e) {
                // The ones before it are asked and have to be told, so this one is only left out.
                ScrubbedErrorLog::failure('[opinions] one of several applications could not be asked about', $e);
                $skipped[] = ['route_id' => $routeId, 'reviewer_profile_id' => null, 'reason' => self::SKIPPED_FAILED];
            }
        }

        $this->tellEach($tenantId, $asked, OpinionNotifier::REQUESTED);
        foreach ($asked as $one) {
            $this->record($tenantId, $callerId, 'route.opinion_requested', $one['id']);
        }

        return ['asked' => $asked, 'skipped' => $skipped];
    }

    /** Whether its sender took it back, said only to somebody it had reached. */
    private function wasWithdrawn(int $tenantId, int $callerId, int $routeId): bool
    {
        $route = $this->route($tenantId, $routeId);
        if ($route === null || !$this->mayRead($tenantId, $callerId, $route)) {
            return false;
        }
        $stmt = $this->db->prepare('SELECT 1 FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id AND withdrawn_at IS NOT NULL');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => (int) $route['subject_id']]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Take several requests back at once, and tell each reviewer once (WHIT-2173).
     *
     * @param list<int> $opinionIds
     * @return array{taken_back: list<int>, left: list<int>} `left` were answered, ended or aren't the caller's
     */
    public function cancelSeveral(int $tenantId, int $callerId, array $opinionIds): array
    {
        $done = [];
        $left = [];
        foreach (array_values(array_unique($opinionIds)) as $id) {
            $opinion = $this->readable($tenantId, $callerId, $id);
            try {
                if ($opinion !== null && $this->close($tenantId, $callerId, $opinion)) {
                    $done[] = ['id' => $id, 'route_id' => $opinion['route_id'], 'reviewer_profile_id' => $opinion['reviewer_profile_id']];
                    continue;
                }
            } catch (RoutingRejectedException) {
                // It moved on, or was answered a moment ago.
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[opinions] one of several requests could not be taken back', $e);
            }
            $left[] = $id;
        }
        $this->tellEach($tenantId, $done, OpinionNotifier::CANCELLED);
        foreach ($done as $one) {
            $this->record($tenantId, $callerId, 'route.opinion_cancelled', $one['id']);
        }

        return ['taken_back' => array_column($done, 'id'), 'left' => $left];
    }

    /**
     * @param array<string, mixed> $opinion
     *
     * @throws RoutingRejectedException
     */
    private function close(int $tenantId, int $callerId, array $opinion): bool
    {
        return $this->locked($tenantId, $opinion['route_id'], function (array $route) use ($tenantId, $callerId, $opinion): bool {
            $this->requireStep($tenantId, $callerId, $route, $opinion['step_id']);

            return $this->opinions->close($tenantId, $opinion['id'], RouteOpinionRepository::CANCELLED, $callerId, $this->stamp());
        });
    }

    /**
     * Take a request back before it is answered.
     *
     * @return bool False when it is not the caller's business.
     *
     * @throws RoutingRejectedException
     */
    public function cancel(int $tenantId, int $callerId, int $opinionId): bool
    {
        $opinion = $this->readable($tenantId, $callerId, $opinionId);
        if ($opinion === null) {
            return false;
        }
        if (!$this->close($tenantId, $callerId, $opinion)) {
            throw RoutingRejectedException::because('This request has already ended.', ['code' => 'opinion_ended']);
        }
        $this->tell($tenantId, $opinionId, OpinionNotifier::CANCELLED);
        $this->record($tenantId, $callerId, 'route.opinion_cancelled', $opinionId);

        return true;
    }

    /**
     * The reviewer's opinion as one text, sent once.
     *
     * @return bool False when it is not the caller's to answer.
     *
     * @throws RoutingRejectedException
     */
    public function answer(int $tenantId, int $callerId, int $opinionId, ?string $text): bool
    {
        return $this->send($tenantId, $callerId, $opinionId, fn (): array => [[null, null, (string) self::text($text, 'Your opinion', true)]]);
    }

    /**
     * The same from the easy review pages (WHIT-1864): what they think in one
     * word, and what they say about each section. Anything but "good" needs a
     * few words somewhere.
     *
     * @param list<array{part: string, text: string}> $written a section's key, or {@see OpinionParts::WHOLE}
     * @param ?int $seenVersion the version of the application they read; null compares nothing
     * @return bool False when it is not the caller's to answer.
     *
     * @throws RoutingRejectedException
     */
    public function answerInParts(int $tenantId, int $callerId, int $opinionId, string $overall, array $written, ?int $seenVersion): bool
    {
        if (!in_array($overall, self::OVERALL, true)) {
            throw RoutingRejectedException::because("'overall' must be one of: " . implode(', ', self::OVERALL) . '.');
        }

        return $this->send($tenantId, $callerId, $opinionId, function (array $route) use ($tenantId, $overall, $written): array {
            $sections = $this->sections($tenantId, $route);
            $texts = [];
            foreach ($written as ['part' => $part, 'text' => $text]) {
                if (!array_key_exists($part, $sections) || isset($texts[$part])) {
                    throw RoutingRejectedException::because('One of your notes is about something this application does not have. Open the application again.', ['code' => 'note_part_gone']);
                }
                $texts[$part] = self::text($text, 'A note', false);
            }
            $parts = [];
            // In the order of the form, whatever order they were sent in.
            foreach ($sections as $part => $title) {
                if (($texts[$part] ?? null) !== null) {
                    $parts[] = [(string) $part, $title, $texts[$part]];
                }
            }
            if ($parts === [] && $overall !== self::GOOD) {
                throw RoutingRejectedException::because('Say what or why in a few words.', ['code' => 'say_why']);
            }

            return $parts;
        }, $overall, $seenVersion);
    }

    /**
     * @param \Closure(array<string, mixed>): list<array{0: ?string, 1: array<string, string>|null, 2: string}> $parts part, title and text
     */
    private function send(int $tenantId, int $callerId, int $opinionId, \Closure $parts, ?string $overall = null, ?int $seenVersion = null): bool
    {
        $opinion = $this->opinions->findById($opinionId, $tenantId);
        if ($opinion === null || $opinion['reviewer_profile_id'] !== $callerId) {
            return false;
        }
        $this->locked($tenantId, $opinion['route_id'], function (array $route) use ($tenantId, $callerId, $opinionId, $parts, $overall, $seenVersion): void {
            $version = $this->versions->latest($tenantId, (string) $route['subject_type'], (int) $route['subject_id']);
            $now = $this->stamp();
            $written = $parts($route);
            if (!$this->opinions->close($tenantId, $opinionId, RouteOpinionRepository::ANSWERED, $callerId, $now, $version['version'] ?? null, $overall)) {
                throw RoutingRejectedException::because('This is no longer waiting for your opinion. Nothing more is needed from you.', ['code' => 'opinion_not_needed']);
            }
            if ($seenVersion !== null && $version !== null && $version['version'] !== $seenVersion) {
                throw RoutingRejectedException::changedSince('The application changed after you opened it. Look at it first.', $this->versions->recordedAt($tenantId, (string) $route['subject_type'], (int) $route['subject_id'], $version['version']));
            }
            foreach ($written as [$part, $title, $text]) {
                $this->opinions->addNote($tenantId, $opinionId, RouteOpinionRepository::NOTE_ORIGINAL, $text, $callerId, $now, $part, $title);
            }
            if ($this->answered !== null) {
                ($this->answered)($tenantId, (int) $route['id'], $callerId);
            }
        });
        $this->tell($tenantId, $opinionId, OpinionNotifier::ANSWERED);
        $this->record($tenantId, $callerId, 'route.opinion_answered', $opinionId);

        return true;
    }

    /**
     * What an opinion on this application can be about, in the order of the
     * form: each question, the section it is in, then the application as a whole.
     *
     * @param array<string, mixed> $route
     * @return array<string, array<string, string>|null>
     */
    private function sections(int $tenantId, array $route): array
    {
        $sections = [];
        if ($route['subject_type'] === FormSubmissionRouteSubject::TYPE) {
            $stmt = $this->db->prepare(
                'SELECT f.id, f.sections FROM form_submissions s JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
                  WHERE s.tenant_id = :tenant_id AND s.id = :id'
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => (int) $route['subject_id']]);
            $form = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (is_array($form)) {
                $meta = FormRenderer::sectionMeta(['sections' => json_decode((string) ($form['sections'] ?? ''), true)]);
                $fields = (new FormFieldRepository($this->db))->listForForm($tenantId, (int) $form['id']);
                $labels = array_column($fields, 'label', 'field_key');
                foreach (FormRenderer::sectionsOf($fields, $meta) as $section) {
                    foreach ($section['field_keys'] as $key) {
                        if (strlen(self::FIELD . $key) <= self::MAX_PART) {
                            $sections[self::FIELD . $key] = $labels[$key] ?? null;
                        }
                    }
                    if ($section['key'] !== null) {
                        $sections[$section['key']] = $section['title'];
                    }
                }
            }
        }

        return $sections + [OpinionParts::WHOLE => null];
    }

    /**
     * Keep, edit or remove a note, or one part of it. The original stays; each
     * choice is added beside it, and the newest one counts.
     *
     * @param ?string $part one of the opinion's parts (WHIT-1864); null for all of it
     * @param ?int $seen the opinion's `state` when the caller read it; null compares nothing
     * @return bool False when it is not the caller's business.
     *
     * @throws RoutingRejectedException
     */
    public function decide(int $tenantId, int $callerId, int $opinionId, string $decision, ?string $text, ?string $part = null, ?int $seen = null): bool
    {
        $opinion = $this->readable($tenantId, $callerId, $opinionId);
        if ($opinion === null) {
            return false;
        }
        $edited = self::chosen($decision, $text);
        $this->locked($tenantId, $opinion['route_id'], function (array $route) use ($tenantId, $callerId, $opinionId, $decision, $edited, $part, $seen): void {
            $history = $this->opinions->notesForRoute((int) $route['id'], $tenantId)[$opinionId] ?? [];
            $this->choose($tenantId, $callerId, $route, $opinionId, $history, $decision, $edited, $part, $seen);
        });
        $this->record($tenantId, $callerId, 'route.opinion_note_' . $decision, $opinionId);

        return true;
    }

    /**
     * The same about any number of an application's notes, all of them or none
     * (WHIT-2357): one choice each, so a person looks at them once.
     *
     * @param non-empty-list<array{opinion_id: int, part: ?string, decision: string, text: ?string, seen: ?int}> $choices
     * @param bool $onlyCheck Refuse what would be refused, and write nothing.
     * @return bool False when the application, or one of the opinions, is not the caller's business.
     *
     * @throws RoutingRejectedException
     */
    public function decideSeveral(int $tenantId, int $callerId, int $routeId, array $choices, bool $onlyCheck = false): bool
    {
        $edited = [];
        foreach ($choices as $i => $choice) {
            $opinion = $this->readable($tenantId, $callerId, $choice['opinion_id']);
            if ($opinion === null || $opinion['route_id'] !== $routeId) {
                return false;
            }
            foreach (array_slice($choices, 0, $i) as $before) {
                if ($before['opinion_id'] === $choice['opinion_id'] && ($before['part'] === null || $choice['part'] === null || $before['part'] === $choice['part'])) {
                    throw RoutingRejectedException::because('One of these notes is chosen about twice.');
                }
            }
            $edited[$i] = self::chosen($choice['decision'], $choice['text']);
        }
        $this->locked($tenantId, $routeId, function (array $route) use ($tenantId, $callerId, $choices, $edited, $onlyCheck): void {
            // Read once: a choice about one part must not make the next part's `seen` old.
            $histories = $this->opinions->notesForRoute((int) $route['id'], $tenantId);
            foreach ($choices as $i => $choice) {
                $this->choose($tenantId, $callerId, $route, $choice['opinion_id'], $histories[$choice['opinion_id']] ?? [], $choice['decision'], $edited[$i], $choice['part'], $choice['seen'], $onlyCheck);
            }
        });
        if ($onlyCheck) {
            return true;
        }
        foreach ($choices as $choice) {
            $this->record($tenantId, $callerId, 'route.opinion_note_' . $choice['decision'], $choice['opinion_id']);
        }

        return true;
    }

    /** The new wording, when there is one. */
    private static function chosen(string $decision, ?string $text): ?string
    {
        if (!in_array($decision, [RouteOpinionRepository::NOTE_KEPT, RouteOpinionRepository::NOTE_EDITED, RouteOpinionRepository::NOTE_REMOVED], true)) {
            throw RoutingRejectedException::because("'decision' must be one of: kept, edited, removed.");
        }

        return $decision === RouteOpinionRepository::NOTE_EDITED ? self::text($text, 'The note', true) : null;
    }

    /**
     * @param array<string, mixed> $route locked
     * @param list<array{id: int, kind: string, body: ?string, by: ?int, at: string, part: ?string, title: array<string, string>|null}> $history of this opinion, oldest first
     *
     * @throws RoutingRejectedException
     */
    private function choose(int $tenantId, int $callerId, array $route, int $opinionId, array $history, string $decision, ?string $edited, ?string $part, ?int $seen, bool $onlyCheck = false): void
    {
        $current = $this->opinions->findById($opinionId, $tenantId);
        $stepId = (int) ($current['step_id'] ?? 0);
        if ($stepId === 0 || $this->isAuthor($tenantId, $callerId, $route) || $this->sentStep($tenantId, $callerId, (int) $route['id']) !== $stepId) {
            $this->requireStep($tenantId, $callerId, $route, $stepId);
        }
        $parts = OpinionParts::of($history);
        if ($current === null || $current['answered_at'] === null || $parts === []) {
            throw RoutingRejectedException::because('There is no opinion here yet.', ['code' => 'no_opinion_yet']);
        }
        if ($current['used_event_id'] !== null) {
            throw RoutingRejectedException::because('This opinion was already used in an earlier round, so its note stays as it is.', ['code' => 'opinion_used']);
        }
        $about = $part === null ? $parts : array_values(array_filter($parts, static fn (array $one): bool => $one['part'] === $part));
        if ($about === []) {
            throw RoutingRejectedException::because('This opinion has no such part.');
        }
        $last = $history[count($history) - 1];
        if ($seen !== null && $seen !== $last['id']) {
            throw RoutingRejectedException::changedSince('Somebody chose something else for this note after you opened it. Look at it first.', $last['at']);
        }
        if ($onlyCheck) {
            return;
        }
        // Kept is kept word for word: the reviewer's own text, not an earlier edit.
        $body = match ($decision) {
            RouteOpinionRepository::NOTE_EDITED => $edited,
            RouteOpinionRepository::NOTE_KEPT => $part === null ? OpinionParts::joined($parts, 'original') : $about[0]['original'],
            default => null,
        };
        $this->opinions->addNote($tenantId, $opinionId, $decision, $body, $callerId, $this->stamp(), $part, $part === null ? null : $about[0]['title']);
    }

    /**
     * What a reviewer reads about their own requests on one subject, newest
     * first. Empty when they were not asked.
     *
     * @return list<array<string, mixed>>
     */
    public function forReviewer(int $tenantId, string $subjectType, int $subjectId, int $callerId): array
    {
        $rows = $this->opinions->listForReviewer($tenantId, $subjectType, $subjectId, $callerId);
        $names = $this->opinions->namesShown($tenantId, array_values(array_filter(array_column($rows, 'requested_by'))));
        $notes = [];
        foreach (array_unique(array_column($rows, 'route_id')) as $routeId) {
            $notes += $this->opinions->notesForRoute($routeId, $tenantId);
        }
        // Their own words, whatever was decided about them since.
        $theirs = static fn (array $row): array => OpinionParts::of(array_values(array_filter(
            $notes[$row['id']] ?? [],
            static fn (array $note): bool => $note['kind'] === RouteOpinionRepository::NOTE_ORIGINAL,
        )));

        return array_map(fn (array $row): array => [
            'id' => $row['id'],
            'route_id' => $row['route_id'],
            'status' => $row['closed_reason'] ?? 'waiting',
            'requested_by' => $row['requested_by'] !== null ? ($names[$row['requested_by']] ?? '') : '',
            'requested_at' => $row['requested_at'],
            'message' => $row['message'],
            'due_at' => $row['due_at'],
            'late' => $this->isLate($row),
            'answered_at' => $row['answered_at'],
            'text' => OpinionParts::whole($theirs($row))['original'],
            'overall' => $row['overall'],
            'parts' => array_map(static fn (array $part): array => ['part' => $part['part'], 'title' => $part['title'], 'text' => $part['original']], $theirs($row)),
        ], $rows);
    }

    /**
     * Whether a person reads a subject only as a reviewer: they were asked for
     * an opinion and no step ever reached them. Such a person never sees the
     * trail, whatever else they may read in the workspace.
     */
    public function isOnlyReviewer(int $tenantId, string $subjectType, int $subjectId, int $callerId): bool
    {
        return $this->opinions->listForReviewer($tenantId, $subjectType, $subjectId, $callerId) !== []
            && !$this->recipients->hasAnyOnSubject($tenantId, $subjectType, $subjectId, $callerId);
    }

    /**
     * The reminders and late notices that are due, each sent once. What one
     * person was asked in one go is one notice (WHIT-2173).
     *
     * @return array{reminded: int, late: int} requests, not notices
     */
    public function sweep(): array
    {
        $now = $this->now();
        $stamp = $now->format('Y-m-d H:i:s');
        $before = $now->modify('+' . self::REMIND_BEFORE_SECONDS . ' seconds')->format('Y-m-d H:i:s');
        $done = ['reminded' => 0, 'late' => 0];

        foreach (self::together($this->opinions->openDueBefore($before, $stamp, self::SWEEP_BATCH)) as $rows) {
            $row = $rows[0];
            $late = $this->isLate($row);
            if (!$late && $now->getTimestamp() < self::remindAt($row)) {
                continue;
            }
            try {
                // The claim and the notice stand or fall together.
                $done[$late ? 'late' : 'reminded'] += $this->transaction(function () use ($rows, $row, $late, $stamp): int {
                    $claimed = array_values(array_filter(array_column($rows, 'id'), fn (int $id): bool => $late
                        ? $this->opinions->claimLateNotice($row['tenant_id'], $id, $stamp)
                        : $this->opinions->claimReminder($row['tenant_id'], $id, $stamp)));
                    if ($claimed !== []) {
                        $this->deliver($row['tenant_id'], $claimed, $late ? OpinionNotifier::LATE : OpinionNotifier::REMINDER);
                    }

                    return count($claimed);
                });
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[opinions] a notice could not be sent; the next run tries again', $e);
            }
        }

        return $done;
    }

    /**
     * Requests to one person, by one person, made and due at the same times.
     *
     * @param list<array<string, mixed>> $rows the soonest due first
     * @return list<non-empty-list<array<string, mixed>>>
     */
    private static function together(array $rows): array
    {
        if (count($rows) >= self::SWEEP_BATCH) {
            // There are more. What is due last here may go on beyond it, so it waits for the next run, whole.
            $last = $rows[count($rows) - 1]['due_at'];
            $whole = array_values(array_filter($rows, static fn (array $row): bool => $row['due_at'] !== $last));
            $rows = $whole === [] ? $rows : $whole;
        }
        $groups = [];
        foreach ($rows as $row) {
            $groups[implode('|', [$row['tenant_id'], $row['reviewer_profile_id'], $row['requested_by'] ?? '', $row['requested_at'], $row['due_at']])][] = $row;
        }

        return array_values($groups);
    }

    /** @param array<string, mixed> $row */
    private static function remindAt(array $row): int
    {
        $utc = new DateTimeZone('UTC');
        $due = (new DateTimeImmutable((string) $row['due_at'], $utc))->getTimestamp();
        $asked = (new DateTimeImmutable((string) $row['requested_at'], $utc))->getTimestamp();

        return $due - min(self::REMIND_BEFORE_SECONDS, intdiv(max(0, $due - $asked), 2));
    }

    /** @param array<string, mixed> $row */
    private function isLate(array $row): bool
    {
        return $row['closed_at'] === null && $row['due_at'] <= $this->stamp();
    }

    /**
     * The people who may be asked at a step: holders of its role, without the
     * asker, the person who sent the form, or people the step leaves out.
     *
     * @param array<string, mixed> $route
     * @param OpinionStep $step
     * @return array<int, string> Name by profile.
     */
    private function eligible(int $tenantId, int $callerId, array $route, array $step, bool $includeAsked): array
    {
        $people = $this->opinions->holdersOfRole($tenantId, $step['opinion_role_id']);
        unset($people[$callerId]);

        $provider = $this->subjects->get((string) $route['subject_type']);
        $author = $provider?->author($tenantId, (int) $route['subject_id']);
        if ($author !== null) {
            unset($people[$author]);
        }
        if ($provider instanceof RouteSubjectPeopleInterface && $step['exclude_named_in'] !== []) {
            foreach ($provider->peopleNamedIn($tenantId, (int) $route['subject_id'], $step['exclude_named_in']) as $named) {
                unset($people[$named]);
            }
        }
        if (!$includeAsked) {
            foreach ($this->opinions->listForRoute((int) $route['id'], $tenantId) as $row) {
                if ($row['closed_at'] === null) {
                    unset($people[$row['reviewer_profile_id']]);
                }
            }
        }

        return $people;
    }

    /**
     * Why nobody can be asked (WHIT-1856), so the page can say what to do.
     *
     *  - `all_asked`: everybody has a request open already.
     *  - `left_out`: people hold the role, and all of them are the asker, the
     *    person who applied, or somebody the step leaves out.
     *  - `invited`: nobody holds it yet, and people were invited to it.
     *  - `no_holder`: nobody holds it and nobody was invited.
     *
     * @param array<string, mixed> $route
     * @param OpinionStep $step
     * @return array{reason: string, role: ?string, invited: int, invited_people: list<string>}
     */
    private function whyNobody(int $tenantId, int $callerId, array $route, array $step, bool $seesInvitations): array
    {
        $invited = $this->opinions->invitedToRole($tenantId, $step['opinion_role_id'], $this->stamp());

        return [
            'reason' => match (true) {
                $this->eligible($tenantId, $callerId, $route, $step, true) !== [] => 'all_asked',
                $this->opinions->holdersOfRole($tenantId, $step['opinion_role_id']) !== [] => 'left_out',
                $invited !== [] => 'invited',
                default => 'no_holder',
            },
            'role' => $this->opinions->roleName($tenantId, $step['opinion_role_id']),
            'invited' => count($invited),
            'invited_people' => $seesInvitations ? $invited : [],
        ];
    }

    /** The step the caller sent this on from, while they can still change what they sent (WHIT-1856). */
    private function sentStep(int $tenantId, int $callerId, int $routeId): ?int
    {
        $sent = $this->recipients->whereabouts()->sent($tenantId, $callerId, $routeId);

        return $sent !== null && $sent['can_change'] ? $sent['step_id'] : null;
    }

    /**
     * The step collecting opinions that the caller holds an open item at, their
     * own or that of somebody away who named them to act for them.
     *
     * @return OpinionStep|null
     */
    private function heldStep(int $tenantId, int $callerId, int $routeId): ?array
    {
        foreach ([$this->recipients->findOpenForProfile($tenantId, $routeId, $callerId), ...$this->recipients->coveredItems($tenantId, $routeId, $callerId)] as $item) {
            if ($item === null || $item['role'] !== RouteRecipientRepository::ROLE_STEP) {
                continue;
            }
            $step = $this->steps->findById((int) $item['step_id'], $tenantId);
            if ($step !== null && $step['opinion_role_id'] !== null) {
                return [
                    'id' => (int) $step['id'],
                    'opinion_role_id' => (int) $step['opinion_role_id'],
                    'opinion_days' => (int) $step['opinion_days'],
                    'exclude_named_in' => RouteStepExclusions::decode($step['exclude_named_in'] ?? null),
                ];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $route
     * @return OpinionStep
     *
     * @throws RoutingRejectedException
     */
    private function requireStep(int $tenantId, int $callerId, array $route, ?int $stepId): array
    {
        $step = $this->isAuthor($tenantId, $callerId, $route) ? null : $this->heldStep($tenantId, $callerId, (int) $route['id']);
        if ($step === null || ($stepId !== null && $step['id'] !== $stepId)) {
            throw RoutingRejectedException::because('Only the person holding this now can do that. It may have moved on.', ['code' => 'not_with_you']);
        }

        return $step;
    }

    /**
     * An opinion the caller may read as a coordinator, else null.
     *
     * @return array<string, mixed>|null
     */
    private function readable(int $tenantId, int $callerId, int $opinionId): ?array
    {
        $opinion = $this->opinions->findById($opinionId, $tenantId);
        $route = $opinion === null ? null : $this->route($tenantId, $opinion['route_id']);

        return $route !== null && $this->mayRead($tenantId, $callerId, $route) ? $opinion : null;
    }

    /** @param array<string, mixed> $route */
    private function mayRead(int $tenantId, int $callerId, array $route): bool
    {
        return !$this->isAuthor($tenantId, $callerId, $route)
            && ($this->opinions->heldOpinionStep($tenantId, (int) $route['id'], $callerId)
                || $this->heldStep($tenantId, $callerId, (int) $route['id']) !== null);
    }

    /** @param array<string, mixed> $route */
    private function isAuthor(int $tenantId, int $callerId, array $route): bool
    {
        return $this->subjects->get((string) $route['subject_type'])?->author($tenantId, (int) $route['subject_id']) === $callerId;
    }

    /**
     * A route opinions can be asked on: one that travels on a form submission.
     *
     * @return array<string, mixed>|null
     */
    private function route(int $tenantId, int $routeId): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);

        return $route !== null && $route['subject_type'] === FormSubmissionRouteSubject::TYPE ? $route : null;
    }

    /**
     * Run a change with the route held, so it never overlaps the act that passes
     * the item on.
     *
     * @template T
     * @param callable(array<string, mixed>): T $work
     * @return T
     *
     * @throws RoutingRejectedException
     */
    private function locked(int $tenantId, int $routeId, callable $work): mixed
    {
        return $this->transaction(function () use ($tenantId, $routeId, $work): mixed {
            $this->opinions->lockRoute($tenantId, $routeId);
            $route = $this->route($tenantId, $routeId);
            if ($route === null) {
                throw RoutingRejectedException::because('Opinions can only be asked for on a form somebody sent.', ['code' => 'opinions_on_forms']);
            }

            return $work($route);
        });
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transaction(callable $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();

            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Tell people about a change that has already happened: a failure never undoes it. */
    private function tell(int $tenantId, int $opinionId, string $type): void
    {
        try {
            $this->deliver($tenantId, [$opinionId], $type);
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[opinions] a notice could not be sent', $e);
        }
    }

    /**
     * The same about several, once for each reviewer.
     *
     * @param list<array{id: int, route_id: int, reviewer_profile_id: int}> $requests
     */
    private function tellEach(int $tenantId, array $requests, string $type): void
    {
        $by = [];
        foreach ($requests as $one) {
            $by[$one['reviewer_profile_id']][] = $one['id'];
        }
        foreach ($by as $ids) {
            try {
                $this->deliver($tenantId, $ids, $type);
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[opinions] a notice could not be sent', $e);
            }
        }
    }

    /**
     * Tell whoever has to hear about these requests to one reviewer. On the easy
     * review pages several are one notice and one email (WHIT-2173).
     *
     * @param non-empty-list<int> $opinionIds
     */
    private function deliver(int $tenantId, array $opinionIds, string $type): void
    {
        if ($this->notifier === null) {
            return;
        }
        $asReviewer = in_array($type, [OpinionNotifier::REQUESTED, OpinionNotifier::REMINDER, OpinionNotifier::CANCELLED], true);
        $easy = [];
        $notices = [];
        $reviewer = null;
        foreach ($opinionIds as $opinionId) {
            $opinion = $this->opinions->findById($opinionId, $tenantId);
            $route = $opinion === null ? null : $this->routes->findById($opinion['route_id'], $tenantId);
            if ($opinion === null || $route === null) {
                continue;
            }
            $about = $this->about($tenantId, $opinion, $route);
            // WHIT-1871: on the easy review pages the reviewer has emails of their own.
            if ($this->easy($tenantId, $route)) {
                $reviewer = $opinion['reviewer_profile_id'];
                $about['form'] = $this->formOf($tenantId, $route);
                $easy[] = $about;
                foreach ($this->toldOf($tenantId, $opinion, $type) as $profileId) {
                    $notices[$profileId][] = $about;
                }
                continue;
            }
            foreach ($this->toldOf($tenantId, $opinion, $type) as $profileId) {
                $this->notifier->notify($type, $tenantId, $profileId, $about);
            }
        }
        foreach ($notices as $profileId => $abouts) {
            $this->notifier->notify($type, $tenantId, $profileId, self::asOne($abouts), !$asReviewer, $type === OpinionNotifier::LATE);
        }
        if ($reviewer !== null && $easy !== [] && in_array($type, [OpinionNotifier::REQUESTED, OpinionNotifier::REMINDER, OpinionNotifier::LATE], true)) {
            $language = ReaderLanguage::of($this->db, $reviewer);
            if ($type === OpinionNotifier::LATE) {
                $this->notifier->overdue($tenantId, $reviewer, self::asOne($easy), $language);
            } else {
                $this->notifier->emailReviewer($tenantId, $reviewer, $type, self::asOne($easy), $language);
            }
        }
    }

    /**
     * @param non-empty-list<About> $abouts
     * @return About
     */
    private static function asOne(array $abouts): array
    {
        return count($abouts) === 1 ? $abouts[0] : ['several' => count($abouts)] + $abouts[0];
    }

    /**
     * Who hears of it: the reviewer, or for an answer and a late one whoever waits for it.
     *
     * @param array<string, mixed> $opinion
     * @return list<int>
     */
    private function toldOf(int $tenantId, array $opinion, string $type): array
    {
        if ($type !== OpinionNotifier::ANSWERED && $type !== OpinionNotifier::LATE) {
            return [$opinion['reviewer_profile_id']];
        }
        // Who asked, while they still hold it; otherwise whoever holds it now.
        $holders = $this->opinions->openHolders($tenantId, $opinion['route_id'], $opinion['step_id']);
        $to = in_array($opinion['requested_by'], $holders, true) ? [(int) $opinion['requested_by']] : $holders;
        // WHIT-2104: while they are away it is on their stand-in's list, so the stand-in hears too.
        foreach ($to as $holder) {
            $to[] = $this->recipients->standInFor($tenantId, $opinion['step_id'], $holder);
        }

        return array_values(array_unique(array_filter($to, static fn (?int $id): bool => $id !== null && $id !== $opinion['reviewer_profile_id'])));
    }

    /**
     * @param array<string, mixed> $opinion
     * @param array<string, mixed> $route
     * @return About
     */
    private function about(int $tenantId, array $opinion, array $route): array
    {
        $names = $this->opinions->names($tenantId, array_values(array_filter([$opinion['reviewer_profile_id'], $opinion['requested_by']])));

        return [
            'opinion_id' => $opinion['id'],
            'route_id' => $opinion['route_id'],
            'subject_type' => (string) $route['subject_type'],
            'subject_id' => (int) $route['subject_id'],
            'title' => $this->titleOf($tenantId, $route),
            'title_ar' => $this->titleOf($tenantId, $route, true),
            'due_at' => $opinion['due_at'],
            'reviewer' => $names[$opinion['reviewer_profile_id']] ?? '',
            'requested_by' => $names[(int) $opinion['requested_by']] ?? '',
            'message' => $opinion['message'],
        ];
    }

    /**
     * WHIT-1856: which application, by its own title. Never who applied: a
     * reviewer reads that on the form, when the form says it.
     *
     * @param array<string, mixed> $route
     */
    private function titleOf(int $tenantId, array $route, bool $arabic = false): string
    {
        $study = null;
        $title = trim((string) $route['title']);
        if ($route['subject_type'] === FormSubmissionRouteSubject::TYPE) {
            $names = new SubmissionNames($this->db);
            $id = (int) $route['subject_id'];
            $study = $names->of($tenantId, $id)['title'];
            if ($arabic) {
                $title = SubmissionNames::inArabic($title, $names->forms($tenantId, [$id])[$id] ?? []);
            }
        }

        return $study === null || $title === '' ? ($study ?? $title) : "{$title}: {$study}";
    }

    /** Who did what, for the audit record. The words themselves stay with the opinion. */
    private function record(int $tenantId, int $actorId, string $action, int $opinionId): void
    {
        $opinion = $this->opinions->findById($opinionId, $tenantId);
        $this->audit?->record($action, [
            'tenant_id' => $tenantId,
            'target_type' => 'route_opinion',
            'target_id' => $opinionId,
            'metadata' => [
                'profile_id' => $actorId,
                'route_id' => $opinion['route_id'] ?? null,
                'reviewer_profile_id' => $opinion['reviewer_profile_id'] ?? null,
            ],
        ]);
    }

    /** @throws RoutingRejectedException */
    private static function text(?string $value, string $what, bool $required): ?string
    {
        $value = trim((string) $value);
        if ($value === '' && $required) {
            throw RoutingRejectedException::because($what . ' needs some text.', ['code' => 'text_empty']);
        }
        if (mb_strlen($value) > self::MAX_TEXT) {
            throw RoutingRejectedException::because($what . ' can have at most ' . self::MAX_TEXT . ' characters.', ['code' => 'text_long', 'limit' => self::MAX_TEXT]);
        }

        return $value === '' ? null : $value;
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
    }

    private function stamp(): string
    {
        return $this->now()->format('Y-m-d H:i:s');
    }
}
