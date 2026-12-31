<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use InvalidArgumentException;
use PDO;
use Throwable;
use Whity\Core\Audience\ActiveMemberFilter;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Numbering\DocumentNumbering;
use Whity\Core\Document\Signing\CompanyStampRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Ou\PrimaryMembershipOu;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Routing\ResolvedRecipient;
use Whity\Sdk\Routing\RoutingRuleContext;

/**
 * The routing ENGINE (#947 item 3): the one place a route is issued and the one
 * place a recipient's act is applied.
 *
 * Everything else in this namespace stores or reads. This class is where the
 * three semantics #947 names are actually enforced, so they are worth stating
 * against the code that does it:
 *
 *  1. A STEP NAMES A RULE, NEVER A PERSON. {@see resolveStep()} calls the
 *     registered resolver at the moment the step is REACHED — at issue for the
 *     first, and again per acting recipient thereafter. Nothing anywhere stores
 *     who a step will reach, because {@see RouteStepRepository} has no column
 *     for it.
 *
 *  2. DISTRIBUTION FANS OUT, IT DOES NOT BLOCK. {@see act()} resolves the next
 *     step from the ACTOR's own position and links the new rows to the actor's
 *     row through `parent_recipient_id`. There is no step-completion check
 *     anywhere in this class — not "are all step-2 recipients done", not a
 *     counter, not a barrier — because there is no row that could hold one.
 *     Each chain advances on its own.
 *
 *  3. THE TRAIL IS APPEND-ONLY, with no footnote. Every state change here
 *     RESOLVES first (a pure read), then appends one event carrying everything
 *     it will ever say — including the destination unit — then opens the
 *     recipient rows that point AT that event. So the trail is written by
 *     INSERT and by nothing else: {@see RouteEventRepository} offers no update
 *     and no delete, and this class issues none either. A correction is
 *     {@see RouteAction::NOTED}, a new row beside the old one.
 *
 * ONE TRAIL, ONE BROADCAST
 * ------------------------
 * Every appended event is also dispatched through
 * {@see HookManager::dispatchAsync()}, which persists it to `domain_events` and
 * the outbox relay (migration 066). #947 notes that documents emit nothing into
 * the spine today; this closes that without moving the system of record.
 *
 * The two cannot disagree, because the emission is DERIVED from the insert, in
 * the same call, in ONE DIRECTION: trail to spine, never spine to trail. That
 * is not two audit trails — it is one trail and one broadcast, and only one of
 * them is ever read as authoritative. Migration 112's docblock carries the full
 * argument for why the trail itself is a dedicated table.
 *
 * The dispatch happens AFTER the commit, deliberately. `dispatchAsync` is
 * documented as non-critical and swallows its own persistence failures, but a
 * listener registered by a plugin runs synchronously inside it, and a listener
 * that throws inside our transaction would roll back a routing act that had
 * already succeeded. A broadcast that is lost is a missed notification; a
 * routing act rolled back by somebody else's listener is a document a person was
 * told they had forwarded and has not.
 *
 * A RESOLVER CANNOT ESCAPE ITS TENANT
 * -----------------------------------
 * A resolver — core's or a plugin's — returns {@see ResolvedRecipient} objects
 * and writes nothing. {@see ActiveMemberFilter::apply()} then intersects that
 * answer with the ACTIVE MEMBERSHIPS of the route's own tenant before a single
 * row is inserted. So a buggy or hostile resolver cannot place a document in
 * another tenant's inbox, and the check lives in the HOST rather than being a
 * rule every resolver author has to remember.
 *
 * That filter was private to this class until #999, which gave it a second
 * caller — a named user group resolving the same kinds outside routing. It moved
 * out rather than being written twice: a security boundary with two copies has
 * one copy nobody is watching.
 *
 * APPROVAL IS A DISTINCT ACT (#1014)
 * ----------------------------------
 * A step may be a GATE. On one, the only answer is `acknowledged` carrying a
 * VERDICT ({@see RouteVerdict}), and where the document goes next is derived
 * here — from the verdict, the step's edges and the QUORUM — rather than chosen
 * by the person answering. Three things are worth stating against the code:
 *
 *  a. THE VERDICT IS A SECOND COLUMN, NOT TWO MORE VERBS. Migration 119 carries
 *     the full argument; the short form is that under a quorum the same verdict
 *     has different routing effects, so it cannot be a member of a vocabulary
 *     whose defining property is that the verb determines the effect.
 *
 *  b. REJECTION DOES NOT INHERIT APPROVAL'S DESTINATION. {@see nextForVerdict()}
 *     is the whole of #1014: an approval with no edge continues to the next
 *     ordinal, a rejection with no edge goes NOWHERE, and no code path anywhere
 *     lets a rejection fall through to the step an approval would have opened.
 *
 *  c. THE QUORUM IS A BARRIER, AND IT IS THE ONLY ONE. Migration 112 refuses
 *     step-level completion state and argues at length against barriers, which is
 *     right for CIRCULATION and is exactly what SIGN-OFF is. The reconciliation
 *     is that nothing is stored: {@see decide()} counts the cohort out of the
 *     append-only trail and the recipient rows at the moment of each act, so
 *     there is still no counter, no `steps.completed_at` and no aggregate any
 *     chain could be held by. Two chains reaching one step decide separately.
 *
 * A STEP CAN BE SATISFIED BY DELIVERY (#1054)
 * -------------------------------------------
 * Every verb in {@see RouteAction} is an ACTOR-DRIVEN transition, so until now
 * there was no way to model the last stage of a circular: *put this in every
 * instructor's mailbox; nobody downstream is being asked for anything*. Authored
 * as an ordinary step it left every one of those people holding an open
 * recipient row for ever — a permanent phantom item in "Awaiting me" and in the
 * #881 inbox that no act could clear, because there was no act to make.
 *
 * A step now declares {@see RouteSatisfaction} (migration 125), and three things
 * about the implementation are worth stating against the code:
 *
 *  a. THE CLOSE APPENDS NOTHING AND CLAIMS NOTHING. {@see openChain()} closes a
 *     delivery step's rows by naming THE EVENT THAT CREATED THEM. No sixth verb
 *     was added — widening the trail's inline CHECK is impossible on SQLite, and
 *     spelling a system close as `noted` would make an append-only audit log
 *     assert that a person did something they did not. The people told appear in
 *     the trail as ACTORS nowhere, because they were not.
 *
 *  b. THE DOCUMENT DOES NOT STOP THERE. Nobody at a delivery step will forward
 *     it, so {@see planChain()} walks on to the next ordinal in the same act,
 *     resolved from the same actor. A version that closed the rows and stopped
 *     would turn a mid-route delivery step into a silent dead end that every
 *     screen renders as a document travelling normally.
 *
 *  c. IT CAN NEVER BE A GATE. A quorum counts the rows one act opened, and here
 *     they are closed the instant they exist. {@see validateSteps()} refuses the
 *     pair at authoring time rather than storing a step that looks like an
 *     approval and can never be given one.
 *
 * WHAT THE STEP DOES NOT SAY IS THE CHANNEL. `satisfied_by` is the route
 * DESIGN's business; e-mail versus in-app versus SMS is the operator's, and it
 * resolves through `documents.routing_notification_channels` and each profile's
 * own notification preferences. {@see \Whity\Core\Document\Routing\RoutingNotifications}
 * is the subscriber that turns a routing broadcast into notifications, and it is
 * a SUBSCRIBER rather than a call from this class on purpose: the engine's job
 * ends when the trail and the rows are right.
 *
 * CEILINGS ARE SETTINGS, AND EXCEEDING ONE IS A REFUSAL
 * ----------------------------------------------------
 * `documents.routing_max_steps` and `documents.routing_max_recipients_per_step`
 * resolve per-tenant, then global, then the registry default — never hardcoded.
 * Exceeding either is a 422 that NAMES the number, not a truncation: silently
 * delivering to the first 500 of 900 people is the stored-recipient-list
 * failure wearing a different hat, and it would report success.
 */
final class DocumentRouter
{
    private readonly DocumentNumbering $numbering;

    /**
     * WHIT-922: the signature record to write inside the act that signs, set
     * only for the length of one {@see sign()} call. A `signed` act made any
     * other way is refused, so a signature can never be recorded without the
     * consent, the drawn signature and the second factor the signing service
     * checks.
     *
     * @var (\Closure(array<string, mixed>, array<string, mixed>): void)|null
     */
    private ?\Closure $signatureWriter = null;

    /**
     * WHIT-922: the version and hash the signer was shown, for the length of
     * one {@see sign()} call. Checked again inside the act's transaction.
     *
     * @var array{version: int, content_hash: string}|null
     */
    private ?array $expectedSignVersion = null;

    /**
     * Merge map A3: the people the act in progress names at its step, by key
     * (the supervisor at pre-check). The next step's recusal is worked out
     * before the act's values are stored, so it reads them from here.
     *
     * @var array<string, int>
     */
    private array $namingNow = [];

    /** WHIT-1856: true while a next stage is only being looked at, so nothing is written. */
    private bool $previewing = false;

    private readonly RouteFinalisationRepository $finalisations;

    private readonly RouteStepValueRepository $stepValues;

    /** WHIT-1712: requests for an opinion end with the step they were made at. */
    private readonly RouteOpinionRepository $opinions;

    public function __construct(
        private readonly PDO $db,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteEdgeRepository $edges,
        private readonly RoutingRuleRegistry $rules,
        private readonly SettingsService $settings,
        private readonly ?HookManager $hooks = null,
        // WHIT-919: optional so every existing construction keeps working. Without
        // them a route still runs; it simply cannot be sent back to an author and
        // records no subject versions.
        private readonly ?RouteSubjectRegistry $subjects = null,
        private readonly ?RouteSubjectVersionRepository $versions = null,
        // WHIT-921: makes a route's final document. Without it a route cannot
        // have a finalise step, exactly as on an install with no render service.
        private readonly ?RouteFinaliseService $finaliser = null,
    ) {
        $this->numbering = new DocumentNumbering($db);
        $this->finalisations = new RouteFinalisationRepository($db);
        $this->stepValues = new RouteStepValueRepository($db);
        $this->opinions = new RouteOpinionRepository($db);
    }

    /**
     * Issue a route on a document: create it, its ordered steps, the `issued`
     * trail event, and the first step's recipients — all in one transaction.
     *
     * A route is created COMPLETE. There is no draft state to fill in later, for
     * the reason {@see RouteRepository} records: an authoring state would
     * reintroduce the lifecycle column migration 108 refused, sitting beside an
     * append-only trail and free to disagree with it.
     *
     * Every step is validated BEFORE anything is written, so an author fixing a
     * five-step route is told which step is wrong rather than watching a
     * half-built route appear.
     *
     * @param array<string, mixed>       $document A normalized `documents` row.
     * @param list<array<string, mixed>> $steps    Declared steps in order:
     *        `rule_kind`, optional `rule_config`, optional `label`, #1014's
     *        optional `decision` / `decision_quorum` / `on_approved` /
     *        `on_rejected`, and #1054's optional `satisfied_by`. The two edge
     *        fields name a target by its 1-BASED POSITION in this list, because
     *        ids do not exist until the steps are written and a position is the
     *        only handle an author has while composing.
     * @param ?int    $templateId   #1031: the route TEMPLATE this step list was
     *        converted from, or null for a route composed by hand. Recorded, not
     *        consulted — nothing downstream reads back through it, which is what
     *        makes the instance a snapshot rather than a view of a live design.
     * @param ?string $templateName The design's name AT THE MOMENT OF ISSUE, so a
     *        deleted design still reads correctly in the trail.
     *
     * @return array{route: array<string, mixed>, steps: list<array<string, mixed>>,
     *               edges: list<array<string, mixed>>, resolved: int, delivered: int}
     *
     * @throws RoutingRejectedException When the request is not acceptable (422).
     */
    public function issue(
        int $tenantId,
        ?int $actorId,
        array $document,
        string $title,
        array $steps,
        ?int $templateId = null,
        ?string $templateName = null,
    ): array {
        $documentId = (int) $document['id'];

        return $this->issueOnSubject(
            $tenantId,
            $actorId,
            DocumentRouteSubject::TYPE,
            $documentId,
            $documentId,
            $title,
            $steps,
            $templateId,
            $templateName,
        );
    }

    /**
     * Issue a route on any subject (WHIT-920, #1724): a document, or a subject
     * that has no document yet, such as a form submission. Everything
     * {@see issue()} says holds; the only difference is what the route travels
     * on. `$documentId` is the subject's document when it has one, and null
     * otherwise: the route's trail and items then carry no document, and are
     * read through the subject.
     *
     * @param list<array<string, mixed>> $steps See {@see issue()}.
     *
     * @return array{route: array<string, mixed>, steps: list<array<string, mixed>>,
     *               edges: list<array<string, mixed>>, resolved: int, delivered: int}
     *
     * @throws RoutingRejectedException When the request is not acceptable (422).
     */
    public function issueOnSubject(
        int $tenantId,
        ?int $actorId,
        string $subjectType,
        int $subjectId,
        ?int $documentId,
        string $title,
        array $steps,
        ?int $templateId = null,
        ?string $templateName = null,
        ?RouteReplacement $replaces = null,
    ): array {
        $declared = $this->validateSteps($tenantId, $steps);
        $declared = $this->resolveFinalTemplate($tenantId, $declared, $subjectType, $subjectId);

        if ($documentId === null) {
            // A signature is made on a document (WHIT-922), and nobody could
            // answer this step, so the route would never finish.
            foreach ($declared as $step) {
                if ($step['kind'] === RouteStepKind::SIGN || $step['kind'] === RouteStepKind::STAMP) {
                    throw RoutingRejectedException::because(
                        $step['kind'] === RouteStepKind::STAMP
                            ? 'A stamp step needs a document to stamp, and this route travels on a form submission.'
                            : 'A signing step needs a document to sign, and this route travels on a form submission.'
                    );
                }
            }
        }

        // The actor's unit, captured once and reused for the event and for the
        // first step's resolution — so "the unit this was raised from" and "the
        // unit the first rule scoped to" cannot differ within one request.
        $actorOuId = $actorId !== null
            ? PrimaryMembershipOu::forProfile($this->db, $tenantId, $actorId)
            : null;

        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

            $routeId = $this->routes->create(
                $tenantId,
                $documentId,
                $title,
                $actorId,
                $templateId,
                $templateName,
                $subjectType,
                $subjectId,
            );

            // WHIT-919: issuing is the subject's submit, so it records a version
            // (or reuses the current one when nothing changed since).
            $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, true);

            $stepIds = [];
            foreach ($declared as $i => $step) {
                $stepIds[] = $this->steps->create(
                    $tenantId,
                    $routeId,
                    $i + 1,
                    $step['rule_kind'],
                    $step['rule_config'],
                    $step['label'],
                    $step['decision'],
                    $step['decision_quorum'],
                    $step['satisfied_by'],
                    $step['allow_send_back'],
                    $step['kind'],
                    $step['sign_capacity'],
                    $step['sign_on_behalf_of'],
                    $step['final_template_id'],
                    inputs: $step['inputs'],
                    excludeNamedIn: $step['exclude_named_in'],
                    stampId: $step['stamp_id'] ?? null,
                    opinions: $step,
                );
            }

            // EDGES AFTER STEPS, because an edge names two step ids and neither
            // exists until its step is written. The author declared them by
            // POSITION — the only handle they have while composing, since ids are
            // minted here — and this is the one place the two spellings are
            // translated. {@see validateSteps()} has already checked every target
            // is in range, so an out-of-range index cannot reach this loop.
            foreach ($declared as $i => $step) {
                foreach (RouteVerdict::all() as $verdict) {
                    $target = $step['edges'][$verdict] ?? null;
                    if ($target === null) {
                        continue;
                    }
                    $this->edges->create($tenantId, $routeId, $stepIds[$i], $stepIds[$target - 1], $verdict);
                }
            }

            // RESOLVE FIRST, then append, then open the rows. Three steps in
            // that order, and the order is the whole reason this table needs no
            // update path:
            //
            //  - resolution is a pure READ, so it can happen before anything is
            //    written, which means the event can carry its destination unit
            //    from the start instead of being revised once the answer is in;
            //  - the event must exist before the recipient rows, because
            //    `created_by_event_id` is NOT NULL — the dependency has to run
            //    one way for an append-only table to be insertable at all,
            //    which is also why migration 112 puts no `recipient_id` on the
            //    event.
            //
            // A ceiling breach therefore refuses before the trail is touched, so
            // a rejected issue writes literally nothing rather than relying on a
            // rollback to undo an event it should not have appended.
            //
            // #1054: a CHAIN rather than a single step, because a delivery step
            // does not stop the document. If step 1 is one, its people are
            // resolved, told and closed, and the plan carries straight on to
            // step 2 — all still as a pure read, so the single event below can
            // be appended already knowing every unit it reached.
            $first = $this->steps->findById($stepIds[0], $tenantId);
            if ($first === null) {
                throw new \RuntimeException('The first step could not be read back for planning.');
            }
            $plan = $this->planChain($tenantId, $documentId, $routeId, $first, $actorId, $actorOuId);
            if ($replaces?->waitsForAuthor === null) {
                $this->assertSomebodyAt($tenantId, $routeId, $plan['stops']);
            }

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                'step_id' => $stepIds[0],
                // WHIT-1714: a moved route says who moved it, not that the sender sent it again.
                'actor_profile_id' => $replaces !== null ? $replaces->movedBy : $actorId,
                'action' => RouteAction::ISSUED,
                'from_ou_id' => $actorOuId,
                'to_ou_id' => $plan['destinationOuId'],
                'note' => null,
                // An `issued` is the engine's own act, not a person's answer, so
                // it never carries one.
                'verdict' => null,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
            ]);

            if ($replaces?->waitsForAuthor !== null) {
                $this->waitForAuthor($tenantId, $documentId, $routeId, $stepIds[0], $replaces->movedBy, $replaces->waitsForAuthor, $version);
                $outcome = ['resolved' => 0, 'delivered' => 0, 'recipients' => []];
            } else {
                $outcome = $this->openChain(
                    $tenantId,
                    $documentId,
                    $routeId,
                    $plan['stops'],
                    parentRecipientId: null,
                    eventId: $eventId,
                );
                $this->reachFinalise($tenantId, $routeId, $plan, $subjectType, $subjectId, $version);
            }

            $route = $this->routes->findById($routeId, $tenantId);
            $written = $this->steps->listForRoute($routeId, $tenantId);
            $writtenEdges = $this->edges->listForRoute($routeId, $tenantId);

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($route === null) {
            // Written and read back inside one transaction; a null here would
            // mean the row vanished between insert and read, which is not a
            // state this method can report meaningfully.
            throw new \RuntimeException('Route was issued but could not be read back.');
        }

        // WHIT-1714: moved by the office, so nobody is told and nothing is announced.
        if ($replaces !== null) {
            return [
                'route' => $route,
                'steps' => $written,
                'edges' => $writtenEdges,
                'resolved' => $outcome['resolved'],
                'delivered' => $outcome['delivered'],
            ];
        }

        $this->broadcast(Events::DOCUMENT_ROUTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            // The ROUTE's title, which defaults to the document's own. Carried so
            // a subscriber can name the thing in a notification without a second
            // query — and, more to the point, without one that could read a title
            // the document has since been given.
            'title' => $title,
            'action' => RouteAction::ISSUED,
            'actor_profile_id' => $actorId,
            // The trail entry this broadcast is ABOUT (#1032). Carried so a
            // listener that records something of its own can point back at the
            // exact act rather than correlating on a timestamp — an effect
            // attempt that can only say "this document sent mail at 14:02" is a
            // materially weaker record than one that says which approval caused
            // it. Additive: every existing listener reads the payload by key.
            'event_id' => $eventId,
            'step_count' => count($written),
            'delivered' => $outcome['delivered'],
            // WHO this act reached, and whether each of them is being ASKED for
            // anything (#1054). A notifier cannot work it out for itself: the
            // recipient rows of a delivery step are already closed by the time
            // any listener runs, so re-reading the open set would find nobody
            // and announce nothing to the very people the step existed to tell.
            'recipients' => $outcome['recipients'],
        ]);

        $this->announceIfCompleted($tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId);

        $this->finishFinalise($tenantId, $routeId, $ownTransaction);

        return [
            'route' => $route,
            'steps' => $written,
            // Read back rather than echoed from the request, so the caller sees
            // the edges as IDS - which is how they will read on every subsequent
            // GET, and how an editor addresses them.
            'edges' => $writtenEdges,
            // Both counts, deliberately. `resolved` is what the rule answered;
            // `delivered` is how many rows that became after de-duplication
            // against chains that already reached those people. Reporting only
            // the second would make an author think a rule found fewer people
            // than it did; reporting only the first would hide that some of them
            // already had the item.
            'resolved' => $outcome['resolved'],
            'delivered' => $outcome['delivered'],
        ];
    }

    /**
     * Open a moved route on its author's item (WHIT-1714): the old route was
     * waiting for their changes, so this one does too, and sending the form again
     * starts it at its first step.
     *
     * @param array{version: ?int, content_hash: ?string} $version
     */
    private function waitForAuthor(int $tenantId, ?int $documentId, int $routeId, int $stepId, ?int $movedBy, int $authorId, array $version): void
    {
        $eventId = $this->events->append($tenantId, $documentId, [
            'route_id' => $routeId,
            'step_id' => $stepId,
            'actor_profile_id' => $movedBy,
            'action' => RouteAction::SENT_BACK,
            'from_ou_id' => null,
            'to_ou_id' => null,
            // The note stays where it was written, on the old route.
            'note' => null,
            'verdict' => null,
            'to_author' => true,
            'resume_from' => RouteResume::START,
            'subject_version' => $version['version'],
            'content_hash' => $version['content_hash'],
        ]);
        $this->recipients->create($tenantId, [
            'document_id' => $documentId,
            'route_id' => $routeId,
            'step_id' => $stepId,
            'profile_id' => $authorId,
            'ou_id' => null,
            'parent_recipient_id' => null,
            'created_by_event_id' => $eventId,
            'role' => RouteRecipientRepository::ROLE_AUTHOR,
        ]);
    }

    /**
     * Apply a recipient's act to a route.
     *
     * `noted` is open to anyone who may see the document — the person best
     * placed to correct the record is often one who has already acted, and
     * their row is closed. The other three require an OPEN recipient row,
     * because being a recipient IS the authorization (migration 113): the route
     * named a rule, the rule resolved to them, and the engine wrote the row.
     *
     * A DECISION STEP (#1014) narrows what is available here, and the narrowing
     * is the feature. See {@see assertActMatchesStep()}: on a gate the only
     * answer is `acknowledged` CARRYING A VERDICT, `forwarded` is refused
     * outright, and where the document goes next is derived from the verdict, the
     * step's edges and the quorum rather than chosen by the person answering.
     *
     * @param array<string, mixed> $route   A normalized `document_routes` row.
     * @param string|null          $verdict `approved` / `rejected` on a decision
     *        step, null everywhere else. {@see RouteVerdict}.
     * @param array<string, string> $values WHIT-1016: what the step asks the
     *        person letting it through to fill in ({@see RouteStepInputs}). Only an
     *        approval, an acknowledgement or a forward carries values.
     * @param int|null $seen WHIT-1856: the route's `state` when the person read it.
     *        {@see RouteSeen}.
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: ?string}
     *
     * @throws RoutingRejectedException When the act is not available to this
     *         caller on this route (422).
     * @throws RouteVersionChangedException On a signature, when the current
     *         version is not the one the signer was shown (WHIT-922).
     */
    public function act(
        int $tenantId,
        int $actorId,
        array $route,
        string $action,
        ?string $note,
        ?string $verdict = null,
        ?string $resumeFrom = null,
        bool $toAuthor = false,
        array $values = [],
        ?int $seen = null,
    ): array {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $this->namingNow = [];

        $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

        // WHIT-1016: values go with letting the item through, never with
        // stopping it, so the value a route holds is one entered on the way on.
        $carriesValues = $verdict !== RouteVerdict::REJECTED
            && in_array($action, [RouteAction::FORWARDED, RouteAction::ACKNOWLEDGED, RouteAction::CHANGED], true);
        if ($values !== [] && !$carriesValues) {
            throw RoutingRejectedException::because(
                'Values are filled in when you approve or pass it on. Leave them out here.'
            );
        }

        if ($action === RouteAction::NOTED) {
            if ($verdict !== null) {
                throw RoutingRejectedException::because(
                    'A note carries no verdict. A remark on the trail decides nothing and moves nothing - '
                    . 'answer the step itself to approve or reject it.'
                );
            }

            return $this->appendNote($tenantId, $actorId, $route, $note, $toAuthor);
        }

        if ($verdict !== null && ($action === RouteAction::SENT_BACK || $action === RouteAction::RESUBMITTED)) {
            throw RoutingRejectedException::because(
                'Sending back and resubmitting carry no verdict. Approve or reject by answering the step itself.'
            );
        }
        if ($action === RouteAction::TAKEN_BACK) {
            if ($verdict !== null || $resumeFrom !== null) {
                throw RoutingRejectedException::because('Taking something back carries no decision of its own.');
            }

            return $this->takeBack($tenantId, $actorId, $route, $note);
        }
        if ($action === RouteAction::CHANGED || $action === RouteAction::RETURN_ASKED) {
            if ($verdict !== null || $resumeFrom !== null) {
                throw RoutingRejectedException::because('This moves nothing, so it carries no decision.');
            }

            return $action === RouteAction::CHANGED
                ? $this->changeSent($tenantId, $actorId, $route, $note, $values)
                : $this->askReturn($tenantId, $actorId, $route, $note);
        }
        if ($action === RouteAction::SENT_BACK) {
            return $this->sendBack($tenantId, $actorId, $route, $note, $resumeFrom ?? RouteResume::SENDER, $seen);
        }
        if ($action === RouteAction::RESUBMITTED) {
            return $this->resubmit($tenantId, $actorId, $route, $note);
        }
        if ($resumeFrom !== null) {
            throw RoutingRejectedException::because('Only a send-back says where the route resumes.');
        }

        // WHIT-922: signing and declining answer a `sign` step. Their verdict is
        // derived, never given: a signature counts as an approval under the
        // step's quorum and a decline as a rejection, so the quorum, the route's
        // ending and final numbering work exactly as on a decision step.
        // #1729: applying a company stamp answers a `stamp` step the same way.
        $sealed = $action === RouteAction::SIGNED || $action === RouteAction::STAMPED;
        $signAct = $sealed || $action === RouteAction::DECLINED;
        if ($signAct) {
            if ($verdict !== null) {
                throw RoutingRejectedException::because('Signing, stamping and declining carry no verdict of their own.');
            }
            if ($action === RouteAction::SIGNED && $this->signatureWriter === null) {
                throw RoutingRejectedException::because(
                    'A signature is made through signing, with your consent, your drawn signature and a second check.'
                );
            }
            if ($action === RouteAction::STAMPED && $this->signatureWriter === null) {
                throw RoutingRejectedException::because(
                    'A stamp is applied through stamping, by a holder of the stamp, with your consent and a second check.'
                );
            }
            if ($action === RouteAction::DECLINED && ($note === null || trim($note) === '')) {
                throw RoutingRejectedException::because('Say why you are declining to sign. The reason goes in the trail.', ['code' => 'why_decline']);
            }
        }

        if (!$signAct && !in_array($action, RouteAction::recipientActions(), true)) {
            // Unreachable through the API, which validates the vocabulary at the
            // boundary, and cheap insurance against an internal caller inventing
            // a verb the CHECK constraint would then refuse mid-write.
            throw RoutingRejectedException::because(
                "'{$action}' is not something a recipient can do; expected one of: "
                . implode(', ', RouteAction::recipientActions())
            );
        }

        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            // #2533: serialize concurrent acts on the same route before reading
            // recipient state, quorum counts, or planning next steps.
            $this->opinions->lockRoute($tenantId, $routeId);

        $recipient = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId);
        // Merge map A2: with no item of their own here, the actor may hold one
        // for someone who is away and named them to decide for them ("I'm
        // away", approvals). Their answer counts as that person's on the step
        // and the trail says whom they acted for.
        $onBehalfOf = null;
        if ($recipient === null) {
            $recipient = $this->coveredItem($tenantId, $routeId, $actorId);
            $onBehalfOf = $recipient !== null ? (int) $recipient['profile_id'] : null;
        }
        if ($recipient === null) {
            $decidedBy = $this->decidedByOther($tenantId, $routeId, $actorId);
            if ($decidedBy !== null) {
                // `first answer decides` (and any quorum met before you): your
                // item closed when someone else's answer settled the step.
                throw RoutingRejectedException::alreadyDecided($decidedBy);
            }
            if ($this->recipients->wasMovedFrom($tenantId, $routeId, $actorId)) {
                throw RoutingRejectedException::because('This was moved to somebody else, so nothing is needed from you.', ['code' => 'moved_away']);
            }
            if ($this->recipients->wasTakenBackFrom($tenantId, $routeId, $actorId)) {
                throw RoutingRejectedException::because(
                    'The person who sent this to you took it back, so nothing is needed from you.',
                    ['code' => 'taken_back']
                );
            }
            if ($this->recipients->ownRequestHeldBy($tenantId, $routeId, $actorId) !== null) {
                throw RoutingRejectedException::because(
                    'You sent this yourself, so you can\'t answer it for somebody who is away. It waits for them until they are back.',
                    ['code' => 'own_sent']
                );
            }
            throw RoutingRejectedException::because(
                'You have no open item on this route. An item you have already acted on cannot be acted on '
                . 'again — add a note instead, which appends to the trail without changing what happened.',
                ['code' => 'nothing_open']
            );
        }
        if ($onBehalfOf !== null && $signAct) {
            // A signature is the signer's own. It waits for them.
            throw RoutingRejectedException::because(
                'Only the person it is for can sign this. It waits for them until they are back.',
                ['code' => 'only_signer']
            );
        }
        if ($onBehalfOf !== null && $this->answeredHandedOn($tenantId, $recipient, $actorId)) {
            throw RoutingRejectedException::because(
                'You already answered this step yourself, so you can’t answer it again for somebody else.',
                ['code' => 'answered_yourself']
            );
        }
        if ($recipient['role'] === RouteRecipientRepository::ROLE_AUTHOR) {
            throw RoutingRejectedException::because(
                'This was sent back to you for changes. Resubmit it when it is ready.',
                ['code' => 'sent_back_to_you']
            );
        }

        (new RouteSeen($this->db))->assertCurrent($tenantId, $routeId, $actorId, (int) $recipient['created_by_event_id'], $seen);

        $step = $this->steps->findById((int) $recipient['step_id'], $tenantId);
        if ($step === null) {
            throw new \RuntimeException('Recipient row names a step that could not be read.');
        }

        $this->assertActMatchesStep($step, $action, $verdict);

        // WHIT-1016: checked before anything is written, like the plan below.
        $entered = [];
        if ($carriesValues) {
            $entered = $this->acceptValues($tenantId, $step, $values);
            // Merge map A3: whoever is named here may be left out of the next step.
            foreach (RouteStepInputs::decode($step['inputs'] ?? []) as $input) {
                if ($input['type'] === RouteStepInputs::TYPE_PERSON && isset($entered[$input['key']])) {
                    $this->namingNow[$input['key']] = (int) $entered[$input['key']];
                }
            }
        }

        if ($signAct) {
            $verdict = $sealed ? RouteVerdict::APPROVED : RouteVerdict::REJECTED;
        }

        // WHIT-920: on a route with NO document (a form submission routed on
        // itself), a rejection is told to the applicant, so it needs its
        // reason, and the reason is marked for them. A route that still has a
        // document — every document route, and a submission route re-pointed by
        // migration 233 — behaves as it always did.
        $travelsWithoutDocument = $documentId === null;
        if ($verdict === RouteVerdict::REJECTED && $travelsWithoutDocument) {
            if ($note === null || trim($note) === '') {
                throw RoutingRejectedException::because(
                    'Say why it is not approved. The person who sent it sees the reason.',
                    ['code' => 'why_not_approved']
                );
            }
            $toAuthor = true;
        }

        // WHIT-919: the version this act is made on. Read, never recorded here:
        // only a submit or a resubmit makes a version.
        $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);
        if ($sealed && ($version['version'] === null || $version['content_hash'] === null)) {
            // A signature binds to the hash of one version; with none recorded
            // there is nothing to bind it to.
            throw RoutingRejectedException::because('This cannot be signed yet: its content has no recorded version.', ['code' => 'cannot_sign_yet']);
        }

        $next = null;
        $returnTo = null;
        // The verdict that RESOLVED this step's cohort, if this act resolved it.
        // Distinct from `$verdict`, which is only what THIS person said: under a
        // quorum of `all` the first two of three approvals decide nothing.
        $decided = null;

        if ($action === RouteAction::FORWARDED) {
            $next = $this->steps->findNext($routeId, $tenantId, (int) $step['position']);
            if ($next === null) {
                throw RoutingRejectedException::because(
                    'This is the last step of the route, so there is nothing to forward to. '
                    . 'Acknowledge it instead.',
                    ['code' => 'last_step']
                );
            }
        }

        if ($action === RouteAction::ACKNOWLEDGED && $verdict === null) {
            // WHIT-921: acknowledging the last step people act on ends the
            // chain, and when all that follows is the final document the route
            // goes on to make it: nobody could forward to a step nobody holds.
            $following = $this->steps->findNext($routeId, $tenantId, (int) $step['position']);
            if ($following !== null && self::isFinalise($following)) {
                $next = $following;
            } elseif ($following !== null && !RouteStepOpinions::mayAcknowledge($step)) {
                // WHIT-1712: acknowledging would finish the route here, with
                // everybody else's item closed and nobody left to decide.
                throw RoutingRejectedException::because(
                    RouteStepOpinions::PASS_ON,
                    ['code' => 'pass_it_on']
                );
            }
        }

        if ($verdict !== null) {
            // Counted BEFORE anything is written, with this person's answer
            // overlaid arithmetically onto their still-open row. That keeps the
            // whole computation a pure read, which is what lets the event be
            // appended already carrying its destination - the property that makes
            // the trail need no update path (see issue()).
            $decided = $this->decide($tenantId, $step, $recipient, $verdict);

            if ($decided !== null) {
                $next = $this->nextForVerdict($tenantId, $routeId, $step, $decided);
            }
        }

        if ($action === RouteAction::RETURNED) {
            $parentId = $recipient['parent_recipient_id'];
            if (!is_int($parentId)) {
                throw RoutingRejectedException::because(
                    'This item came from the first step of the route, so there is no earlier recipient to '
                    . 'return it to. Acknowledge it, or add a note explaining the problem.',
                    ['code' => 'first_step']
                );
            }
            $returnTo = $this->recipients->findById($parentId, $tenantId);
            if ($returnTo === null) {
                throw new \RuntimeException('Recipient row names a parent that could not be read.');
            }
            if ($returnTo['role'] === RouteRecipientRepository::ROLE_AUTHOR && !RouteStepOpinions::mayAcknowledge($step)) {
                // WHIT-1712: whoever sent it only gets it back with a note for
                // them, which `sent_back` asks for and this does not.
                throw RoutingRejectedException::because(RouteStepOpinions::PASS_ON, ['code' => 'pass_it_on']);
            }
        }

        // #1054: a CHAIN, not a single step. `planChain()` walks on past any
        // DELIVERY step it lands on — nobody there will forward the document, so
        // a delivery step that merely closed its own rows would silently strand
        // this chain. Every stop it collects is resolved from the SAME actor and
        // the SAME unit, because none of the people in between acted.
        $plan = $next !== null
            ? $this->planChain(
                $tenantId,
                $documentId,
                $routeId,
                $next,
                $actorId,
                // Resolved relative to the ACTOR, from the unit they were reached
                // through — not their primary membership. A person forwarding an
                // item that arrived via a committee is acting from that
                // committee, and substituting their home department would send
                // the next step somewhere nobody chose. This is semantic 2, in
                // one argument.
                $recipient['ou_id'],
            )
            : ['stops' => [], 'destinationOuId' => null, 'finalise' => null];
        $this->assertSomebodyAt($tenantId, $routeId, $plan['stops'], $decided);

        // WHIT-920 (A6): on a route with no document, a rejection that
        // draws no further path ENDS the route. Every item still open on it
        // closes with the rejection, so the applicant reads "Not approved" rather
        // than a route still running somewhere else.
        $endsRoute = $decided === RouteVerdict::REJECTED && $next === null && $travelsWithoutDocument;

            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

            if ($sealed) {
                // WHIT-922: read the version again inside the transaction, and
                // refuse unless it is the one the signer was shown. The event
                // and the signature record both carry what is read here.
                $version = $this->subjectVersion(
                    $tenantId,
                    (string) ($route['subject_type'] ?? DocumentRouteSubject::TYPE),
                    (int) ($route['subject_id'] ?? $documentId),
                    $actorId,
                    false,
                );
                $expected = $this->expectedSignVersion;
                if ($expected === null
                    || $version['version'] !== $expected['version']
                    || $version['content_hash'] === null
                    || !hash_equals($expected['content_hash'], $version['content_hash'])
                ) {
                    throw new RouteVersionChangedException(
                        'The content changed since you opened it. Read it again before signing.'
                    );
                }
            }

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                // The step the actor was acting AT, not the one they are sending
                // to: the fact recorded is "X, holding their step-2 assignment,
                // forwarded". The new rows carry the next step themselves.
                'step_id' => (int) $step['id'],
                'actor_profile_id' => $actorId,
                'action' => $action,
                'from_ou_id' => $recipient['ou_id'],
                // A `returned` has a single, known destination: the unit of the
                // person it goes back to. Every other act's destination comes
                // from the plan above — the single unit its recipients landed in,
                // or null when they span more than one.
                'to_ou_id' => $returnTo !== null ? $returnTo['ou_id'] : $plan['destinationOuId'],
                'note' => $note,
                // What this person DECIDED, which is not the same fact as what
                // the engine then did about it. Null on every act that decided
                // nothing. {@see RouteVerdict}.
                'verdict' => $verdict,
                'to_author' => $toAuthor,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
                'on_behalf_of_profile_id' => $onBehalfOf,
            ]);

            if (!$this->recipients->close($tenantId, (int) $recipient['id'], $eventId)) {
                throw RoutingRejectedException::because(
                    'You have no open item on this route. An item you have already acted on cannot be acted on '
                    . 'again — add a note instead, which appends to the trail without changing what happened.',
                    ['code' => 'nothing_open']
                );
            }

            // WHIT-1016: kept with the act that entered them, so the trail
            // event names who entered each value and when.
            $this->stepValues->record($tenantId, $routeId, (int) $step['id'], $eventId, $actorId, $entered);
            $this->namingNow = [];

            if ($decided !== null || ($verdict === null
                && (RouteStepOpinions::of($step)['first_act_closes'] || $this->doneForTheOthers($tenantId, $recipient)))) {
                // The step is settled, so the people still holding it are being
                // asked a question that now has an answer. Closing their rows
                // here is what stops a second approval firing the same edge and
                // opening the next step twice - and it takes finished work out of
                // an inbox that would otherwise never empty. They appear nowhere
                // in the trail as actors, because they did not act.
                $this->recipients->closeOutstandingCohort(
                    $tenantId,
                    $routeId,
                    (int) $step['id'],
                    (int) $recipient['created_by_event_id'],
                    $eventId,
                );
            }

            if ($endsRoute) {
                $this->recipients->closeOpenOnRoute($tenantId, $routeId, $eventId);
            }
            // WHIT-1712: an opinion nobody at the step waits for any more is not asked for.
            $this->opinions->closeOvertaken($tenantId, $routeId, $eventId);

            $outcome = ['resolved' => 0, 'delivered' => 0, 'recipients' => []];

            if ($plan['stops'] !== []) {
                $outcome = $this->openChain(
                    $tenantId,
                    $documentId,
                    $routeId,
                    $plan['stops'],
                    parentRecipientId: (int) $recipient['id'],
                    eventId: $eventId,
                );
            }
            $this->reachFinalise($tenantId, $routeId, $plan, $subjectType, $subjectId, $version);

            if ($returnTo !== null) {
                // A NEW row for the predecessor, never an un-closing of their old
                // one: clearing their `closed_by_event_id` would erase the fact
                // that they acted, and that is the trail's business. Migration
                // 112's partial unique index (open rows only) is what makes the
                // second row legal.
                $reopened = $this->recipients->create($tenantId, [
                    'document_id' => $documentId,
                    'route_id' => $routeId,
                    'step_id' => (int) $returnTo['step_id'],
                    'profile_id' => (int) $returnTo['profile_id'],
                    'ou_id' => $returnTo['ou_id'],
                    'parent_recipient_id' => (int) $recipient['id'],
                    'created_by_event_id' => $eventId,
                ]);
                $outcome = [
                    'resolved' => 1,
                    'delivered' => $reopened === null ? 0 : 1,
                    // The predecessor is getting an OPEN item back and is being
                    // asked to do something about it, so they are announced like
                    // any other person a step reached. Empty when the row was
                    // de-duplicated away: they already hold it, and telling
                    // somebody twice about one item is noise, not safety.
                    'recipients' => $reopened === null ? [] : [[
                        'recipient_id' => $reopened,
                        'profile_id' => (int) $returnTo['profile_id'],
                        'step_id' => (int) $returnTo['step_id'],
                        'satisfied_by' => RouteSatisfaction::ACT,
                    ]],
                ];
            }

            $event = $this->events->findById($eventId, $tenantId);

            // WHIT-922: the signature record, in the same transaction as the act
            // that signs, so neither can exist without the other.
            if ($sealed && $this->signatureWriter !== null && $event !== null) {
                ($this->signatureWriter)($event, $step);
            }

            // In this transaction: the approval and the number it earned commit together.
            $number = $this->numberOnFinalApproval($tenantId, $documentId, $routeId);
            // WHIT-1017: and what the subject itself earns, such as a reference.
            $this->subjectOnFinalApproval($tenantId, $subjectType, $subjectId, $routeId);
            // Merge map A4: and what it does when turned down.
            $this->subjectOnFinalRejection($tenantId, $subjectType, $subjectId, $routeId);

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        } finally {
            // One router serves many requests: whoever a refused act named must
            // not be left out of the next route.
            $this->namingNow = [];
        }

        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }

        if ($number !== null) {
            $this->broadcast(Events::DOCUMENT_NUMBERED, $tenantId, $documentId, [
                'number' => $number,
                'route_id' => $routeId,
                'actor_profile_id' => $actorId,
                // WHIT-921: the route's finalise step prints the number on the
                // final document, so nothing else should reprint it.
                'finalising' => $this->finalisations->findForRoute($tenantId, $routeId) !== null,
            ]);
        }

        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'title' => (string) $route['title'],
            'action' => $action,
            'actor_profile_id' => $actorId,
            // See issue(): the trail entry this broadcast is about (#1032).
            'event_id' => $eventId,
            'step_id' => (int) $step['id'],
            'delivered' => $outcome['delivered'],
            // Both, because they answer different questions and a listener has to
            // tell them apart: `verdict` is what this person said, `decided` is
            // what the STEP concluded - null while a quorum is still short. A
            // notifier watching only the first would announce a decision on the
            // first of three required approvals.
            'verdict' => $verdict,
            'decided' => $decided,
            // See issue(): who this act reached, and whether each of them is
            // being asked for anything.
            'recipients' => $outcome['recipients'],
        ]);

        if ($action === RouteAction::SIGNED) {
            $this->broadcastRoute(Events::ROUTE_SIGNED, $tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId, [
                'step_id' => (int) $step['id'],
            ]);
        }
        if ($action === RouteAction::STAMPED) {
            // #1729. Ids only, like `route.signed`; `stamp_id` is the stamp the step asked for.
            $this->broadcastRoute(Events::ROUTE_STAMPED, $tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId, [
                'step_id' => (int) $step['id'],
                'stamp_id' => isset($step['stamp_id']) ? (int) $step['stamp_id'] : null,
            ]);
        }
        // WHIT-1243: since WHIT-1140 the office records its answers on a form
        // submission at a route step, so this is where `submission.reviewed`
        // (SDK 1.94) fires: after the act committed, and only when it entered
        // values.
        if ($entered !== [] && $subjectType === \Whity\Core\Form\FormSubmissionRouteSubject::TYPE) {
            $this->announceSubmissionReviewed($tenantId, $subjectId, $actorId, $routeId, (int) $step['id'], $decided);
        }
        $this->announceIfCompleted($tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId);

        $this->finishFinalise($tenantId, $routeId, $ownTransaction);

        return [
            'event' => $event,
            'resolved' => $outcome['resolved'],
            'delivered' => $outcome['delivered'],
            'decided' => $decided,
        ];
    }

    /**
     * Sign the caller's open item on a `sign` step (WHIT-922, #1726).
     *
     * The only way a `signed` act is made. `$writeSignature` is called inside
     * the act's transaction with the appended trail event and the step, and
     * writes the signature record; if it throws, the act is rolled back with it.
     * The checks a signature needs (consent, drawn signature, second factor) are
     * the caller's: {@see \Whity\Core\Document\Signing\SigningService}.
     *
     * `$expectedVersion` and `$expectedContentHash` are the version the signer
     * was shown. They are checked inside the transaction, and a different
     * current version refuses the act ({@see RouteVersionChangedException}).
     *
     * @param array<string, mixed> $route
     * @param \Closure(array<string, mixed>, array<string, mixed>): void $writeSignature
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: ?string}
     *
     * @throws RoutingRejectedException
     * @throws RouteVersionChangedException
     */
    public function sign(
        int $tenantId,
        int $actorId,
        array $route,
        \Closure $writeSignature,
        int $expectedVersion,
        string $expectedContentHash,
        ?int $seen = null,
    ): array {
        $this->signatureWriter = $writeSignature;
        $this->expectedSignVersion = ['version' => $expectedVersion, 'content_hash' => $expectedContentHash];
        try {
            return $this->act($tenantId, $actorId, $route, RouteAction::SIGNED, null, seen: $seen);
        } finally {
            $this->signatureWriter = null;
            $this->expectedSignVersion = null;
        }
    }

    /**
     * Apply the company stamp on the caller's open item on a `stamp` step (#1729).
     *
     * The only way a `stamped` act is made, and the twin of {@see sign()}:
     * `$writeStamp` writes the sealed stamp record inside the act's transaction.
     * That the caller holds the stamp, consented and passed the second check is
     * the caller's to check: {@see \Whity\Core\Document\Signing\SigningService::stamp()}.
     *
     * @param array<string, mixed> $route
     * @param \Closure(array<string, mixed>, array<string, mixed>): void $writeStamp
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: ?string}
     *
     * @throws RoutingRejectedException
     * @throws RouteVersionChangedException
     */
    public function stamp(
        int $tenantId,
        int $actorId,
        array $route,
        \Closure $writeStamp,
        int $expectedVersion,
        string $expectedContentHash,
        ?int $seen = null,
    ): array {
        $this->signatureWriter = $writeStamp;
        $this->expectedSignVersion = ['version' => $expectedVersion, 'content_hash' => $expectedContentHash];
        try {
            return $this->act($tenantId, $actorId, $route, RouteAction::STAMPED, null, seen: $seen);
        } finally {
            $this->signatureWriter = null;
            $this->expectedSignVersion = null;
        }
    }

    /** What somebody reading this route now has seen (WHIT-1856). {@see RouteSeen}. */
    public function state(int $tenantId, int $routeId): int
    {
        return (new RouteSeen($this->db))->state($tenantId, $routeId);
    }

    /**
     * Send the subject back to its AUTHOR for changes (WHIT-919, #1723).
     *
     * Available to any person holding an open item on a step where people act,
     * unless the route design turned it off for that step. It needs a note for
     * the author, and the note always reaches them.
     *
     * It closes EVERY open item on the route, not only the sender's: on a
     * committee step one member's send-back goes at once, without a vote, and
     * nobody should go on acting on a version the author is about to change. It
     * then opens one item for the author. Earlier approvals stay in the trail;
     * nothing is undone.
     *
     * `$resumeFrom` is the sender's choice of where the route resumes when the
     * author resubmits: {@see RouteResume::SENDER} (this step, with its people
     * resolved again) or {@see RouteResume::START} (step 1).
     *
     * `returned` (one hop back to a colleague) is unchanged by any of this.
     *
     * @param array<string, mixed> $route
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     *
     * @throws RoutingRejectedException
     */
    public function sendBack(int $tenantId, int $actorId, array $route, ?string $note, string $resumeFrom, ?int $seen = null): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);

        $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

        if ($note === null || trim($note) === '') {
            throw RoutingRejectedException::because(
                'Say what needs to change. The note goes to the author with the item.',
                ['code' => 'what_to_change']
            );
        }
        if (!RouteResume::isValid($resumeFrom)) {
            throw RoutingRejectedException::because(
                "'resume_from' must be one of: " . implode(', ', RouteResume::all())
            );
        }

        $recipient = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId);
        if ($recipient === null || $recipient['role'] === RouteRecipientRepository::ROLE_AUTHOR) {
            throw RoutingRejectedException::because(
                'Only a person with an open item on this route can send it back.',
                ['code' => 'nothing_open']
            );
        }

        $step = $this->steps->findById((int) $recipient['step_id'], $tenantId);
        if ($step === null) {
            throw new \RuntimeException('Recipient row names a step that could not be read.');
        }
        if (($step['allow_send_back'] ?? true) !== true) {
            throw RoutingRejectedException::because(
                'This step cannot be sent back to the author. Return it to the previous person, or reject it.',
                ['code' => 'no_send_back']
            );
        }

        // WHIT-920: a route that has a document sends back to the document's
        // author, as it always did — including a submission route re-pointed by
        // migration 233. Only a route with no document asks its subject.
        $author = $this->sendsBackTo($tenantId, $route);
        if ($author === null) {
            throw RoutingRejectedException::because(
                'There is nobody to send this back to: whoever sent it did not sign in, or has no access here any more. '
                . 'Return it or reject it instead.',
                ['code' => 'nobody_to_send_back']
            );
        }

        $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);

        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            // WHIT-1712: an opinion being asked for or sent right now lands before this, or not at all.
            $this->opinions->lockRoute($tenantId, $routeId);
            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);
            // Read above without the route held: somebody may have decided or taken it back since.
            if (($this->recipients->findOpenForProfile($tenantId, $routeId, $actorId)['id'] ?? null) !== $recipient['id']) {
                throw RoutingRejectedException::because(
                    'This moved on while you had it open, so it was not sent back. Look at it again.',
                    ['code' => 'moved_on']
                );
            }
            (new RouteSeen($this->db))->assertCurrent($tenantId, $routeId, $actorId, (int) $recipient['created_by_event_id'], $seen);

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                // The step it was sent back FROM. A resubmit back to the sender
                // resumes here.
                'step_id' => (int) $step['id'],
                'actor_profile_id' => $actorId,
                'action' => RouteAction::SENT_BACK,
                'from_ou_id' => $recipient['ou_id'],
                'to_ou_id' => null,
                'note' => $note,
                'verdict' => null,
                'to_author' => true,
                'resume_from' => $resumeFrom,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
            ]);

            $this->recipients->closeOpenOnRoute($tenantId, $routeId, $eventId);
            $this->opinions->markUsed($tenantId, $routeId, (int) $step['id'], $eventId);

            $authorRowId = $this->recipients->create($tenantId, [
                'document_id' => $documentId,
                'route_id' => $routeId,
                'step_id' => (int) $step['id'],
                'profile_id' => $author,
                'ou_id' => null,
                'parent_recipient_id' => (int) $recipient['id'],
                'created_by_event_id' => $eventId,
                'role' => RouteRecipientRepository::ROLE_AUTHOR,
            ]);
            if ($authorRowId === null) {
                // Every open row on the route was closed a line above, so the
                // open-item index cannot have refused this one.
                throw new \RuntimeException('The author item could not be opened.');
            }

            $event = $this->events->findById($eventId, $tenantId);

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }

        $recipients = [[
            'recipient_id' => $authorRowId,
            'profile_id' => $author,
            'step_id' => (int) $step['id'],
            'satisfied_by' => RouteSatisfaction::ACT,
        ]];

        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'title' => (string) $route['title'],
            'action' => RouteAction::SENT_BACK,
            'actor_profile_id' => $actorId,
            'event_id' => $eventId,
            'step_id' => (int) $step['id'],
            'delivered' => 1,
            'verdict' => null,
            'decided' => null,
            'resume_from' => $resumeFrom,
            'recipients' => $recipients,
        ]);

        $this->broadcastRoute(Events::ROUTE_SENT_BACK, $tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId, [
            'step_id' => (int) $step['id'],
            'resume_from' => $resumeFrom,
        ]);

        return ['event' => $event, 'resolved' => 1, 'delivered' => 1, 'decided' => null];
    }

    /**
     * Who changes it when it is sent back: whoever sent it, or the person an
     * administrator gave it to instead, once they have sent it again (WHIT-2132).
     *
     * @param array<string, mixed> $route
     */
    public function sendsBackTo(int $tenantId, array $route): ?int
    {
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $again = $this->recipients->resubmittedBy($tenantId, (int) $route['id']);
        if ($again !== [] && $this->isActiveMember($tenantId, $again[0])) {
            return $again[0];
        }

        return $documentId !== null
            ? $this->subjects?->get(DocumentRouteSubject::TYPE)?->author($tenantId, $documentId)
            : $this->subjects?->get($subjectType)?->author($tenantId, $subjectId);
    }

    /**
     * The author resubmits after a send-back (WHIT-919, #1723).
     *
     * Records a new version of the subject (or keeps the current one when the
     * author changed nothing), closes the author's item and resumes the route
     * where the sender chose: the sending step, with its people resolved again,
     * or step 1. People are resolved from the author, as when the route was
     * first issued. Earlier approvals stand, and the trail shows the version
     * each was given on.
     *
     * @param array<string, mixed> $route
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     *
     * @throws RoutingRejectedException
     */
    public function resubmit(int $tenantId, int $actorId, array $route, ?string $note): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);

        $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

        $item = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId);
        if ($item === null || $item['role'] !== RouteRecipientRepository::ROLE_AUTHOR) {
            throw RoutingRejectedException::because(
                'Nothing on this route was sent back to you, so there is nothing to resubmit.',
                ['code' => 'nothing_to_resubmit']
            );
        }

        $sentBack = $this->events->findById((int) $item['created_by_event_id'], $tenantId);
        if ($sentBack === null || $sentBack['action'] !== RouteAction::SENT_BACK) {
            throw new \RuntimeException('An author item names an event that is not a send-back.');
        }

        $target = null;
        if (($sentBack['resume_from'] ?? RouteResume::SENDER) === RouteResume::START) {
            foreach ($this->steps->listForRoute($routeId, $tenantId) as $candidate) {
                if ((int) $candidate['position'] === 1) {
                    $target = $candidate;
                    break;
                }
            }
        } elseif ($sentBack['step_id'] !== null) {
            $target = $this->steps->findById((int) $sentBack['step_id'], $tenantId);
        }
        if ($target === null) {
            throw new \RuntimeException('The step this route resumes at could not be read.');
        }

        $actorOuId = PrimaryMembershipOu::forProfile($this->db, $tenantId, $actorId);
        $plan = $this->planChain($tenantId, $documentId, $routeId, $target, $actorId, $actorOuId);
        $this->assertSomebodyAt($tenantId, $routeId, $plan['stops']);

        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            // WHIT-1714: the office may be moving this form to another route right now.
            $this->opinions->lockRoute($tenantId, $routeId);
            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

            // Inside the transaction, so the version and the act that made it
            // commit together.
            $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, true);

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                // The step the route resumes at.
                'step_id' => (int) $target['id'],
                'actor_profile_id' => $actorId,
                'action' => RouteAction::RESUBMITTED,
                'from_ou_id' => $actorOuId,
                'to_ou_id' => $plan['destinationOuId'],
                'note' => $note !== null && trim($note) !== '' ? $note : null,
                'verdict' => null,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
            ]);

            if (!$this->recipients->close($tenantId, (int) $item['id'], $eventId)) {
                throw RoutingRejectedException::because('This form moved while you were changing it. Open it again and send it.', ['code' => 'moved_on']);
            }
            // Given to somebody else meanwhile, or taken over from somebody who is back (WHIT-2132): one answer is enough.
            $this->recipients->closeOpenOnRoute($tenantId, $routeId, $eventId);

            $outcome = $this->openChain(
                $tenantId,
                $documentId,
                $routeId,
                $plan['stops'],
                parentRecipientId: (int) $item['id'],
                eventId: $eventId,
            );
            $this->reachFinalise($tenantId, $routeId, $plan, $subjectType, $subjectId, $version);

            $event = $this->events->findById($eventId, $tenantId);

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }

        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'title' => (string) $route['title'],
            'action' => RouteAction::RESUBMITTED,
            'actor_profile_id' => $actorId,
            'event_id' => $eventId,
            'step_id' => (int) $target['id'],
            'delivered' => $outcome['delivered'],
            'verdict' => null,
            'decided' => null,
            'recipients' => $outcome['recipients'],
        ]);

        $this->broadcastRoute(Events::ROUTE_RESUBMITTED, $tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId, [
            'step_id' => (int) $target['id'],
        ]);
        $this->announceIfCompleted($tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId);

        $this->finishFinalise($tenantId, $routeId, $ownTransaction);

        return [
            'event' => $event,
            'resolved' => $outcome['resolved'],
            'delivered' => $outcome['delivered'],
            'decided' => null,
        ];
    }

    /**
     * Take back what was passed on (WHIT-1856), while nobody it reached has acted.
     *
     * An act like any other: it is ADDED to the trail, and the forward stays in
     * it. It closes the items the forward opened, and opens again what the
     * forward closed, as new items: the sender's, and their colleagues' where the
     * first to act settles it for all. {@see RouteWhereabouts} says when.
     *
     * The route is held for the whole of it, so it never crosses the next
     * person's own act: whoever comes second is told what happened.
     *
     * @param array<string, mixed> $route
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     *
     * @throws RoutingRejectedException
     */
    public function takeBack(int $tenantId, int $actorId, array $route, ?string $note): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);

        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $this->opinions->lockRoute($tenantId, $routeId);
            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);

            $sent = $this->recipients->whereabouts()->takeBack($tenantId, $actorId, $routeId);
            if (($sent === null || !$sent['can']) && $this->mayTakeBackStuck($tenantId, $actorId, $route)) {
                $event = $this->endStuck($tenantId, $actorId, $routeId, $documentId, $note);
                if ($ownTransaction) {
                    $this->db->commit();
                }
                $this->broadcastStill($tenantId, $route, $event, []);

                return ['event' => $event, 'resolved' => 0, 'delivered' => 0, 'decided' => null];
            }
            if ($sent === null) {
                throw RoutingRejectedException::because('Only the person who sent it on can take it back.', ['code' => 'not_the_sender']);
            }
            if (!$sent['can']) {
                throw RoutingRejectedException::because($sent['reason'] === 'acted'
                    ? sprintf(
                        '%s has already worked on this, so it can’t be taken back. Ask them to return it to you.',
                        $sent['by'] ?? 'The next person'
                    )
                    : 'This has already gone all the way through, so it can’t be taken back.', self::sinceSent($sent));
            }
            $forward = $this->events->findById($sent['event_id'], $tenantId);
            if ($forward === null) {
                throw new \RuntimeException('The act being taken back could not be read.');
            }
            $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                // The step it comes back to.
                'step_id' => $forward['step_id'],
                'actor_profile_id' => $actorId,
                'action' => RouteAction::TAKEN_BACK,
                'from_ou_id' => $forward['from_ou_id'],
                'to_ou_id' => null,
                'note' => $note !== null && trim($note) !== '' ? $note : null,
                'verdict' => null,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
                'on_behalf_of_profile_id' => $forward['on_behalf_of_profile_id'],
            ]);

            $takenFrom = $this->recipients->closeOpenedBy($tenantId, $routeId, (int) $forward['id'], $eventId);
            $reopened = 0;
            foreach ($this->recipients->listClosedBy($tenantId, $routeId, (int) $forward['id']) as $held) {
                // A new item, never the old one opened again: see `returned`.
                $opened = $this->recipients->create($tenantId, [
                    'document_id' => $documentId,
                    'route_id' => $routeId,
                    'step_id' => (int) $held['step_id'],
                    'profile_id' => (int) $held['profile_id'],
                    'ou_id' => $held['ou_id'],
                    // Whoever it came from before, so returning it still works.
                    'parent_recipient_id' => $held['parent_recipient_id'],
                    'created_by_event_id' => $eventId,
                ]);
                $reopened += $opened === null ? 0 : 1;
            }
            if ($reopened === 0) {
                throw new \RuntimeException('Taking it back opened no item for the person who sent it.');
            }

            $event = $this->events->findById($eventId, $tenantId);

            if ($ownTransaction) {
                $this->db->commit();
            }
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }

        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'title' => (string) $route['title'],
            'action' => RouteAction::TAKEN_BACK,
            'actor_profile_id' => $actorId,
            'event_id' => $eventId,
            // None: what a stage does when it is dealt with must not run again.
            'step_id' => null,
            'delivered' => $reopened,
            'verdict' => null,
            'decided' => null,
            // Nobody is asked for anything new, so nobody is told it waits for
            // them. The people it was taken from are told that.
            'recipients' => [],
            'taken_from' => $takenFrom,
        ]);

        return ['event' => $event, 'resolved' => $reopened, 'delivered' => $reopened, 'decided' => null];
    }

    /**
     * Whether this person sent a document that now waits for people who can't
     * answer any more, so they may take it back though it went further than their
     * own send (WHIT-2118). A form's sender withdraws the form itself, also when
     * it travels as the document it made: a form never reads as completed because
     * its route was ended.
     *
     * @param array<string, mixed> $route
     */
    public function mayTakeBackStuck(int $tenantId, int $actorId, array $route): bool
    {
        [$documentId, $subjectType] = self::routeSubject($route);

        return $documentId !== null && $subjectType === DocumentRouteSubject::TYPE
            && isset($route['created_by']) && (int) $route['created_by'] === $actorId
            && $this->recipients->isStuck($tenantId, (int) $route['id'])
            && !$this->madeByForm($tenantId, $documentId);
    }

    private function madeByForm(int $tenantId, int $documentId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM form_submissions WHERE tenant_id = :tenant_id AND document_id = :document_id LIMIT 1');
        $stmt->execute([':tenant_id' => $tenantId, ':document_id' => $documentId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * End a stuck route for the person who sent it. The document stands, and can
     * be sent again. Flagged as a withdrawal, so it never reads as finished.
     *
     * @return array<string, mixed>
     */
    private function endStuck(int $tenantId, int $actorId, int $routeId, ?int $documentId, ?string $note): array
    {
        $eventId = $this->events->append($tenantId, $documentId, [
            'route_id' => $routeId,
            'actor_profile_id' => $actorId,
            'action' => RouteAction::TAKEN_BACK,
            'note' => $note !== null && trim($note) !== '' ? $note : null,
            'withdrawal' => true,
        ]);
        $this->recipients->closeOpenOnRoute($tenantId, $routeId, $eventId);
        $this->opinions->closeOvertaken($tenantId, $routeId, $eventId);
        // Another branch may have reached the final document: it is not made any more.
        $this->finalisations->abandon($tenantId, $routeId, RouteFinaliser::REASON_WITHDRAWN);

        return $this->events->findById($eventId, $tenantId)
            ?? throw new \RuntimeException('Routing event was appended but could not be read back.');
    }

    /**
     * An administrator ends what was sent back to somebody who has no access any
     * more (WHIT-2132). A form is withdrawn by the caller's `$withdraw`, in the
     * same transaction; a document stands, and can be sent again.
     *
     * @param array<string, mixed> $route
     * @param \Closure(): bool $withdraw False when the form was withdrawn or decided meanwhile.
     *
     * @throws RoutingRejectedException
     */
    public function endSentBack(int $tenantId, int $actorId, array $route, string $reason, \Closure $withdraw): void
    {
        if (trim($reason) === '') {
            throw RoutingRejectedException::because('Say why you are ending it. The reason stays on record.', ['code' => 'why_end']);
        }
        $routeId = (int) $route['id'];
        [$documentId, $subjectType] = self::routeSubject($route);
        $form = $subjectType !== DocumentRouteSubject::TYPE;
        if (!$this->mayEndSentBack($tenantId, $route)) {
            throw RoutingRejectedException::because('Whoever has it can answer it now, so it can’t be ended here.', ['code' => 'can_be_answered']);
        }
        $event = $this->holdingRoute($tenantId, $route, function () use ($tenantId, $actorId, $route, $routeId, $documentId, $reason, $withdraw, $form): array {
            // Again with the route held: they may be back, or somebody may have it.
            if (!$this->mayEndSentBack($tenantId, $route)) {
                throw RoutingRejectedException::because('Whoever has it can answer it now, so it can’t be ended here.', ['code' => 'can_be_answered']);
            }
            if (!$form) {
                return $this->endStuck($tenantId, $actorId, $routeId, $documentId, trim($reason));
            }
            if (!$withdraw()) {
                throw RoutingRejectedException::because('It was already withdrawn. Open it again to see where it is.', ['code' => 'already_withdrawn']);
            }
            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                'actor_profile_id' => $actorId,
                'action' => RouteAction::NOTED,
                'note' => trim($reason),
                'withdrawal' => true,
            ]);
            $this->recipients->closeOpenOnRoute($tenantId, $routeId, $eventId);
            $this->opinions->closeOvertaken($tenantId, $routeId, $eventId);

            return $this->events->findById($eventId, $tenantId)
                ?? throw new \RuntimeException('Routing event was appended but could not be read back.');
        });
        $this->broadcastStill($tenantId, $route, $event, []);
    }

    /**
     * Only what waits for whoever sent it, while they can't answer. The document
     * a form made is left to the form.
     *
     * @param array<string, mixed> $route
     */
    public function mayEndSentBack(int $tenantId, array $route): bool
    {
        [$documentId, $subjectType] = self::routeSubject($route);
        $stuck = $this->recipients->stuckSteps($tenantId, (int) $route['id']);

        return $stuck !== [] && $stuck[0]['sent_back'] && $this->recipients->isStuck($tenantId, (int) $route['id'])
            && ($documentId === null || ($subjectType === DocumentRouteSubject::TYPE && !$this->madeByForm($tenantId, $documentId)));
    }

    /**
     * Ask a step's own rule again, because nobody it waits for can answer any
     * more (WHIT-2118). Whoever the rule names now is asked, by the same code
     * that starts a step; what was already decided at the step still counts.
     *
     * A step that names its people one by one stays with them: only an
     * administrator gives it to somebody else ({@see moveTo()}).
     *
     * Only {@see Jobs\WaitingForNobodyJob} calls this.
     *
     * @param array<string, mixed> $route
     * @return list<int> Who was asked. Empty when nothing changed.
     */
    public function askAgain(int $tenantId, array $route, int $stepId, int $cohortEventId): array
    {
        if ($this->subjects?->get(self::routeSubject($route)[1]) === null) {
            // Without its subject nobody knows who sent it, so an administrator decides.
            return [];
        }

        return $this->handOn($tenantId, $route, $stepId, $cohortEventId, null, null, function (array $step) use ($tenantId, $route, $cohortEventId): array {
            if ($step['rule_kind'] === RoutingRuleRegistry::KIND_EXPLICIT) {
                return [];
            }
            $routeId = (int) $route['id'];
            $opened = $this->recipients->openedStepAt($tenantId, $routeId, (int) $step['id'], $cohortEventId);
            $from = $opened === null ? null : $this->events->findById($opened, $tenantId);
            if ($from === null) {
                return [];
            }
            // An office that moved it to this route is not who the rule starts from.
            $origin = $from['action'] === RouteAction::ISSUED ? $route['created_by'] : $from['actor_profile_id'];
            // Who was left out when the step began stays on record as it was.
            $this->previewing = true;
            try {
                return $this->planStep(
                    $tenantId,
                    self::routeSubject($route)[0],
                    $routeId,
                    (int) $step['id'],
                    (int) $step['position'],
                    $origin !== null ? (int) $origin : null,
                    $from['from_ou_id'] !== null ? (int) $from['from_ou_id'] : null,
                )['members'];
            } finally {
                $this->previewing = false;
            }
        });
    }

    /**
     * An administrator gives a step nobody can answer to one person (WHIT-2118).
     * The caller checks that they may.
     *
     * @param array<string, mixed> $route
     *
     * @throws RoutingRejectedException
     */
    public function moveTo(int $tenantId, int $actorId, array $route, int $stepId, int $profileId, string $reason): void
    {
        if (trim($reason) === '') {
            throw RoutingRejectedException::because('Say why you are moving it. The reason stays on record.', ['code' => 'why_move']);
        }
        if (!$this->isMember($tenantId, $profileId)) {
            throw RoutingRejectedException::because('Choose somebody who works in this workspace.', ['code' => 'choose_somebody']);
        }
        $stuck = array_values(array_filter(
            $this->recipients->stuckSteps($tenantId, (int) $route['id']),
            static fn (array $one): bool => $one['step_id'] === $stepId,
        ));
        if ($stuck === []) {
            throw RoutingRejectedException::because('Somebody can answer this now, so it stays with them.', ['code' => 'can_be_answered']);
        }
        if ($stuck[0]['sent_back'] && in_array($profileId, $this->askedToDecide($tenantId, $route), true)) {
            throw RoutingRejectedException::because('This can’t go to them. Choose somebody else in this workspace, who is not asked to decide on it.', ['code' => 'not_them']);
        }
        $asked = [];
        // Two sends can wait at one step. Nobody holds two items there at once, so
        // the second goes on waiting, and is moved once the first is answered.
        foreach ($stuck as $one) {
            $asked = [...$asked, ...$this->handOn(
                $tenantId,
                $route,
                $stepId,
                $one['cohort_event_id'],
                $actorId,
                trim($reason),
                static fn (): array => [new ResolvedRecipient($profileId, null)],
            )];
        }
        if ($asked === []) {
            throw RoutingRejectedException::because($stuck[0]['sent_back']
                ? 'This can’t go to them. Choose somebody else in this workspace, who is not asked to decide on it.'
                : self::NOT_THEM, ['code' => 'not_them']);
        }
    }

    /**
     * Why what somebody sent can no longer be taken back or changed, for a screen to word (#3480).
     *
     * @param array<string, mixed> $sent
     * @return array<string, string>
     */
    private static function sinceSent(array $sent): array
    {
        if ($sent['reason'] !== 'acted') {
            return ['code' => 'all_the_way_through'];
        }

        return ['code' => 'worked_on'] + (is_string($sent['by'] ?? null) ? ['name' => $sent['by']] : []);
    }

    private const NOT_THEM = 'This can’t go to them. Choose somebody else in this workspace, who did not send it, does not stand in for whoever sent it, and has not dealt with it before.';

    /**
     * An administrator moves what one person still has to somebody else
     * (WHIT-2133). Only that person's place moves: what others answered stays,
     * and as many answers are needed as before. The caller checks that they may.
     *
     * @param array<string, mixed> $route
     *
     * @throws RoutingRejectedException
     */
    public function handOver(int $tenantId, int $actorId, array $route, int $recipientId, int $profileId, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw RoutingRejectedException::because('Say why you are moving it. The reason stays on record.', ['code' => 'why_move']);
        }
        if (!$this->isMember($tenantId, $profileId)) {
            throw RoutingRejectedException::because('Choose somebody who works in this workspace.', ['code' => 'choose_somebody']);
        }
        $routeId = (int) $route['id'];
        $done = $this->holdingRoute($tenantId, $route, function () use ($tenantId, $route, $routeId, $recipientId, $profileId, $actorId, $reason): array {
            // Read with the route held: an answer given just now wins.
            $current = $this->routes->findById($routeId, $tenantId);
            $item = $this->recipients->findById($recipientId, $tenantId);
            if ($current === null || ($current['superseded_by_route_id'] ?? null) !== null || $item === null
                || (int) $item['route_id'] !== $routeId || $item['role'] !== RouteRecipientRepository::ROLE_STEP
                || $item['closed_by_event_id'] !== null) {
                throw RoutingRejectedException::because('This was answered or moved just now, so nothing was changed.', ['code' => 'moved_on']);
            }
            $stepId = (int) $item['step_id'];
            if (!$this->mayBeGiven($tenantId, $route, $stepId, (int) $item['created_by_event_id'], $profileId)) {
                throw RoutingRejectedException::because(self::NOT_THEM, ['code' => 'not_them']);
            }
            $eventId = $this->recordHandedOn($tenantId, $route, $stepId, $actorId, $reason, false);
            $this->recipients->close($tenantId, $recipientId, $eventId);

            return [
                'event_id' => $eventId,
                'from' => (int) $item['profile_id'],
                'recipients' => [$this->giveItem($tenantId, $route, $item, $eventId, $profileId, null)],
            ];
        });
        $this->broadcastHandedOn($tenantId, $route, $actorId, $done);
    }

    /** Works here: a customer or a guest never takes over somebody else's step. */
    private function isMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' AND kind = 'member' LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /**
     * Whether this person can take over a step on this route: a member of the
     * workspace, never the sender, never whoever the step leaves out, never
     * somebody who had it or already answered it, for themselves or for somebody
     * they stand in for.
     *
     * @param array<string, mixed> $route
     * @param list<array<string, mixed>>|null $asked the places that count as having had it; null for all of them
     */
    public function mayTakeOver(int $tenantId, array $route, int $stepId, int $cohortEventId, int $profileId, ?array $asked = null): bool
    {
        $rows = $this->recipients->listCohort($tenantId, (int) $route['id'], $stepId, $cohortEventId);
        if (($rows[0]['role'] ?? null) === RouteRecipientRepository::ROLE_AUTHOR) {
            return $this->mayChangeInstead($tenantId, $route, $profileId);
        }

        // Moving it away is no answer, so whoever did that may still be asked (WHIT-2133).
        $answered = array_filter($rows, static fn (array $row): bool => $row['closing_action'] !== RouteAction::HANDED_ON);

        return !in_array($profileId, [...array_column($asked ?? $rows, 'profile_id'), ...array_column($answered, 'closing_actor')], true)
            && !in_array($profileId, $this->recipients->senders($tenantId, $route), true)
            && !$this->recipients->hasOpen($tenantId, (int) $route['id'], $stepId, $profileId)
            && !$this->recipients->leavesOut($tenantId, $stepId, $profileId)
            && ActiveMemberFilter::apply($this->db, $tenantId, [new ResolvedRecipient($profileId, null)]) !== [];
    }

    /**
     * Whoever the steps of this route name now, also those it has not reached
     * yet: they decide on it, so they never write it too (WHIT-2132).
     *
     * @param array<string, mixed> $route
     * @return list<int>
     */
    public function askedToDecide(int $tenantId, array $route): array
    {
        $out = [];
        $this->previewing = true;
        try {
            foreach ($this->steps->listForRoute((int) $route['id'], $tenantId) as $step) {
                if (RouteSatisfaction::isDelivery($step['satisfied_by'] ?? null)) {
                    continue;
                }
                try {
                    $members = $this->planStep(
                        $tenantId,
                        self::routeSubject($route)[0],
                        (int) $route['id'],
                        (int) $step['id'],
                        (int) $step['position'],
                        $route['created_by'] !== null ? (int) $route['created_by'] : null,
                        null,
                    )['members'];
                } catch (RoutingRejectedException) {
                    // A rule that names nobody from here names nobody to keep out.
                    continue;
                }
                foreach ($members as $member) {
                    $out[$member->profileId] = $member->profileId;
                }
            }
        } finally {
            $this->previewing = false;
        }

        return array_values($out);
    }

    /**
     * Whether this person can change it and send it again instead of whoever sent
     * it (WHIT-2132): somebody who works here, without it now, and never one of
     * those who were asked to decide on it, or they would judge their own words.
     *
     * Only a form can be changed and sent again.
     *
     * @param array<string, mixed> $route
     */
    private function mayChangeInstead(int $tenantId, array $route, int $profileId): bool
    {
        if (self::routeSubject($route)[0] !== null || !$this->isMember($tenantId, $profileId)) {
            return false;
        }
        foreach ($this->recipients->listForRoute((int) $route['id'], $tenantId) as $row) {
            if ($row['profile_id'] === $profileId && ($row['role'] !== RouteRecipientRepository::ROLE_AUTHOR || $row['closed_by_event_id'] === null)) {
                return false;
            }
        }

        // For somebody who was away: they have no item of their own.
        return !$this->recipients->hasActedOnRoute($tenantId, (int) $route['id'], $profileId);
    }

    /**
     * Whether an administrator can give a step to this person: as {@see mayTakeOver()},
     * and never to somebody who already dealt with this route at any step. One
     * person would decide alone otherwise. A step's own rule may still name the
     * same person twice, as it always could.
     *
     * Themselves is allowed with a reason: the sender, the other administrators
     * and the record say so (WHIT-2133). Whoever it was moved away from may get
     * it back. Never somebody who stands in for whoever sent it, or whom the
     * sender stands in for: the sender would answer their own request, or their
     * stand-in would for them.
     *
     * @param array<string, mixed> $route
     */
    public function mayBeGiven(int $tenantId, array $route, int $stepId, int $cohortEventId, int $profileId): bool
    {
        $rows = $this->recipients->listCohort($tenantId, (int) $route['id'], $stepId, $cohortEventId);
        $hadIt = array_values(array_filter($rows, static fn (array $row): bool => $row['closing_action'] !== RouteAction::HANDED_ON));

        return !$this->recipients->hasActedOnRoute($tenantId, (int) $route['id'], $profileId)
            && $this->mayTakeOver($tenantId, $route, $stepId, $cohortEventId, $profileId, $hadIt)
            && (($rows[0]['role'] ?? null) === RouteRecipientRepository::ROLE_AUTHOR
                || (!$this->standsBesideASender($tenantId, $route, $profileId) && $this->mayStampAt($tenantId, $stepId, $profileId)));
    }

    /** @param array<string, mixed> $route */
    private function standsBesideASender(int $tenantId, array $route, int $profileId): bool
    {
        $senders = $this->recipients->senders($tenantId, $route);
        if (array_intersect($this->recipients->coveredBy($tenantId, $profileId), $senders) !== []) {
            return true;
        }
        foreach ($senders as $sender) {
            if (in_array($profileId, $this->recipients->coveredBy($tenantId, $sender), true)) {
                return true;
            }
        }

        return false;
    }

    /** A stamp step goes only to somebody who holds that stamp. */
    private function mayStampAt(int $tenantId, int $stepId, int $profileId): bool
    {
        $step = $this->steps->findById($stepId, $tenantId);
        if (($step['kind'] ?? null) !== RouteStepKind::STAMP) {
            return true;
        }

        return is_int($step['stamp_id'] ?? null)
            && (new CompanyStampRepository($this->db))->isHolder($tenantId, $step['stamp_id'], $profileId);
    }

    /**
     * The one place a stuck step gets new people. Everything is read again with
     * the route held, so two checks at once, or somebody's own answer, leave one
     * result: whoever comes second finds that somebody can answer.
     *
     * The new items belong to the send that opened the step, so the decisions
     * already made there count and settling it closes every item at once.
     *
     * @param array<string, mixed> $route
     * @param \Closure(array<string, mixed>): list<ResolvedRecipient> $choose
     * @return list<int>
     */
    private function handOn(int $tenantId, array $route, int $stepId, int $cohortEventId, ?int $actorId, ?string $note, \Closure $choose): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);

        $done = $this->holdingRoute($tenantId, $route, function () use ($tenantId, $route, $routeId, $stepId, $cohortEventId, $actorId, $note, $choose): ?array {
            $current = $this->routes->findById($routeId, $tenantId);
            $step = $this->steps->findById($stepId, $tenantId);
            if ($current === null || ($current['superseded_by_route_id'] ?? null) !== null || $step === null || (int) $step['route_id'] !== $routeId) {
                return null;
            }
            $rows = $this->recipients->listCohort($tenantId, $routeId, $stepId, $cohortEventId);
            $open = array_values(array_filter($rows, static fn (array $row): bool => $row['closed_by_event_id'] === null));
            // Who changes it instead of whoever sent it is a person's choice, never a rule's.
            if ($open === [] || ($actorId === null && $open[0]['role'] !== RouteRecipientRepository::ROLE_STEP) || $this->anybodyActive($tenantId, $open)) {
                return null;
            }
            $new = [];
            foreach (ActiveMemberFilter::apply($this->db, $tenantId, $choose($step)) as $one) {
                if ($actorId === null
                    ? $this->mayTakeOver($tenantId, $route, $stepId, $cohortEventId, $one->profileId)
                    : $this->mayBeGiven($tenantId, $route, $stepId, $cohortEventId, $one->profileId)) {
                    $new[] = $one;
                }
            }
            if ($new === []) {
                return null;
            }
            $eventId = $this->recordHandedOn($tenantId, $route, $stepId, $actorId, $note, $open[0]['role'] === RouteRecipientRepository::ROLE_AUTHOR);

            return ['event_id' => $eventId, 'from' => null, 'recipients' => array_map(
                fn (ResolvedRecipient $one): array => $this->giveItem($tenantId, $route, $open[0], $eventId, $one->profileId, $one->ouId),
                $new,
            )];
        });
        if ($done === null) {
            return [];
        }
        $this->broadcastHandedOn($tenantId, $route, $actorId, $done);

        return array_column($done['recipients'], 'profile_id');
    }

    /** @param array<string, mixed> $route */
    private function recordHandedOn(int $tenantId, array $route, int $stepId, ?int $actorId, ?string $note, bool $toChange): int
    {
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);

        return $this->events->append($tenantId, $documentId, [
            'route_id' => (int) $route['id'],
            'step_id' => $stepId,
            'actor_profile_id' => $actorId,
            'action' => RouteAction::HANDED_ON,
            'note' => $note,
            // WHIT-2132: to change it, rather than to decide on it.
            'to_author' => $toChange,
            'subject_version' => $version['version'],
            'content_hash' => $version['content_hash'],
        ]);
    }

    /**
     * One person's new item beside, or instead of, an open one.
     *
     * @param array<string, mixed> $route
     * @param array<string, mixed> $like
     * @return array{recipient_id: int, profile_id: int, step_id: int, satisfied_by: string}
     */
    private function giveItem(int $tenantId, array $route, array $like, int $eventId, int $profileId, ?int $ouId): array
    {
        $id = $this->recipients->create($tenantId, [
            'document_id' => self::routeSubject($route)[0],
            'route_id' => (int) $route['id'],
            'step_id' => (int) $like['step_id'],
            'profile_id' => $profileId,
            'ou_id' => $ouId ?? $like['ou_id'],
            // So that returning it still goes to whoever sent it here.
            'parent_recipient_id' => $like['parent_recipient_id'],
            'created_by_event_id' => (int) $like['created_by_event_id'],
            'asked_by_event_id' => $eventId,
            'role' => $like['role'],
        ]);
        if ($id === null) {
            throw new \RuntimeException('Somebody given a step already had it.');
        }

        return ['recipient_id' => $id, 'profile_id' => $profileId, 'step_id' => (int) $like['step_id'], 'satisfied_by' => RouteSatisfaction::ACT];
    }

    /**
     * @param array<string, mixed> $route
     * @param array{event_id: int, from: ?int, recipients: list<array{recipient_id: int, profile_id: int, step_id: int, satisfied_by: string}>} $done
     */
    private function broadcastHandedOn(int $tenantId, array $route, ?int $actorId, array $done): void
    {
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => (int) $route['id'],
            'title' => (string) $route['title'],
            'action' => RouteAction::HANDED_ON,
            'actor_profile_id' => $actorId,
            'event_id' => $done['event_id'],
            // None: what a stage does when it is dealt with must not run again.
            'step_id' => null,
            'delivered' => count($done['recipients']),
            'verdict' => null,
            'decided' => null,
            'recipients' => $done['recipients'],
            // WHIT-2133: who had it, and who hears that it moved ({@see HandedOverNotice}).
            'handed_from' => $done['from'],
            'sent_by' => $actorId === null ? [] : $this->recipients->senders($tenantId, $route),
        ]);
    }

    /** @param list<array<string, mixed>> $rows */
    private function anybodyActive(int $tenantId, array $rows): bool
    {
        return ActiveMemberFilter::apply($this->db, $tenantId, array_map(
            static fn (array $row): ResolvedRecipient => new ResolvedRecipient((int) $row['profile_id'], null),
            $rows,
        )) !== [];
    }

    /**
     * Which entry asked the holder of this item: 0 for whoever the step reached
     * in the ordinary way (WHIT-2118), and for whoever took the place of one of
     * those (WHIT-2133): they count together with the others, as that one did.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function askedBy(array $rows, int $recipientId): int
    {
        $asked = array_column($rows, 'asked_by_event_id', 'id')[$recipientId] ?? 0;
        foreach ($asked === 0 ? [] : $rows as $row) {
            if ($row['closed_by_event_id'] === $asked && $row['closing_action'] === RouteAction::HANDED_ON) {
                return self::askedBy($rows, (int) $row['id']);
            }
        }

        return (int) $asked;
    }

    /**
     * Whether a step was given to more people because its first ones couldn't answer.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function wasGivenOn(array $rows): bool
    {
        return array_filter($rows, static fn (array $row): bool => self::askedBy($rows, (int) $row['id']) !== 0) !== [];
    }

    /**
     * Whether this person already answered a step that was given to them
     * because its first people couldn't answer. Back again, one of those may
     * have named them as stand-in: their answer still counts once (WHIT-2118).
     *
     * @param array<string, mixed> $recipient
     */
    private function answeredHandedOn(int $tenantId, array $recipient, int $actorId): bool
    {
        $rows = $this->recipients->listCohort($tenantId, (int) $recipient['route_id'], (int) $recipient['step_id'], (int) $recipient['created_by_event_id']);

        return self::wasGivenOn($rows)
            && in_array($actorId, array_column($rows, 'closing_actor'), true);
    }

    /**
     * Where a step was given to somebody else and the first person came back,
     * one of the two is enough: once nobody asked together with this person is
     * left, the others are done too (WHIT-2118). Asked after their own item closed.
     *
     * @param array<string, mixed> $recipient
     */
    private function doneForTheOthers(int $tenantId, array $recipient): bool
    {
        $rows = $this->recipients->listCohort($tenantId, (int) $recipient['route_id'], (int) $recipient['step_id'], (int) $recipient['created_by_event_id']);
        if (!self::wasGivenOn($rows)) {
            return false;
        }
        $askedBy = self::askedBy($rows, (int) $recipient['id']);

        return !$this->anybodyActive($tenantId, array_values(array_filter(
            $rows,
            static fn (array $row): bool => $row['closed_by_event_id'] === null && self::askedBy($rows, (int) $row['id']) === $askedBy,
        )));
    }

    /**
     * The values a step asked for, checked. A person named is someone in this
     * workspace (merge map A3).
     *
     * @param array<string, mixed> $step
     * @param array<string, string> $values
     * @return array<string, string>
     *
     * @throws RoutingRejectedException
     */
    private function acceptValues(int $tenantId, array $step, array $values): array
    {
        $inputs = RouteStepInputs::decode($step['inputs'] ?? []);
        try {
            $entered = RouteStepInputs::accept($inputs, $values);
        } catch (InvalidArgumentException $e) {
            throw RoutingRejectedException::because($e->getMessage(), $e instanceof RouteStepRefused ? $e->details() : []);
        }
        foreach ($inputs as $input) {
            if ($input['type'] === RouteStepInputs::TYPE_PERSON
                && isset($entered[$input['key']])
                && !$this->isActiveMember($tenantId, (int) $entered[$input['key']])
            ) {
                throw RoutingRejectedException::because("Choose someone in this workspace for “{$input['label']}”.", ['code' => 'value_person', 'label' => $input['label']]);
            }
        }

        return $entered;
    }

    /**
     * Change what was passed on (WHIT-1856), for as long as it can be taken back:
     * the sender's own note and the values their stage asked for. The applicant's
     * answers are not part of it.
     *
     * An act like any other: it is ADDED to the trail with the whole of the
     * sender's part as it is now, and what they sent first stays. It moves
     * nothing. The people who have it are told the first time.
     *
     * @param array<string, mixed> $route
     * @param array<string, string> $values
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     *
     * @throws RoutingRejectedException
     */
    private function changeSent(int $tenantId, int $actorId, array $route, ?string $note, array $values): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $note = $note !== null && trim($note) !== '' ? $note : null;

        [$event, $told, $different] = $this->holdingRoute($tenantId, $route, function () use ($tenantId, $actorId, $routeId, $documentId, $subjectType, $subjectId, $note, $values): array {
            $whereabouts = $this->recipients->whereabouts();
            $may = $whereabouts->takeBack($tenantId, $actorId, $routeId);
            if ($may === null) {
                throw RoutingRejectedException::because('Only the person who sent it on can change what they sent.', ['code' => 'not_the_sender']);
            }
            if (!$may['can']) {
                throw RoutingRejectedException::because($may['reason'] === 'acted'
                    ? sprintf(
                        '%s has already worked on this, so what you sent can’t be changed. Ask them to return it to you.',
                        $may['by'] ?? 'The next person'
                    )
                    : 'This has already gone all the way through, so what you sent can’t be changed.', self::sinceSent($may));
            }
            $forward = $this->events->findById($may['event_id'], $tenantId);
            $sent = $whereabouts->sent($tenantId, $actorId, $routeId);
            $step = $sent === null ? null : $this->steps->findById($sent['step_id'], $tenantId);
            if ($forward === null || $sent === null || $step === null) {
                throw new \RuntimeException('The act being changed could not be read.');
            }

            $entered = $this->acceptValues($tenantId, $step, $values);
            $different = [];
            foreach (RouteStepInputs::decode($step['inputs'] ?? []) as $input) {
                $value = $entered[$input['key']] ?? '';
                if ($value !== ($sent['values'][$input['key']] ?? '')) {
                    // An answer taken out is kept as an empty one, so it counts.
                    $different[$input['key']] = $value;
                    if ($this->decidedWhoGotIt($tenantId, $routeId, (int) $forward['id'], $input['key'])) {
                        throw RoutingRejectedException::because(
                            "Who gets it depends on “{$input['label']}”. Take it back, change it, and send it again.",
                            ['code' => 'goes_by_value', 'label' => $input['label']]
                        );
                    }
                }
            }
            if ($different === [] && $note === $sent['note']) {
                throw RoutingRejectedException::because('This is what you already sent. Change something first.', ['code' => 'nothing_changed']);
            }
            $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);

            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                'step_id' => $forward['step_id'],
                'actor_profile_id' => $actorId,
                'action' => RouteAction::CHANGED,
                'from_ou_id' => $forward['from_ou_id'],
                'to_ou_id' => $forward['to_ou_id'],
                'note' => $note,
                'verdict' => null,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
                'on_behalf_of_profile_id' => $forward['on_behalf_of_profile_id'],
            ]);
            $this->stepValues->record($tenantId, $routeId, (int) $step['id'], $eventId, $actorId, $different);

            return [
                $this->events->findById($eventId, $tenantId),
                $sent['changed_at'] === null ? $this->recipients->holdersOpenedBy($tenantId, $routeId, (int) $forward['id']) : [],
                $different,
            ];
        });
        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }

        $this->broadcastStill($tenantId, $route, $event, ['changed_for' => $told]);
        if ($different !== [] && $subjectType === \Whity\Core\Form\FormSubmissionRouteSubject::TYPE) {
            $this->announceSubmissionReviewed($tenantId, $subjectId, $actorId, $routeId, (int) $event['step_id'], null);
        }

        return ['event' => $event, 'resolved' => 0, 'delivered' => 0, 'decided' => null];
    }

    /**
     * Ask the people who have it to return it (WHIT-1856), once it is too late to
     * take it back. An entry in the trail and a message, nothing more: whether to
     * return it stays theirs to decide. Once for each time it changes hands.
     *
     * @param array<string, mixed> $route
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     *
     * @throws RoutingRejectedException
     */
    private function askReturn(int $tenantId, int $actorId, array $route, ?string $note): array
    {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);

        [$event, $holders] = $this->holdingRoute($tenantId, $route, function () use ($tenantId, $actorId, $routeId, $documentId, $subjectType, $subjectId, $note): array {
            $whereabouts = $this->recipients->whereabouts();
            $may = $whereabouts->takeBack($tenantId, $actorId, $routeId);
            if ($may === null) {
                throw RoutingRejectedException::because('Only the person who sent it on can ask for it back.', ['code' => 'not_the_sender']);
            }
            if ($may['can']) {
                throw RoutingRejectedException::because('Nobody has worked on it yet, so you can take it back yourself.', ['code' => 'take_it_back']);
            }
            $holders = $this->recipients->holdersNow($tenantId, $routeId);
            if (in_array($actorId, $holders, true)) {
                throw RoutingRejectedException::because('It is already with you.', ['code' => 'with_you']);
            }
            if ($holders === []) {
                throw RoutingRejectedException::because('Nobody at a stage has it now, so there is nobody to ask.', ['code' => 'nobody_has_it']);
            }
            if ($whereabouts->returnAsked($tenantId, $routeId, $actorId) !== null) {
                throw RoutingRejectedException::because('You have already asked for it back. They were told.', ['code' => 'asked_for_it_back']);
            }
            $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);
            $eventId = $this->events->append($tenantId, $documentId, [
                'route_id' => $routeId,
                'step_id' => $this->events->findById($may['event_id'], $tenantId)['step_id'] ?? null,
                'actor_profile_id' => $actorId,
                'action' => RouteAction::RETURN_ASKED,
                'note' => $note !== null && trim($note) !== '' ? $note : null,
                'subject_version' => $version['version'],
                'content_hash' => $version['content_hash'],
            ]);

            return [$this->events->findById($eventId, $tenantId), $holders];
        });
        if ($event === null) {
            throw new \RuntimeException('Routing event was appended but could not be read back.');
        }
        $this->broadcastStill($tenantId, $route, $event, ['return_asked_of' => $holders]);

        return ['event' => $event, 'resolved' => 0, 'delivered' => 0, 'decided' => null];
    }

    /** Whether a value the sender filled in chose who got it: a stage it reached leaves out whoever it names. */
    private function decidedWhoGotIt(int $tenantId, int $routeId, int $forwardId, string $key): bool
    {
        $stmt = $this->db->prepare(
            'SELECT s.exclude_named_in FROM document_route_steps s
              WHERE s.tenant_id = :tenant_id AND s.route_id = :route_id AND s.exclude_named_in IS NOT NULL
                AND (EXISTS (SELECT 1 FROM document_route_recipients r
                              WHERE r.tenant_id = :tenant_id AND r.step_id = s.id AND r.created_by_event_id = :forward_id)
                  OR EXISTS (SELECT 1 FROM document_route_events e
                               JOIN document_route_steps f ON f.id = e.step_id AND f.tenant_id = :tenant_id
                              WHERE e.tenant_id = :tenant_id AND e.id = :forward_id
                                AND s.position = (SELECT MIN(n.position) FROM document_route_steps n
                                                   WHERE n.tenant_id = :tenant_id AND n.route_id = f.route_id AND n.position > f.position)))'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId, ':forward_id' => $forwardId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $keys) {
            if (in_array($key, RouteStepExclusions::decode($keys), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Work with the route held in one transaction, so it never crosses the next
     * person's own act.
     *
     * @template T
     * @param array<string, mixed> $route
     * @param \Closure(): T $work
     * @return T
     *
     * @throws RoutingRejectedException
     */
    private function holdingRoute(int $tenantId, array $route, \Closure $work): mixed
    {
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $ownTransaction = !$this->db->inTransaction();
        if ($ownTransaction) {
            $this->db->beginTransaction();
        }
        try {
            $this->opinions->lockRoute($tenantId, (int) $route['id']);
            $this->assertOpen($tenantId, $documentId, $subjectType, $subjectId);
            $result = $work();
            if ($ownTransaction) {
                $this->db->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($ownTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * An act that moved nothing: nobody new is asked, and no stage was dealt with.
     *
     * @param array<string, mixed> $route
     * @param array<string, mixed> $event
     * @param array<string, list<int>> $told
     */
    private function broadcastStill(int $tenantId, array $route, array $event, array $told): void
    {
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => (int) $route['id'],
            'title' => (string) $route['title'],
            'action' => (string) $event['action'],
            'actor_profile_id' => (int) $event['actor_profile_id'],
            'event_id' => (int) $event['id'],
            'step_id' => null,
            'delivered' => 0,
            'verdict' => null,
            'decided' => null,
            'recipients' => [],
        ] + $told);
    }

    /**
     * Who this person's item goes back to when they return it (WHIT-1856), or null.
     *
     * @param array<string, mixed> $route
     */
    public function returnsTo(int $tenantId, int $actorId, array $route): ?int
    {
        $routeId = (int) $route['id'];
        $item = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId) ?? $this->coveredItem($tenantId, $routeId, $actorId);
        $from = $item === null || $item['parent_recipient_id'] === null
            ? null
            : $this->recipients->findById((int) $item['parent_recipient_id'], $tenantId);

        return $from === null ? null : (int) $from['profile_id'];
    }

    /**
     * Who gets it when this person passes it on (WHIT-1856): the stages it would
     * reach, with the people, without writing anything. Null when they hold
     * nothing here that is passed on.
     *
     * @param array<string, mixed> $route
     *
     * @return array{stops: list<array{step: array<string, mixed>, members: list<ResolvedRecipient>}>, final_document: bool, last: bool, problem: ?string}|null
     */
    public function previewForward(int $tenantId, int $actorId, array $route): ?array
    {
        $routeId = (int) $route['id'];
        $item = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId) ?? $this->coveredItem($tenantId, $routeId, $actorId);
        if ($item === null || $item['role'] === RouteRecipientRepository::ROLE_AUTHOR) {
            return null;
        }
        $step = $this->steps->findById((int) $item['step_id'], $tenantId);
        if ($step === null || ($step['decision'] ?? false) === true
            || in_array($step['kind'] ?? null, [RouteStepKind::SIGN, RouteStepKind::STAMP], true)) {
            return null;
        }
        $next = $this->steps->findNext($routeId, $tenantId, (int) $step['position']);
        if ($next === null) {
            return null;
        }

        $this->previewing = true;
        try {
            $plan = $this->planChain($tenantId, self::routeSubject($route)[0], $routeId, $next, $actorId, $item['ou_id']);
        } catch (RoutingRejectedException $e) {
            return ['stops' => [['step' => $next, 'members' => []]], 'final_document' => false, 'last' => false, 'problem' => $e->clientMessage];
        } finally {
            $this->previewing = false;
        }
        $end = $plan['stops'] === [] ? null : $plan['stops'][count($plan['stops']) - 1]['step'];

        return [
            'stops' => $plan['stops'],
            'final_document' => $plan['finalise'] !== null,
            'last' => $end === null || $this->steps->findNext($routeId, $tenantId, (int) $end['position']) === null,
            'problem' => null,
        ];
    }

    /**
     * The subject version an act is made on (WHIT-919): recorded afresh on a
     * submit or resubmit, read otherwise. Both null when versions are not
     * wired, the subject type has no provider, or (when reading) no version has
     * been recorded yet, as for every route issued before migration 226.
     *
     * @return array{version: ?int, content_hash: ?string}
     */
    private function subjectVersion(
        int $tenantId,
        string $subjectType,
        int $subjectId,
        ?int $actorId,
        bool $record,
    ): array {
        $none = ['version' => null, 'content_hash' => null];
        if ($this->versions === null) {
            return $none;
        }

        if (!$record) {
            return $this->versions->latest($tenantId, $subjectType, $subjectId) ?? $none;
        }

        $snapshot = $this->subjects?->get($subjectType)?->snapshot($tenantId, $subjectId);
        if ($snapshot === null) {
            return $none;
        }

        return $this->versions->record($tenantId, $subjectType, $subjectId, $snapshot, $actorId);
    }


    /**
     * What a route travels on (WHIT-920): its document (null when the subject
     * has none yet), the subject type, and the subject id.
     *
     * @param array<string, mixed> $route
     * @return array{0: ?int, 1: string, 2: int}
     */
    private static function routeSubject(array $route): array
    {
        $documentId = isset($route['document_id']) ? (int) $route['document_id'] : null;
        $subjectType = (string) ($route['subject_type'] ?? DocumentRouteSubject::TYPE);
        $subjectId = (int) ($route['subject_id'] ?? $documentId ?? 0);

        return [$documentId, $subjectType, $subjectId];
    }

    /**
     * Refuse to move a route whose subject was taken back. A route on a document
     * is held by the document's withdrawal (S5); a route on a subject without one
     * asks the subject's provider (WHIT-920).
     */
    private function assertOpen(int $tenantId, ?int $documentId, string $subjectType, int $subjectId): void
    {
        if ($documentId !== null) {
            $this->assertNotWithdrawn($tenantId, $documentId);

            return;
        }

        if ($this->subjects?->get($subjectType)?->isWithdrawn($tenantId, $subjectId) === true) {
            throw RoutingRejectedException::because(
                'This has been withdrawn, so nothing further can happen on its routes.',
                ['code' => 'withdrawn']
            );
        }
    }

    // -- the finalise step (WHIT-921) ---------------------------------------

    /** @param array<string, mixed> $step */
    private static function isFinalise(array $step): bool
    {
        return ($step['kind'] ?? null) === RouteStepKind::FINALISE;
    }

    /**
     * Record, inside the act's transaction, that this act brought the route to
     * its finalise step, with the version the final document will be made from.
     *
     * @param array{finalise?: array<string, mixed>|null} $plan
     * @param array{version: ?int, content_hash: ?string} $version
     */
    private function reachFinalise(
        int $tenantId,
        int $routeId,
        array $plan,
        string $subjectType,
        int $subjectId,
        array $version,
    ): void {
        $step = $plan['finalise'] ?? null;
        if ($step === null) {
            return;
        }

        $this->finalisations->reach(
            $tenantId,
            $routeId,
            (int) $step['id'],
            $subjectType,
            $subjectId,
            isset($step['final_template_id']) ? (int) $step['final_template_id'] : null,
            $version['version'],
            $version['content_hash'],
        );
    }

    /**
     * After the commit: make the final document if this route is waiting for
     * one and nothing on it is open any more. A failure here is logged, never
     * thrown: the act is already committed.
     *
     * When the caller holds the transaction, nothing is committed yet, so
     * nothing may be rendered, raised or announced: the request goes to the
     * queue inside that transaction (and rolls back with it), and the caller
     * may run {@see finalisePending()} itself after its commit.
     */
    private function finishFinalise(int $tenantId, int $routeId, bool $ownTransaction): void
    {
        if ($this->finaliser === null) {
            return;
        }
        try {
            if (!$ownTransaction) {
                $row = $this->finalisations->findForRoute($tenantId, $routeId);
                if ($row !== null && $row['status'] === RouteFinalisationRepository::WAITING) {
                    $this->finaliser->defer($tenantId, $routeId);
                }

                return;
            }
            $this->finaliser->finalise($tenantId, $routeId);
        } catch (Throwable $e) {
            error_log('[DocumentRouter] making the final document of route ' . $routeId . ' failed: ' . $e->getMessage());
        }
    }

    private function isActiveMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active'
                AND EXISTS (SELECT 1 FROM profiles p WHERE p.id = memberships.profile_id AND p.status <> 'inactive') LIMIT 1"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * When the actor's newest item on this route was closed by someone else's
     * decision: that person's name ('' when it can't be read). Null otherwise.
     */
    private function decidedByOther(int $tenantId, int $routeId, int $actorId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT e.actor_profile_id, p.display_name
               FROM document_route_recipients r
               JOIN document_route_events e ON e.id = r.closed_by_event_id AND e.tenant_id = r.tenant_id
               LEFT JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id
               LEFT JOIN profiles p ON p.id = e.actor_profile_id
              WHERE r.tenant_id = :tenant_id AND r.route_id = :route_id AND r.profile_id = :profile_id
                -- WHIT-1712: or passed on, where the first to act settles it for all.
                -- WHIT-2118: or the step was given to somebody else as well, and one of them did it.
                AND (e.verdict IS NOT NULL OR ((s.first_act_closes = TRUE OR EXISTS (
                        SELECT 1 FROM document_route_recipients n
                         WHERE n.tenant_id = r.tenant_id AND n.route_id = r.route_id AND n.step_id = r.step_id
                           AND n.created_by_event_id = r.created_by_event_id AND n.asked_by_event_id IS NOT NULL))
                    AND e.action IN (:forwarded, :acknowledged, :returned)))
                AND (e.actor_profile_id IS NULL OR e.actor_profile_id <> :actor)
              ORDER BY r.id DESC LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':profile_id' => $actorId,
            ':actor' => $actorId,
            ':forwarded' => RouteAction::FORWARDED,
            ':acknowledged' => RouteAction::ACKNOWLEDGED,
            ':returned' => RouteAction::RETURNED,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return is_array($row)
            ? (string) (\Whity\Core\Privacy\PrivatePeople::onRecords($this->db, [$row], $tenantId, ['display_name' => 'actor_profile_id'])[0]['display_name'] ?? '')
            : null;
    }

    /**
     * Merge map A2: an open step item on this route held by someone the actor
     * decides approvals for today, or null. Never the actor's own request, nor
     * one at a step that leaves them out ({@see RouteRecipientRepository::coveredItems()}).
     *
     * @return array<string, mixed>|null
     */
    private function coveredItem(int $tenantId, int $routeId, int $actorId): ?array
    {
        return $this->recipients->coveredItems($tenantId, $routeId, $actorId)[0] ?? null;
    }

    /**
     * For a caller that held its own transaction around an act: make the
     * route's final document now that it has committed. Does nothing when the
     * route is not waiting for one.
     */
    public function finalisePending(int $tenantId, int $routeId): void
    {
        if ($this->db->inTransaction()) {
            // Still not committed: the queued request made inside the
            // transaction will make it.
            return;
        }
        $this->finishFinalise($tenantId, $routeId, true);
    }

    /**
     * A finalise step that names no template takes its subject's default: a
     * form's "Final document template", or a document's own template. A form
     * with neither prints its response in the automatic layout (design 3.4).
     * Otherwise refused when there is none, or it is not a published template of this workspace,
     * so a route never starts that could not make its final document.
     *
     * @param list<array<string, mixed>> $declared
     * @return list<array<string, mixed>>
     *
     * @throws RoutingRejectedException
     */
    private function resolveFinalTemplate(int $tenantId, array $declared, string $subjectType, int $subjectId): array
    {
        foreach ($declared as $i => $step) {
            if ($step['kind'] !== RouteStepKind::FINALISE) {
                continue;
            }
            $provider = $this->subjects?->get($subjectType);
            if (!$provider instanceof RouteSubjectFinaliseInterface) {
                throw RoutingRejectedException::because(
                    'This route ends with a final document, but what it travels on cannot have one.',
                    ['code' => 'final_not_possible']
                );
            }
            $templateId = $step['final_template_id'] ?? $provider->finalTemplateId($tenantId, $subjectId);
            if ($templateId === null && $subjectType === \Whity\Core\Form\FormSubmissionRouteSubject::TYPE) {
                // Design 3.4 (FP.1): a form response prints in the automatic
                // layout when nothing names a template.
                continue;
            }
            if ($templateId === null) {
                throw RoutingRejectedException::because(
                    'This route ends with a final document, but no template is chosen for it. '
                    . 'Choose one in the final document stage, or set the form\'s final document template.',
                    ['code' => 'final_no_template']
                );
            }
            $stmt = $this->db->prepare(
                "SELECT published_version FROM document_sources
                  WHERE id = :id AND tenant_id = :tenant_id AND kind = 'template'"
            );
            $stmt->execute([':id' => $templateId, ':tenant_id' => $tenantId]);
            $published = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($published === false) {
                throw RoutingRejectedException::because(
                    'The template chosen for the final document no longer exists. Choose another one.',
                    ['code' => 'final_template_gone']
                );
            }
            if ($published === null) {
                throw RoutingRejectedException::because(
                    'The template chosen for the final document has not been published yet. Publish it first.',
                    ['code' => 'final_template_unpublished']
                );
            }
            $declared[$i]['final_template_id'] = (int) $templateId;
        }

        return $declared;
    }

    // -- internals ----------------------------------------------------------

    /**
     * Hand out a number waiting on final approval (WHIT-684), derived from the
     * trail: nothing is open on this route any more, and the newest verdict on it is
     * an approval. A route that decides nothing never numbers a document.
     *
     * Null unless this call handed it out, so a replay or a second approver finishing
     * at the same moment announces nothing; {@see DocumentNumbering} makes it once.
     */
    /**
     * WHIT-1017: tell a subject that cares that its route finished approved
     * (nothing left open, and the last verdict an approval), inside the act's
     * transaction and before its final document is made.
     */
    private function subjectOnFinalApproval(int $tenantId, string $subjectType, int $subjectId, int $routeId): void
    {
        $provider = $this->subjects?->get($subjectType);
        if (!$provider instanceof RouteSubjectApprovedInterface
            || $this->recipients->hasOpenOnRoute($tenantId, $routeId)
            || $this->events->latestVerdictOnRoute($routeId, $tenantId) !== RouteVerdict::APPROVED) {
            return;
        }
        $provider->approved($tenantId, $subjectId, $routeId);
    }

    /**
     * Merge map A4: tell a subject that cares that its route finished not
     * approved (nothing left open, and the last verdict a rejection).
     */
    private function subjectOnFinalRejection(int $tenantId, string $subjectType, int $subjectId, int $routeId): void
    {
        $provider = $this->subjects?->get($subjectType);
        if (!$provider instanceof RouteSubjectRejectedInterface
            || $this->recipients->hasOpenOnRoute($tenantId, $routeId)
            || $this->events->latestVerdictOnRoute($routeId, $tenantId) !== RouteVerdict::REJECTED) {
            return;
        }
        $provider->rejected($tenantId, $subjectId, $routeId);
    }

    private function numberOnFinalApproval(int $tenantId, ?int $documentId, int $routeId): ?string
    {
        // WHIT-920: a subject with no document has no number to wait for.
        if ($documentId === null
            || !$this->numbering->isPending($tenantId, $documentId)
            || $this->recipients->hasOpenOnRoute($tenantId, $routeId)
            || $this->events->latestVerdictOnRoute($routeId, $tenantId) !== RouteVerdict::APPROVED) {
            return null;
        }
        $assigned = $this->numbering->assign($tenantId, $documentId);

        return $assigned['minted'] ? $assigned['number'] : null;
    }

    /**
     * Refuse an act that does not match the KIND of step it is being made on
     * (#1014).
     *
     * Every refusal here is loud, and each one exists because the silent version
     * is worse:
     *
     *  - `forwarded` ON A DECISION STEP is refused because `forwarded` means the
     *    ACTOR chose where the document goes, which is the one thing a gate
     *    exists to take away from them. Allowing it would give every approver a
     *    one-click path past the verdict, and the route would look like it had
     *    been approved because the document plainly moved on.
     *
     *  - A VERDICT ON A CIRCULATION STEP is refused rather than ignored. A stored
     *    verdict nothing routes on is a stored intention that silently does
     *    nothing, which is the failure class this whole subsystem is written
     *    against — somebody would read the trail later and conclude a document
     *    had been authorised.
     *
     *  - A DECISION STEP ANSWERED WITHOUT A VERDICT is refused because an
     *    approval step that can be closed by "I saw it" is not an approval step.
     *
     * `returned` stays available on a gate, and carries no verdict. It is the
     * escape — "I am not the person to decide this, take it back" — and it
     * already has a destination of its own (the predecessor's own row), so a
     * verdict on top would give one act two destinations. It also takes the row
     * OUT of the cohort rather than counting against it; see {@see decide()}.
     *
     * @param array<string, mixed> $step
     *
     * @throws RoutingRejectedException
     */
    private function assertActMatchesStep(array $step, string $action, ?string $verdict): void
    {
        $position = (int) $step['position'];
        $isDecision = ($step['decision'] ?? false) === true;

        // WHIT-922: a sign step is answered by signing or declining (or a
        // send-back, handled before this), and nothing else answers it.
        $isSign = ($step['kind'] ?? null) === RouteStepKind::SIGN;
        // #1729: a stamp step is answered by applying the stamp or declining.
        if (($step['kind'] ?? null) === RouteStepKind::STAMP) {
            if ($action !== RouteAction::STAMPED && $action !== RouteAction::DECLINED) {
                throw RoutingRejectedException::because(
                    sprintf('Step %d is a stamp step: apply the stamp, decline, or send it back.', $position)
                );
            }

            return;
        }
        if ($action === RouteAction::STAMPED) {
            throw RoutingRejectedException::because(
                sprintf('Step %d is not a stamp step, so there is no stamp to apply here.', $position)
            );
        }
        $signAct = $action === RouteAction::SIGNED || $action === RouteAction::DECLINED;
        if ($isSign !== $signAct) {
            throw RoutingRejectedException::because($isSign
                ? sprintf('Step %d is a signing step: sign it, decline to sign, or send it back.', $position)
                : sprintf('Step %d is not a signing step, so there is nothing to sign or decline here.', $position));
        }
        if ($isSign) {
            return;
        }

        if ($verdict !== null && !RouteVerdict::isValid($verdict)) {
            throw RoutingRejectedException::because(sprintf(
                "'%s' is not a verdict; expected one of: %s.",
                $verdict,
                implode(', ', RouteVerdict::all()),
            ));
        }

        if ($verdict !== null && $action !== RouteVerdict::carriedBy()) {
            throw RoutingRejectedException::because(sprintf(
                "A verdict is given by acknowledging the step, not by '%s'. Post action '%s' with your "
                . 'verdict instead.',
                $action,
                RouteVerdict::carriedBy(),
            ));
        }

        if (!$isDecision) {
            if ($verdict !== null) {
                throw RoutingRejectedException::because(sprintf(
                    'Step %d is a circulation step, so it takes no verdict — nothing in the route would '
                    . 'act on one, and a recorded approval that changed nothing would read later as an '
                    . 'authorisation that was never asked for.',
                    $position,
                ));
            }

            return;
        }

        if ($action === RouteAction::FORWARDED) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d is a decision step: it is answered with %s plus a verdict, and where the document '
                . 'goes next follows from that verdict. Forwarding would let you choose the destination the '
                . 'step exists to decide.',
                $position,
                RouteVerdict::carriedBy(),
            ));
        }

        if ($action === RouteVerdict::carriedBy() && $verdict === null) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d is a decision step, so answering it needs a verdict: one of %s.',
                $position,
                implode(', ', RouteVerdict::all()),
            ));
        }
    }

    /**
     * Has this act settled the step, and with which verdict?
     *
     * Returns the verdict the STEP concluded with, or null while the answer is
     * still open — which is not the same as the verdict the caller just gave.
     * Under a quorum of `all`, the first two of three approvals conclude nothing.
     *
     * A PURE READ, WITH THE PENDING ANSWER OVERLAID ARITHMETICALLY. Nothing is
     * written before this runs, so the trail event can be appended already
     * carrying its destination — the property that lets the trail have no update
     * path at all (see {@see issue()}).
     *
     * WHAT IS COUNTED
     * ---------------
     * The COHORT: the rows one act opened at this step, identified by
     * `created_by_event_id` ({@see RouteRecipientRepository::listCohort()}).
     * Chains stay independent — two chains reaching the same step each decide for
     * themselves — so migration 112's "distribution fans out, it does not block"
     * survives a feature that is, by its nature, a barrier.
     *
     * Three groups make up the denominator, and one group does not:
     *
     *   approvals   rows closed by an `approved` verdict, plus this act if it is one
     *   rejections  rows closed by a `rejected` verdict, plus this act if it is one
     *   still able   rows still OPEN whose holder is still an active member
     *   ─ excluded ─ rows closed WITHOUT a verdict — a `returned`. That person
     *                left the step rather than deciding at it, and the document
     *                has already gone back to their predecessor; counting them
     *                against a unanimity would make one person's "not mine to
     *                decide" a permanent veto.
     *
     * WHY DEPARTURES SHRINK THE DENOMINATOR AND ARRIVALS DO NOT
     * ---------------------------------------------------------
     * A user group (#999/#1003) resolves LIVE and deliberately stores no
     * membership list, so the set a rule answers with can change between the
     * moment a step was reached and the moment it is decided. This counts the
     * ROWS, which freezes the set at the instant the question was put — so an
     * instructor hired afterwards was never asked, holds no item, and cannot
     * silently raise the bar on a decision already under way.
     *
     * The one live input is the other direction. An open row whose holder is no
     * longer an active member is dropped from the count by
     * {@see ActiveMemberFilter}, which is the single definition of that predicate
     * in the codebase rather than a second copy of it here. Without that, `all`
     * plus one suspended account is a route stuck for ever with no remedy an
     * operator could apply — migration 112's barrier hazard arriving by the back
     * door. A departure never counts as an approval: their row is closed as
     * undecided, and the trail records only the approvals actually given.
     *
     * @param array<string, mixed> $step
     * @param array<string, mixed> $recipient The acting person's own open row.
     *
     * @return string|null The verdict the step concluded with, or null.
     */
    private function decide(int $tenantId, array $step, array $recipient, string $verdict): ?string
    {
        $rows = $this->recipients->listCohort(
            $tenantId,
            (int) $recipient['route_id'],
            (int) $step['id'],
            (int) $recipient['created_by_event_id'],
        );

        $approvals = 0;
        $rejections = 0;
        /** @var list<ResolvedRecipient> $stillOpen */
        $stillOpen = [];
        // WHIT-2118: the step was given to somebody else and the first person came
        // back. Either of them settles it, so neither waits for the other.
        $askedBy = self::askedBy($rows, (int) $recipient['id']);

        foreach ($rows as $row) {
            if ((int) $row['id'] === (int) $recipient['id']) {
                // This act, not yet written. Overlaid here rather than after the
                // insert so the whole computation stays a read.
                if ($verdict === RouteVerdict::APPROVED) {
                    $approvals++;
                } else {
                    $rejections++;
                }
                continue;
            }

            if ($row['closed_by_event_id'] === null) {
                if (self::askedBy($rows, (int) $row['id']) !== $askedBy) {
                    continue;
                }
                $stillOpen[] = new ResolvedRecipient((int) $row['profile_id'], $row['ou_id']);
                continue;
            }

            if ($row['closing_verdict'] === RouteVerdict::APPROVED) {
                $approvals++;
                continue;
            }

            if ($row['closing_verdict'] === RouteVerdict::REJECTED) {
                $rejections++;
            }

            // Closed with no verdict: a `returned`. Out of the cohort entirely.
        }

        $stillAble = count(ActiveMemberFilter::apply($this->db, $tenantId, $stillOpen));
        $cohortSize = $approvals + $rejections + $stillAble;
        $quorum = $this->approvalQuorum($tenantId, $step);

        if (RouteQuorum::approvalCarried($quorum, $approvals, $stillAble, $cohortSize)) {
            return RouteVerdict::APPROVED;
        }

        if (RouteQuorum::approvalImpossible($quorum, $approvals, $stillAble, $cohortSize)) {
            return RouteVerdict::REJECTED;
        }

        return null;
    }

    /**
     * Where a settled verdict sends the document — and this is the method #1014
     * exists for.
     *
     * The two verdicts are deliberately NOT symmetric when the author drew no
     * edge:
     *
     *   APPROVED with no edge -> the next authoring ordinal. #1014's own words
     *       are "the route continues to the next step", and it is what makes a
     *       gate usable in an ordinary linear route: mark a step as a decision
     *       and it becomes an approval, with no graph to author.
     *
     *   REJECTED with no edge -> NOWHERE. The chain ends, the act is recorded,
     *       and nothing further opens.
     *
     * The fallback a rejection must NEVER get is the ordinal successor. That is
     * precisely the failure #1014 is written against: "a rejection that merely
     * records dissent and lets the document proceed is not approval". It is also
     * the failure that is invisible — the trail says `rejected`, the document
     * moves on exactly as an approved one would, and every screen looks correct.
     * {@see \Tests\Core\Document\Routing\DocumentRouterVerdictRealEngineTest}
     * asserts it directly rather than trusting this comment.
     *
     * @param array<string, mixed> $step
     * @return array<string, mixed>|null
     */
    private function nextForVerdict(int $tenantId, int $routeId, array $step, string $decided): ?array
    {
        $edge = $this->edges->findTarget($tenantId, (int) $step['id'], $decided);

        if ($edge !== null) {
            $target = $this->steps->findById((int) $edge['to_step_id'], $tenantId);
            if ($target === null) {
                // Both rows are written in one transaction and the FK cascades
                // together, so this is unreachable short of the row vanishing
                // between two reads.
                throw new \RuntimeException('A route edge names a step that could not be read.');
            }

            return $target;
        }

        if ($decided === RouteVerdict::REJECTED) {
            return null;
        }

        return $this->steps->findNext($routeId, $tenantId, (int) $step['position']);
    }

    /**
     * The quorum in force for a step: step override, then per-tenant, then
     * global, then the registry default.
     *
     * Four layers rather than the usual three, and the extra one is on TOP: a
     * step may name its own rule, and a step that names none defers to the
     * ordinary settings chain. That is what lets a deployment which never
     * configures anything work from the registry default, and a tenant that
     * changes its mind change every step at once without a single row being
     * rewritten.
     *
     * A stored value outside the vocabulary falls back rather than being obeyed,
     * and it falls back TOWARDS THE STRICTEST rule. The value has already passed
     * a CHECK constraint and a settings validator to get here, so a foreign
     * string means something upstream is broken — and the safe reading of a
     * broken approval rule is never the most permissive one. See
     * {@see RouteQuorum} for why the default is `all`.
     *
     * @param array<string, mixed> $step
     */
    private function approvalQuorum(int $tenantId, array $step): string
    {
        $onStep = $step['decision_quorum'] ?? null;

        // WHIT-922: a sign step is `all` or `any`, and never inherits the
        // tenant's approval setting: who must sign is the route's to say.
        if (in_array($step['kind'] ?? null, [RouteStepKind::SIGN, RouteStepKind::STAMP], true)) {
            return $onStep === RouteQuorum::ANY ? RouteQuorum::ANY : RouteQuorum::ALL;
        }

        if (is_string($onStep) && RouteQuorum::isValid($onStep)) {
            return $onStep;
        }

        return $this->defaultQuorum($tenantId);
    }

    /**
     * The values entered on a route so far (WHIT-1016): each key's latest.
     *
     * @return array<string, array{value: string, step_id: int, event_id: int, entered_by: ?int, entered_at: string}>
     */
    public function enteredValues(int $tenantId, int $routeId): array
    {
        return $this->stepValues->currentForRoute($tenantId, $routeId);
    }

    /**
     * The bottom three layers of {@see approvalQuorum()}: what a step that names
     * NO quorum of its own actually does in this tenant.
     *
     * Public because a READER needs the same answer the engine will use (#1041).
     * A recipient standing on a decision step whose `decision_quorum` is null —
     * which is most of them — cannot otherwise be told whether their approval
     * carries the gate or is one of four hundred required, and the settings chain
     * that holds the answer is behind `settings:read`, which that person will not
     * hold. `RoutingPresenter::route()` publishes what this returns.
     *
     * Extracted rather than reimplemented on the API handler on purpose: a second
     * copy of this fallback ladder is a copy that can disagree with the engine
     * about what a route is going to do, and it would disagree SILENTLY — the
     * screen would name one rule and the engine apply another, which is the exact
     * class of failure {@see RouteQuorum} exists to make impossible.
     */
    public function defaultQuorum(int $tenantId): string
    {
        $effective = $this->settings->effective($tenantId);
        $configured = $effective[SettingsRegistry::DOCUMENTS_ROUTING_APPROVAL_QUORUM] ?? null;
        if (is_string($configured) && RouteQuorum::isValid($configured)) {
            return $configured;
        }

        $default = SettingsRegistry::defaults()[SettingsRegistry::DOCUMENTS_ROUTING_APPROVAL_QUORUM] ?? null;

        return is_string($default) && RouteQuorum::isValid($default) ? $default : RouteQuorum::ALL;
    }

    /**
     * Refuse to move a withdrawn document (S5).
     *
     * Here rather than in the API handler because convening and plugins reach the
     * router without passing through it. FOR SHARE on PostgreSQL so that an act
     * already in flight and a withdrawal wait for each other: otherwise an act
     * could commit a new open item just after the withdrawal closed them all.
     */
    private function assertNotWithdrawn(int $tenantId, int $documentId): void
    {
        $lock = $this->db->inTransaction() && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? ' FOR SHARE'
            : '';
        $stmt = $this->db->prepare(
            'SELECT withdrawn_at FROM documents WHERE id = :id AND tenant_id = :tenant_id' . $lock
        );
        $stmt->execute([':id' => $documentId, ':tenant_id' => $tenantId]);

        $withdrawnAt = $stmt->fetchColumn();
        if ($withdrawnAt !== false && $withdrawnAt !== null) {
            throw RoutingRejectedException::because('This document has been withdrawn, so nothing further can happen on its routes.', ['code' => 'withdrawn']);
        }
    }

    /**
     * Append a `noted` event. Closes nothing, opens nothing.
     *
     * The correction mechanism: the trail has no update and no delete path, so a
     * mistaken note, a wrong unit or a misspelled name is answered by appending
     * beside it. Both rows survive, which is more useful as well as safer —
     * "this was corrected on the 14th" is itself a fact somebody may need.
     *
     * @param array<string, mixed> $route
     *
     * @return array{event: array<string, mixed>, resolved: int, delivered: int, decided: null}
     */
    private function appendNote(
        int $tenantId,
        int $actorId,
        array $route,
        ?string $note,
        bool $toAuthor,
    ): array {
        $routeId = (int) $route['id'];
        [$documentId, $subjectType, $subjectId] = self::routeSubject($route);
        $title = (string) $route['title'];

        if ($note === null || trim($note) === '') {
            throw RoutingRejectedException::because('A note needs some text — an empty note records nothing.', ['code' => 'note_empty']);
        }

        $version = $this->subjectVersion($tenantId, $subjectType, $subjectId, $actorId, false);

        // The note is attributed to the unit the author is acting from. Their
        // OPEN recipient row is preferred when they have one, because that is
        // the unit this document actually reached them through; otherwise their
        // primary membership, which is the best available answer for a raiser or
        // an observer who was never a recipient.
        $open = $this->recipients->findOpenForProfile($tenantId, $routeId, $actorId);
        $fromOuId = $open !== null
            ? $open['ou_id']
            : PrimaryMembershipOu::forProfile($this->db, $tenantId, $actorId);

        $eventId = $this->events->append($tenantId, $documentId, [
            'route_id' => $routeId,
            'step_id' => $open !== null ? (int) $open['step_id'] : null,
            'actor_profile_id' => $actorId,
            'action' => RouteAction::NOTED,
            'from_ou_id' => $fromOuId,
            'to_ou_id' => null,
            'note' => $note,
            'verdict' => null,
            // WHIT-919: FALSE keeps the note internal; it never reaches the author.
            'to_author' => $toAuthor,
            'subject_version' => $version['version'],
            'content_hash' => $version['content_hash'],
        ]);

        $event = $this->events->findById($eventId, $tenantId);
        if ($event === null) {
            throw new \RuntimeException('Routing note was appended but could not be read back.');
        }

        $this->broadcast(Events::DOCUMENT_ROUTE_ACTED, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'title' => $title,
            'action' => RouteAction::NOTED,
            'actor_profile_id' => $actorId,
            'step_id' => $open !== null ? (int) $open['step_id'] : null,
            'delivered' => 0,
            // A note reaches nobody: it closes nothing and opens nothing. The
            // key is present rather than absent so every routing broadcast has
            // one shape and a subscriber needs no special case for the verb that
            // happens to deliver to no one.
            'recipients' => [],
        ]);

        return ['event' => $event, 'resolved' => 0, 'delivered' => 0, 'decided' => null];
    }

    /**
     * Plan every step ONE ACT REACHES, walking on past each DELIVERY step
     * (#1054). Writes nothing.
     *
     * WHY A CHAIN AND NOT A STEP
     * --------------------------
     * A delivery step is satisfied by reaching it, so nobody standing on it will
     * ever forward the document. A version of this feature that closed a
     * delivery step's rows and stopped would therefore leave a delivery step in
     * the MIDDLE of a route as a silent dead end: every chain that reached it
     * would end, the trail would show a document that had travelled normally,
     * and no screen anywhere would report a problem. That is the exact failure
     * class this subsystem is written against, so "non-blocking" is implemented
     * as what it says — the document does not stop.
     *
     * Every stop is resolved from THE SAME actor and THE SAME unit, because
     * nobody in between acted. The people at a delivery step do not become the
     * origin of anything: substituting one of them would make the next step
     * resolve relative to somebody who was copied in, which is not a position
     * anybody authored.
     *
     * STILL A PURE READ, which is the property the whole engine is built on: one
     * event is appended afterwards already carrying its destination, and a
     * ceiling breach anywhere in the chain refuses before the trail is touched.
     * {@see issue()} records the argument in full.
     *
     * THE DESTINATION IS THE UNION. `to_ou_id` is set when every person the act
     * reached — across every stop — is in exactly ONE unit, and null otherwise.
     * That is {@see planStep()}'s rule generalised rather than a new one, and it
     * stays honest: an act that told a faculty and then opened a step in the
     * registry has no single destination, and naming one would make #947 item
     * 5's "passed through my unit" folder report a unit that was never involved.
     * For an ordinary route (one stop) it is identical to what planStep answers,
     * so nothing authored before this migration reads differently.
     *
     * @param array<string, mixed> $firstStep The step the act reaches first.
     *
     * @return array{stops: list<array{step: array<string, mixed>, members: list<ResolvedRecipient>}>,
     *               destinationOuId: int|null, finalise: array<string, mixed>|null}
     */
    private function planChain(
        int $tenantId,
        ?int $documentId,
        int $routeId,
        array $firstStep,
        ?int $actorId,
        ?int $actorOuId,
    ): array {
        $stops = [];
        $units = [];
        $seen = [];
        $step = $firstStep;
        $finalise = null;

        while (true) {
            $stepId = (int) $step['id'];

            if (isset($seen[$stepId])) {
                // Unreachable while {@see RouteStepRepository::findNext()}
                // answers by strictly increasing ordinal, which is why this is a
                // RuntimeException rather than a refusal a caller could act on.
                // It is here because the day that method is rewritten to follow
                // edges — which migration 112 explicitly leaves room for — a
                // cycle of delivery steps becomes expressible, and the failure it
                // would otherwise produce is an endless loop inside a request.
                throw new \RuntimeException(
                    'A chain of delivery steps revisited step ' . $stepId . '; route step succession must '
                    . 'be acyclic.'
                );
            }
            $seen[$stepId] = true;

            if (self::isFinalise($step)) {
                // WHIT-921: nobody is resolved at a finalise step. The engine
                // makes the final document once the act that got here commits,
                // and the step is always the last, so the chain ends here.
                $finalise = $step;
                break;
            }

            $plan = $this->planStep(
                $tenantId,
                $documentId,
                $routeId,
                $stepId,
                (int) $step['position'],
                $actorId,
                $actorOuId,
            );

            $stops[] = ['step' => $step, 'members' => $plan['members']];
            foreach ($plan['members'] as $member) {
                if ($member->ouId !== null) {
                    $units[$member->ouId] = true;
                }
            }

            if (!RouteSatisfaction::isDelivery($step['satisfied_by'] ?? null)) {
                break;
            }

            // A delivery step never branches: it cannot be a decision step, so it
            // has no edges, and its successor is the next authoring ordinal —
            // the same answer a plain forward gets, from the same method.
            $next = $this->steps->findNext($routeId, $tenantId, (int) $step['position']);
            if ($next === null) {
                // The ordinary shape of the motivating case: the last stage puts
                // the document in front of everybody and the route is done.
                break;
            }

            $step = $next;
        }

        return [
            'stops' => $stops,
            'destinationOuId' => count($units) === 1 ? (int) array_key_first($units) : null,
            'finalise' => $finalise,
        ];
    }

    /**
     * WHIT-1373: refuse to move on to a step nobody can do. With nothing left
     * open the route would finish there: approved by the step before, or over
     * with nobody asked. Nothing is written, so the same act goes through once
     * somebody holds the step.
     *
     * Only a step the route needs somebody at: one that decides, signs or stamps,
     * or that has to pass it on to a later step. A last step that is only read
     * holds up nothing, and neither does anything a rejection leads to.
     *
     * @param list<array{step: array<string, mixed>, members: list<ResolvedRecipient>}> $stops
     */
    private function assertSomebodyAt(int $tenantId, int $routeId, array $stops, ?string $decided = null): void
    {
        $last = $stops === [] ? null : $stops[count($stops) - 1];
        if ($last === null || $last['members'] !== [] || $decided === RouteVerdict::REJECTED) {
            return;
        }
        $step = $last['step'];
        if (($step['decision'] ?? false) === true
            || in_array($step['kind'] ?? null, [RouteStepKind::SIGN, RouteStepKind::STAMP], true)
            || $this->steps->findNext($routeId, $tenantId, (int) $step['position']) !== null) {
            throw RoutingRejectedException::nobodyAt(trim((string) ($step['label'] ?? '')));
        }
    }

    /**
     * Work out WHO a step reaches and WHERE the act is directed, writing nothing.
     *
     * Pure read, deliberately, and that is what lets the trail have no update
     * path: the event can be appended already carrying its `to_ou_id` instead of
     * being revised once the rule has answered. It also means a ceiling breach
     * is refused before a single row exists.
     *
     * `destinationOuId` is set when every person the act reached is in exactly
     * ONE unit, and null otherwise. The rule is generic — it holds for a
     * plugin's unit-scoped rule as much as for core's — and it is the honest
     * one: a distribution spanning three units has no single destination, and
     * naming one would make #947 item 5's "passed through my unit" folder report
     * a unit that was never involved.
     *
     * @return array{members: list<ResolvedRecipient>, destinationOuId: int|null}
     */
    private function planStep(
        int $tenantId,
        ?int $documentId,
        int $routeId,
        int $stepId,
        int $position,
        ?int $actorId,
        ?int $actorOuId,
    ): array {
        $step = $this->steps->findById($stepId, $tenantId);
        if ($step === null) {
            throw new \RuntimeException('Step could not be read back for planning.');
        }

        $resolved = $this->resolveStep($tenantId, $documentId, $routeId, $step, $position, $actorId, $actorOuId);
        // The security boundary for plugin-supplied rules, and it lives in
        // {@see ActiveMemberFilter} rather than here since #999 — a named user
        // group resolving its own rule needs the identical check, and two copies
        // of a security boundary are two things to update when the membership
        // model changes, with the missed one being the copy nobody was looking
        // at. The behaviour is unchanged: de-duplicate by profile, keep only
        // active members of THIS tenant, drop the rest rather than failing.
        $members = ActiveMemberFilter::apply($this->db, $tenantId, $resolved);

        $ceiling = $this->maxRecipientsPerStep($tenantId);
        if (count($members) > $ceiling) {
            // A refusal, not a truncation. Delivering to the first N of M
            // silently is the stored-list failure in another costume: it would
            // report success while omitting people, which is the single outcome
            // this whole item exists to prevent. The number is named because it
            // is tenant-configurable and therefore unknowable from outside.
            throw RoutingRejectedException::because(sprintf(
                "Step %d resolved to %d recipients, over this tenant's limit of %d for a single step. "
                . 'Narrow the rule, or raise documents.routing_max_recipients_per_step.',
                $position,
                count($members),
                $ceiling,
            ), ['code' => 'too_many_people', 'step' => $position, 'count' => count($members), 'limit' => $ceiling]);
        }

        $units = [];
        foreach ($members as $recipient) {
            if ($recipient->ouId !== null) {
                $units[$recipient->ouId] = true;
            }
        }

        return [
            'members' => $members,
            'destinationOuId' => count($units) === 1 ? (int) array_key_first($units) : null,
        ];
    }

    /**
     * Open the inbox rows for every stop one act reached, and CLOSE the ones
     * that were only ever going to be told (#1054).
     *
     * THE WHOLE OF "SATISFIED BY DELIVERY" IS THE TWO LINES THAT CLOSE A ROW
     * -----------------------------------------------------------------------
     * A delivery stop's rows are closed by `close()` naming THE EVENT THAT
     * CREATED THEM. That is deliberate, and it is what makes the close both
     * honest and unmistakable:
     *
     *  - NO NEW EVENT IS APPENDED. There is no verb for "the system delivered
     *    this", and inventing one out of the existing five would have the trail
     *    assert that a person did something they did not. What the trail says is
     *    exactly what happened: somebody issued or forwarded a document, and the
     *    recipient rows record who that reached.
     *
     *  - `closed_by_event_id = created_by_event_id` IS A SHAPE NO HUMAN ACT CAN
     *    PRODUCE. Acting closes a row with a LATER event than the one that
     *    opened it — always, because the act has to happen after the arrival.
     *    So a reader can tell the two apart from the row alone, without knowing
     *    anything about steps.
     *
     *  - AND THEY DO NOT HAVE TO. The authoritative answer is the STEP's
     *    `satisfied_by`, which is why the column is there: every row at a
     *    delivery step is delivery-closed by construction, so the inbox reads it
     *    off the join it already does rather than inferring it from a pointer
     *    comparison somebody could later break without noticing.
     *
     * THE ROW IS STILL WRITTEN, and that is not a formality. `document_route_
     * recipients` is the only place that records WHICH PEOPLE a rule actually
     * resolved to and when — rules resolve against the organisation as it stood
     * at that instant, and replaying one later answers a different question. Not
     * writing the row would make "who was told?" unanswerable for exactly the
     * distribution most likely to be asked about.
     *
     * @param list<array{step: array<string, mixed>, members: list<ResolvedRecipient>}> $stops
     * @return array{resolved: int, delivered: int,
     *               recipients: list<array{recipient_id: int, profile_id: int, step_id: int, satisfied_by: string}>}
     */
    private function openChain(
        int $tenantId,
        ?int $documentId,
        int $routeId,
        array $stops,
        ?int $parentRecipientId,
        int $eventId,
    ): array {
        $resolved = 0;
        $delivered = 0;
        $reached = [];

        foreach ($stops as $stop) {
            $step = $stop['step'];
            $stepId = (int) $step['id'];
            $satisfiedBy = RouteSatisfaction::isDelivery($step['satisfied_by'] ?? null)
                ? RouteSatisfaction::DELIVERY
                : RouteSatisfaction::ACT;

            $resolved += count($stop['members']);

            foreach ($stop['members'] as $member) {
                $id = $this->recipients->create($tenantId, [
                    'document_id' => $documentId,
                    'route_id' => $routeId,
                    'step_id' => $stepId,
                    'profile_id' => $member->profileId,
                    'ou_id' => $member->ouId,
                    // The ACTOR's row for every stop in the chain, including the
                    // ones after a delivery step. Nobody at a delivery step
                    // acted, so none of them produced anything — and this is
                    // what keeps `returned` meaningful: it goes back to the
                    // person who actually sent the document, not to somebody who
                    // was merely copied on the way past and has no open row to
                    // receive it.
                    'parent_recipient_id' => $parentRecipientId,
                    'created_by_event_id' => $eventId,
                ]);

                if ($id === null) {
                    // Another chain already put this item in front of them.
                    // Counted as resolved-but-not-delivered, and NOT announced:
                    // they hold it already, and telling somebody twice about one
                    // item is noise rather than safety.
                    continue;
                }

                $delivered++;

                if ($satisfiedBy === RouteSatisfaction::DELIVERY) {
                    // Closed by the event that opened it. See the docblock — the
                    // single mutation in the routing tables, setting one column
                    // to a real trail row id, so it cannot make a claim the
                    // trail does not already make.
                    $this->recipients->close($tenantId, $id, $eventId);
                }

                $reached[] = [
                    'recipient_id' => $id,
                    'profile_id' => $member->profileId,
                    'step_id' => $stepId,
                    'satisfied_by' => $satisfiedBy,
                ];
            }
        }

        // Both counts: `resolved` is what the rules answered across every stop,
        // `delivered` how many rows that became after de-duplicating against
        // chains that already reached those people.
        return ['resolved' => $resolved, 'delivered' => $delivered, 'recipients' => $reached];
    }

    /**
     * WHIT-1018: leave out the people the subject names in the step's
     * `exclude_named_in` questions (a project's supervisor, say). They are
     * never written as recipients, so they are not asked, not counted in the
     * quorum, and not printed among the approvals. Read from the subject as it
     * is now, so a supervisor changed on resubmit is the one left out.
     *
     * @param array<string, mixed>    $step
     * @param list<ResolvedRecipient> $resolved
     * @return list<ResolvedRecipient>
     */
    private function withoutNamedPeople(int $tenantId, int $routeId, array $step, array $resolved): array
    {
        $keys = RouteStepExclusions::decode($step['exclude_named_in'] ?? null);
        if ($keys === [] || $resolved === []) {
            return $resolved;
        }
        $route = $this->routes->findById($routeId, $tenantId);
        $provider = $route !== null ? $this->subjects?->get((string) ($route['subject_type'] ?? DocumentRouteSubject::TYPE)) : null;
        if (!$provider instanceof RouteSubjectPeopleInterface) {
            return $resolved;
        }
        $subjectId = (int) ($route['subject_id'] ?? $route['document_id'] ?? 0);
        // Key by key, so the printout can say through which question (P1).
        $named = [];
        foreach ($keys as $key) {
            foreach ($provider->peopleNamedIn($tenantId, $subjectId, [$key]) as $profileId) {
                $named[$profileId] ??= $key;
            }
            // Merge map A3: named by the act that is opening this step.
            if (isset($this->namingNow[$key])) {
                $named[$this->namingNow[$key]] ??= $key;
            }
        }

        $kept = [];
        $left = [];
        foreach ($resolved as $recipient) {
            if (isset($named[$recipient->profileId])) {
                $left[$recipient->profileId] = ['profile_id' => $recipient->profileId, 'key' => $named[$recipient->profileId]];
                continue;
            }
            $kept[] = $recipient;
        }
        // Design 3.4 P1: who was left out, for the printed "Not counted" line.
        if (!$this->previewing) {
            (new RouteLeftOut($this->db))->record($tenantId, (int) $step['id'], array_values($left));
        }

        return $kept;
    }

    /**
     * Ask the step's registered rule who it reaches.
     *
     * A kind nothing registered fails LOUDLY and by name. Migration 112
     * deliberately puts no foreign key on `rule_kind`, because the catalogue is
     * code rather than rows and an uninstalled plugin leaving steps behind is a
     * real state — so the failure has to say which kind is missing. Skipping
     * such a step would drop a whole class of people from a distribution and
     * report success.
     *
     * @param array<string, mixed> $step
     * @return list<ResolvedRecipient>
     */
    private function resolveStep(
        int $tenantId,
        ?int $documentId,
        int $routeId,
        array $step,
        int $position,
        ?int $actorId,
        ?int $actorOuId,
    ): array {
        $kind = (string) $step['rule_kind'];
        $resolver = $this->rules->get($kind);
        if ($resolver === null) {
            throw RoutingRejectedException::because(sprintf(
                "Step %d names the routing rule '%s', which nothing on this instance provides. "
                . 'The plugin that supplied it may have been removed.',
                $position,
                $kind,
            ), ['code' => 'rule_missing', 'step' => $position]);
        }

        /** @var array<string, mixed> $config */
        $config = is_array($step['rule_config']) ? $step['rule_config'] : [];

        $context = new RoutingRuleContext(
            tenantId: $tenantId,
            // WHIT-920: 0 on a route whose subject has no document yet. The SDK
            // context carries a document id until subject providers reach the
            // SDK (#1728); core's rules never read it.
            documentId: $documentId ?? 0,
            routeId: $routeId,
            stepId: (int) $step['id'],
            position: $position,
            actorProfileId: $actorId,
            actorOuId: $actorOuId,
            config: $config,
        );

        try {
            return $this->withoutNamedPeople($tenantId, $routeId, $step, $resolver->resolve($context));
        } catch (InvalidArgumentException $e) {
            // The rule is telling the caller its config is unusable, in words
            // written for them. Same treatment as authoring-time validation.
            throw RoutingRejectedException::because(sprintf('Step %d: %s', $position, $e->getMessage()), RouteStepRefused::detailsOf($e, $position, $resolver));
        } catch (Throwable $e) {
            // A resolver failing at RUN time is plugin code misbehaving, not a
            // message for the caller — so its text is logged and withheld. The
            // caller is told which step could not be resolved, which is what
            // they can act on, and nothing is committed: a half-resolved
            // distribution is worse than a refused one.
            error_log("[DocumentRouter] routing rule '{$kind}' failed to resolve: " . $e->getMessage());

            throw RoutingRejectedException::because(sprintf(
                "Step %d could not be resolved by the routing rule '%s'.",
                $position,
                $kind,
            ), ['code' => 'step_unresolved', 'step' => $position]);
        }
    }

    /**
     * Validate every declared step, then hand back the normalized list.
     *
     * Nothing is written until this returns, so a route is never half-built.
     *
     * `validate()` is the rule's own, and its message reaches the author
     * verbatim — see {@see RoutingRejectedException} for why that text needs a
     * field of its own rather than travelling as a throwable message.
     *
     * #1014 adds three more things a step may declare, and each one is REFUSED
     * rather than ignored when it cannot mean anything — see the checks below.
     * An ignored declaration is a stored intention that silently does nothing,
     * which is the failure this whole subsystem is written against.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<array{rule_kind: string, rule_config: array<string, mixed>, label: ?string,
     *                    decision: bool, decision_quorum: ?string, satisfied_by: string,
     *                    allow_send_back: bool, edges: array<string, int>, kind: ?string,
     *                    sign_capacity: ?string, sign_on_behalf_of: ?string,
     *                    final_template_id: ?int, inputs: list<array<string, mixed>>,
     *                    exclude_named_in: list<string>, opinion_role_id: ?int, opinion_days: int,
     *                    first_act_closes: bool, answer_days: ?int, stamp_id?: ?int}>
     */
    private function validateSteps(int $tenantId, array $steps): array
    {
        if ($steps === []) {
            throw RoutingRejectedException::because(
                'A route needs at least one step. A route with none would issue a document to nobody '
                . 'and record it as sent.',
                ['code' => 'no_steps']
            );
        }

        $maxSteps = $this->maxSteps($tenantId);
        if (count($steps) > $maxSteps) {
            throw RoutingRejectedException::because(sprintf(
                "This route declares %d steps, over this tenant's limit of %d. "
                . 'Raise documents.routing_max_steps if the route genuinely needs them.',
                count($steps),
                $maxSteps,
            ), ['code' => 'too_many_steps', 'count' => count($steps), 'limit' => $maxSteps]);
        }

        $finaliseSteps = array_filter(
            $steps,
            static fn (array $step): bool => ($step['kind'] ?? null) === RouteStepKind::FINALISE,
        );
        if (count($finaliseSteps) > 1) {
            throw RoutingRejectedException::because(
                'A route makes one final document, so it can have only one final document step.'
            );
        }

        $out = [];
        foreach ($steps as $i => $step) {
            $position = $i + 1;

            // WHIT-921: a finalise step names no rule, so it is checked on its own.
            if (($step['kind'] ?? null) === RouteStepKind::FINALISE) {
                $out[] = $this->validateFinaliseStep($tenantId, $step, $position, count($steps));
                continue;
            }
            if (($step['final_template_id'] ?? null) !== null) {
                throw RoutingRejectedException::because(
                    "Step {$position}: 'final_template_id' only means something on the final document step."
                );
            }

            $kind = $step['rule_kind'] ?? null;
            if (!is_string($kind) || $kind === '') {
                throw RoutingRejectedException::because(
                    "Step {$position} must name a routing rule in 'rule_kind'."
                );
            }
            if (!RoutingRuleRegistry::isValidKind($kind)) {
                throw RoutingRejectedException::because(
                    "Step {$position}: '{$kind}' is not a well-formed routing rule kind."
                );
            }

            $resolver = $this->rules->get($kind);
            if ($resolver === null) {
                throw RoutingRejectedException::because(sprintf(
                    "Step %d names the routing rule '%s', which nothing on this instance provides.",
                    $position,
                    $kind,
                ), ['code' => 'rule_missing', 'step' => $position]);
            }

            $config = $step['rule_config'] ?? [];
            if (!is_array($config)) {
                throw RoutingRejectedException::because(
                    "Step {$position}: 'rule_config' must be an object."
                );
            }

            try {
                $resolver->validate($config);
            } catch (InvalidArgumentException $e) {
                throw RoutingRejectedException::because(sprintf('Step %d: %s', $position, $e->getMessage()), RouteStepRefused::detailsOf($e, $position, $resolver));
            }

            $label = $step['label'] ?? null;
            if ($label !== null && !is_string($label)) {
                throw RoutingRejectedException::because("Step {$position}: 'label' must be a string when present.");
            }

            $decision = $step['decision'] ?? false;
            if (!is_bool($decision)) {
                throw RoutingRejectedException::because(
                    "Step {$position}: 'decision' must be true or false when present."
                );
            }

            // WHIT-922: `kind` is needed only for the kinds the older fields
            // cannot express. `sign` is the one that can be authored today.
            $stepKind = $step['kind'] ?? null;
            if ($stepKind !== null && (!is_string($stepKind) || !RouteStepKind::isValid($stepKind))) {
                throw RoutingRejectedException::because(sprintf(
                    "Step %d: 'kind' must be one of: %s.",
                    $position,
                    implode(', ', RouteStepKind::all()),
                ));
            }
            // #1729: a stamp step names the company stamp it asks for. Only a
            // holder of that stamp can answer it, and they answer it as a
            // signing step is answered: apply it, decline, or send it back.
            $isStamp = $stepKind === RouteStepKind::STAMP;
            $stampId = null;
            if ($isStamp) {
                $stampId = $step['stamp_id'] ?? null;
                if (!is_int($stampId) || !$this->isActiveStamp($tenantId, $stampId)) {
                    throw RoutingRejectedException::because(sprintf(
                        "Step %d is a stamp step: 'stamp_id' must name one of this workspace's company stamps.",
                        $position,
                    ));
                }
                if (($step['sign_capacity'] ?? null) !== null || ($step['sign_on_behalf_of'] ?? null) !== null) {
                    throw RoutingRejectedException::because(
                        "Step {$position}: a stamp stands for its own legal name, so it takes no "
                        . "'sign_capacity' or 'sign_on_behalf_of'."
                    );
                }
                if ($decision || ($step['satisfied_by'] ?? RouteSatisfaction::ACT) !== RouteSatisfaction::ACT) {
                    throw RoutingRejectedException::because(sprintf(
                        'Step %d is a stamp step, so it is neither a decision step nor satisfied by delivery: '
                        . 'a holder answers it by applying the stamp.',
                        $position,
                    ));
                }
                foreach (['on_approved', 'on_rejected'] as $edgeKey) {
                    if (($step[$edgeKey] ?? null) !== null) {
                        throw RoutingRejectedException::because(
                            "Step {$position}: a stamp step continues to the next step when stamped and ends the "
                            . "route when declined, so it takes no '{$edgeKey}'."
                        );
                    }
                }
                $stampQuorum = $step['decision_quorum'] ?? null;
                if ($stampQuorum !== null && $stampQuorum !== RouteQuorum::ALL && $stampQuorum !== RouteQuorum::ANY) {
                    throw RoutingRejectedException::because(
                        "Step {$position}: a stamp step needs every holder it reaches ('all') or any one of them ('any')."
                    );
                }
            } elseif (($step['stamp_id'] ?? null) !== null) {
                throw RoutingRejectedException::because(
                    "Step {$position}: 'stamp_id' only means something on a stamp step."
                );
            }
            $isSign = $stepKind === RouteStepKind::SIGN;
            $signCapacity = null;
            $signOnBehalfOf = null;
            if ($isSign) {
                if ($decision || ($step['satisfied_by'] ?? RouteSatisfaction::ACT) !== RouteSatisfaction::ACT) {
                    throw RoutingRejectedException::because(sprintf(
                        'Step %d is a signing step, so it is neither a decision step nor satisfied by delivery: '
                        . 'its signers answer it by signing.',
                        $position,
                    ));
                }
                foreach (['on_approved', 'on_rejected'] as $edgeKey) {
                    if (($step[$edgeKey] ?? null) !== null) {
                        throw RoutingRejectedException::because(
                            "Step {$position}: a signing step continues to the next step when signed and ends the "
                            . "route when declined, so it takes no '{$edgeKey}'."
                        );
                    }
                }
                $signQuorum = $step['decision_quorum'] ?? null;
                if ($signQuorum !== null && $signQuorum !== RouteQuorum::ALL && $signQuorum !== RouteQuorum::ANY) {
                    throw RoutingRejectedException::because(
                        "Step {$position}: a signing step needs every signer ('all') or any one of them ('any')."
                    );
                }
                $signCapacity = self::signText($step['sign_capacity'] ?? null, $position, 'sign_capacity');
                $signOnBehalfOf = self::signText($step['sign_on_behalf_of'] ?? null, $position, 'sign_on_behalf_of');
            } elseif (($step['sign_capacity'] ?? null) !== null || ($step['sign_on_behalf_of'] ?? null) !== null) {
                throw RoutingRejectedException::because(
                    "Step {$position}: 'sign_capacity' and 'sign_on_behalf_of' only mean something on a signing step."
                );
            }

            // #1054. WHAT SETTLES THIS STEP, defaulting to what every step has
            // always meant.
            $satisfiedBy = $step['satisfied_by'] ?? RouteSatisfaction::fallback();
            if (!is_string($satisfiedBy) || !RouteSatisfaction::isValid($satisfiedBy)) {
                throw RoutingRejectedException::because(sprintf(
                    "Step %d: 'satisfied_by' must be one of: %s.",
                    $position,
                    implode(', ', RouteSatisfaction::all()),
                ));
            }

            if ($satisfiedBy === RouteSatisfaction::DELIVERY && $decision) {
                // THE ONE COMBINATION THAT CANNOT MEAN ANYTHING, and it is
                // refused here rather than left to fail later, because later it
                // would not fail at all — it would sit there looking like an
                // approval nobody had got round to.
                //
                // A quorum is counted over the recipient rows one act opened
                // (migration 119). A delivery step closes every one of those rows
                // the instant it creates them, so there would be nobody holding
                // an item, nobody able to answer, and no act that could ever
                // settle the gate. The route would stop at a step whose whole
                // point was not to stop it.
                throw RoutingRejectedException::because(sprintf(
                    'Step %d asks to be satisfied by delivery AND to be a decision step. It cannot be '
                    . 'both: a decision needs somebody holding the item to answer it, and a delivery step '
                    . 'closes every item the moment it is sent. Drop one of the two.',
                    $position,
                ));
            }

            $quorum = $step['decision_quorum'] ?? null;
            if ($quorum !== null) {
                if (!is_string($quorum) || !RouteQuorum::isValid($quorum)) {
                    throw RoutingRejectedException::because(sprintf(
                        "Step %d: 'decision_quorum' must be one of: %s.",
                        $position,
                        implode(', ', RouteQuorum::all()),
                    ));
                }
                if (!$decision && !$isSign && !$isStamp) {
                    // Refused, not ignored. A quorum on a step that demands no
                    // verdict is a number nothing ever reads, and the author
                    // believes they have configured an approval.
                    throw RoutingRejectedException::because(
                        "Step {$position}: 'decision_quorum' only means something on a decision step. "
                        . "Set 'decision' to true, or drop the quorum."
                    );
                }
            }

            $edges = [];
            foreach (RouteVerdict::all() as $verdict) {
                $key = 'on_' . $verdict;
                $target = $step[$key] ?? null;
                if ($target === null) {
                    continue;
                }
                if ($verdict === RouteVerdict::REJECTED && is_int($target)
                    && (($steps[$target - 1]['kind'] ?? null) === RouteStepKind::FINALISE)) {
                    // WHIT-921: a final document is made from what was approved.
                    throw RoutingRejectedException::because(
                        "Step {$position}: a rejection cannot lead to the final document."
                    );
                }
                if (!$decision) {
                    throw RoutingRejectedException::because(
                        "Step {$position}: '{$key}' only means something on a decision step, because nothing "
                        . 'else can produce a verdict to follow it. Set \'decision\' to true, or drop the edge.'
                    );
                }
                if (!is_int($target)) {
                    throw RoutingRejectedException::because(
                        "Step {$position}: '{$key}' must be the 1-based position of another step in this route."
                    );
                }
                if ($target < 1 || $target > count($steps)) {
                    throw RoutingRejectedException::because(sprintf(
                        "Step %d: '%s' points at position %d, which this route does not have "
                        . '(it declares %d steps).',
                        $position,
                        $key,
                        $target,
                        count($steps),
                    ));
                }
                if ($target === $position) {
                    // A self-edge is the one graph shape with no reading at all:
                    // the step would re-open itself for the people who just
                    // decided it, for ever, with no act able to leave it. Edges
                    // pointing BACKWARDS are legal and intended — 'rejected goes
                    // back to the author for correction' is the main reason this
                    // table exists.
                    throw RoutingRejectedException::because(
                        "Step {$position}: '{$key}' cannot point at the step itself."
                    );
                }
                $edges[$verdict] = $target;
            }

            // WHIT-919: a route design can turn send-back off for a step. On
            // unless the design says otherwise.
            $allowSendBack = $step['allow_send_back'] ?? true;
            if (!is_bool($allowSendBack)) {
                throw RoutingRejectedException::because(sprintf(
                    "Step %d: 'allow_send_back' must be true or false.",
                    $position,
                ));
            }

            // WHIT-1016: values the person acting here fills in before approving.
            $namedKind = $isSign ? RouteStepKind::SIGN : ($isStamp ? RouteStepKind::STAMP : null);
            try {
                $inputs = RouteStepInputs::parse($step['inputs'] ?? null);
                RouteStepInputs::assertAllowed(
                    $inputs,
                    $satisfiedBy,
                    $namedKind,
                );
                // WHIT-1018: people named in these questions are left out here.
                $excludeNamedIn = RouteStepExclusions::parse($step['exclude_named_in'] ?? null);
                // WHIT-1712: whose opinion may be asked for here.
                $opinions = RouteStepOpinions::parse($step, $decision, $satisfiedBy, $namedKind);
            } catch (InvalidArgumentException $e) {
                throw RoutingRejectedException::because(sprintf('Step %d: %s', $position, $e->getMessage()), RouteStepRefused::detailsOf($e, $position));
            }

            /** @var array<string, mixed> $config */
            $out[] = [
                'rule_kind' => $kind,
                'rule_config' => $config,
                'label' => is_string($label) && trim($label) !== '' ? trim($label) : null,
                'decision' => $decision,
                'decision_quorum' => is_string($quorum) ? $quorum : null,
                'satisfied_by' => $satisfiedBy,
                'allow_send_back' => $allowSendBack,
                'edges' => $edges,
                'kind' => $namedKind,
                'sign_capacity' => $signCapacity,
                'sign_on_behalf_of' => $signOnBehalfOf,
                'final_template_id' => null,
                'inputs' => $inputs,
                'exclude_named_in' => $excludeNamedIn,
                'stamp_id' => $stampId,
            ] + $opinions;
        }

        return $out;
    }

    /** Whether a company stamp is this workspace's and not archived (#1729). */
    private function isActiveStamp(int $tenantId, int $stampId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM company_stamps WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $stampId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    /** A sign step's capacity or on-behalf-of: optional, trimmed, at most 200 characters. */
    private static function signText(mixed $value, int $position, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || mb_strlen(trim($value)) > 200) {
            throw RoutingRejectedException::because(
                "Step {$position}: '{$field}' must be text of 200 characters or fewer."
            );
        }

        return trim($value) === '' ? null : trim($value);
    }

    /**
     * A finalise step (WHIT-921): last, at most one, nobody acts on it, and only
     * where a PDF can be made.
     *
     * @param array<string, mixed> $step
     * @return array{rule_kind: string, rule_config: array<string, mixed>, label: ?string,
     *               decision: bool, decision_quorum: ?string, satisfied_by: string,
     *               allow_send_back: bool, edges: array<string, int>, kind: ?string,
     *               sign_capacity: ?string, sign_on_behalf_of: ?string, final_template_id: ?int,
     *               inputs: list<array<string, mixed>>, exclude_named_in: list<string>,
     *               opinion_role_id: ?int, opinion_days: int, first_act_closes: bool, answer_days: ?int}
     *
     * @throws RoutingRejectedException
     */
    private function validateFinaliseStep(int $tenantId, array $step, int $position, int $count): array
    {
        if ($position !== $count) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d makes the final document, so it must be the last step. A route has one final document, '
                . 'made once everything before it is done.',
                $position,
            ));
        }
        if ($this->finaliser === null || !$this->finaliser->isAvailable($tenantId)) {
            throw RoutingRejectedException::because(
                'This route ends with a final document, but PDFs can\'t be made on this install. '
                . 'Remove the final document step, or ask your administrator to set up the render service.',
                ['code' => 'final_unavailable']
            );
        }
        if (($step['decision'] ?? false) !== false || ($step['decision_quorum'] ?? null) !== null
            || ($step['on_approved'] ?? null) !== null || ($step['on_rejected'] ?? null) !== null) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d makes the final document. Nobody acts on it, so it is not a decision and leads nowhere.',
                $position,
            ));
        }
        if (($step['inputs'] ?? []) !== [] && ($step['inputs'] ?? null) !== null) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d makes the final document. Nobody acts on it, so it cannot ask for values.',
                $position,
            ));
        }
        if (($step['exclude_named_in'] ?? []) !== [] && ($step['exclude_named_in'] ?? null) !== null) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d makes the final document. It reaches nobody, so it has nobody to leave out.',
                $position,
            ));
        }
        $satisfiedBy = $step['satisfied_by'] ?? RouteSatisfaction::ACT;
        if ($satisfiedBy !== RouteSatisfaction::ACT) {
            throw RoutingRejectedException::because(sprintf(
                'Step %d makes the final document, so it sends nothing to anybody.',
                $position,
            ));
        }
        $label = $step['label'] ?? null;
        if ($label !== null && !is_string($label)) {
            throw RoutingRejectedException::because("Step {$position}: 'label' must be a string when present.");
        }
        $templateId = $step['final_template_id'] ?? null;
        if ($templateId !== null && (!is_int($templateId) || $templateId < 1)) {
            throw RoutingRejectedException::because(
                "Step {$position}: 'final_template_id' must be the id of a document template."
            );
        }

        // The approval certificate's options, carried from the route template
        // and checked again (ApprovalCertificate::config()).
        $config = is_array($step['rule_config'] ?? null) ? $step['rule_config'] : [];
        try {
            $certificate = \Whity\Core\Form\Print\ApprovalCertificate::config($config['certificate'] ?? null);
            $opinions = RouteStepOpinions::parse($step, false, RouteSatisfaction::ACT, RouteStepKind::FINALISE);
        } catch (\InvalidArgumentException $e) {
            throw RoutingRejectedException::because("Step {$position}: " . $e->getMessage(), RouteStepRefused::detailsOf($e, $position));
        }

        return [
            'rule_kind' => RouteStepKind::FINALISE_RULE,
            'rule_config' => $certificate !== [] ? ['certificate' => $certificate] : [],
            'label' => is_string($label) && trim($label) !== '' ? trim($label) : null,
            'decision' => false,
            'decision_quorum' => null,
            'satisfied_by' => RouteSatisfaction::ACT,
            // Nobody holds an item here, so there is nobody to send it back.
            'allow_send_back' => false,
            'edges' => [],
            'kind' => RouteStepKind::FINALISE,
            'sign_capacity' => null,
            'sign_on_behalf_of' => null,
            'final_template_id' => $templateId,
            'inputs' => [],
            'exclude_named_in' => [],
        ] + $opinions;
    }

    /**
     * Per-tenant, then global, then the registry default. Never hardcoded.
     */
    private function maxSteps(int $tenantId): int
    {
        return $this->positiveSetting($tenantId, SettingsRegistry::DOCUMENTS_ROUTING_MAX_STEPS);
    }

    private function maxRecipientsPerStep(int $tenantId): int
    {
        return $this->positiveSetting($tenantId, SettingsRegistry::DOCUMENTS_ROUTING_MAX_RECIPIENTS_PER_STEP);
    }

    /**
     * Resolve a numeric ceiling through the settings chain.
     *
     * `effective()` already layers the tenant override over the global value;
     * the registry default is the last resort, for a database whose settings
     * rows have not been seeded. A non-numeric or non-positive stored value
     * falls back to the default rather than disabling the ceiling: a "0" typed
     * into a settings field must not silently mean "no limit".
     */
    private function positiveSetting(int $tenantId, string $key): int
    {
        $effective = $this->settings->effective($tenantId);
        $raw = $effective[$key] ?? null;
        if (is_string($raw) && preg_match('/^\d+$/', $raw) === 1 && (int) $raw > 0) {
            return (int) $raw;
        }

        $default = SettingsRegistry::defaults()[$key] ?? '1';

        return max(1, (int) $default);
    }

    /**
     * One of the route events plugins read (SDK 1.94): ids only, after the commit.
     *
     * @param array<string, mixed> $extra
     */
    private function broadcastRoute(
        string $event,
        int $tenantId,
        ?int $documentId,
        string $subjectType,
        int $subjectId,
        int $routeId,
        ?int $actorId,
        int $eventId,
        array $extra = [],
    ): void {
        $this->broadcast($event, $tenantId, $documentId, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'route_id' => $routeId,
            'actor_profile_id' => $actorId,
            'event_id' => $eventId,
        ] + $extra);
    }

    /** `submission.reviewed` and its `.async` twin, for answers the office entered at a step. */
    private function announceSubmissionReviewed(int $tenantId, int $submissionId, ?int $actorId, int $routeId, int $stepId, ?string $decided): void
    {
        if ($this->hooks === null) {
            return;
        }
        $stmt = $this->db->prepare('SELECT form_id FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $submissionId]);
        $formId = $stmt->fetchColumn();
        if ($formId === false) {
            return;
        }

        \Whity\Core\Form\SubmissionEvents::announce($this->hooks, Events::SUBMISSION_REVIEWED, $tenantId, $submissionId, (int) $formId, $actorId, [
            'route_id' => $routeId,
            'step_id' => $stepId,
            'decided' => $decided,
        ]);
    }

    /** `route.completed`, when the act just committed left nothing open on the route. */
    private function announceIfCompleted(
        int $tenantId,
        ?int $documentId,
        string $subjectType,
        int $subjectId,
        int $routeId,
        ?int $actorId,
        int $eventId,
    ): void {
        if ($this->hooks === null || $this->recipients->hasOpenOnRoute($tenantId, $routeId)) {
            return;
        }

        $this->broadcastRoute(Events::ROUTE_COMPLETED, $tenantId, $documentId, $subjectType, $subjectId, $routeId, $actorId, $eventId, [
            'outcome' => $this->events->latestVerdictOnRoute($routeId, $tenantId),
        ]);
    }

    /**
     * Emit one appended trail event onto the platform's durable event spine.
     *
     * AFTER the commit, and never inside the transaction — see the class
     * docblock. `dispatchAsync` persists to `domain_events` + the outbox relay
     * (migration 066) and is documented as non-critical, but a plugin listener
     * runs synchronously inside it, and one that throws inside our transaction
     * would roll back a routing act that had already succeeded.
     *
     * The `.async` suffix is the convention `HookManager::dispatchAsync()`
     * derives its aggregate from; the aggregate is the DOCUMENT, because a
     * routing event is something that happened to a document and that is what a
     * consumer will be watching.
     *
     * @param array<string, mixed> $payload
     */
    private function broadcast(string $event, int $tenantId, ?int $documentId, array $payload): void
    {
        $hooks = $this->hooks;
        if ($hooks === null) {
            return;
        }

        $full = $payload + [
            'id' => $documentId,
            'document_id' => $documentId,
            'tenant_id' => $tenantId,
        ];
        // A caller that holds its own transaction (a quote, an invoice) isn't
        // saved yet: nobody is told before it is, or at all when it fails.
        \Whity\Database\AfterCommit::run($this->db, static fn () => self::send($hooks, $event, $full));
    }

    /** @param array<string, mixed> $full */
    private static function send(HookManager $hooks, string $event, array $full): void
    {
        // THE SYNCHRONOUS HALF, AND WHY IT IS NOT REDUNDANT (#1054).
        //
        // `dispatchAsync()` PERSISTS an event; it does not run listeners. Nothing
        // in this codebase drains `event_outbox` yet, so a subscriber registered
        // with `HookManager::listen()` against a routing event would never have
        // been called at all — it would have looked wired up, logged nothing and
        // done nothing. #1054 predicted "a subscriber is what is missing"; the
        // accurate version is that a subscriber had nothing to subscribe TO.
        //
        // So routing now emits BOTH, which is the shape every other core writer
        // already uses ({@see \Whity\Api\OusApiHandler}, {@see
        // \Whity\Api\RolesApiHandler}): `x` synchronously for listeners, and
        // `x.async` onto the durable spine for the relay. One trail, two
        // broadcasts of it, and neither is ever read as authoritative.
        //
        // TWO try/catch BLOCKS, not one. A plugin listener that throws inside
        // the first must not cost us the durable append in the second — the
        // spine is the record that survives a bad listener, so it is exactly the
        // thing that must not share a failure path with one.
        try {
            $hooks->dispatch($event, $full);
        } catch (Throwable $e) {
            // AFTER THE COMMIT, and this is why the class docblock insists on
            // that ordering: a listener runs synchronously right here, and one
            // that threw inside our transaction would roll back a routing act
            // that had already succeeded. A person told they had forwarded
            // something, who had not, is a far worse outcome than a notification
            // nobody sent.
            error_log('[DocumentRouter] a listener on a routing event failed: ' . $e->getMessage());
        }

        try {
            $hooks->dispatchAsync($event . '.async', $full);
        } catch (Throwable $e) {
            // The trail is already committed and is the system of record. A
            // broadcast that could not be recorded is a missed notification, not
            // a lost routing act, so it is logged and swallowed rather than
            // turning a successful forward into a 500 for the person who did it.
            error_log('[DocumentRouter] emitting a routing event to the spine failed: ' . $e->getMessage());
        }
    }
}
