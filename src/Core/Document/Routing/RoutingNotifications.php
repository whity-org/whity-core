<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use Throwable;
use Whity\Core\Form\FormSentBackEmail;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Turns a routing broadcast into notifications (#1054).
 *
 * This class is deliberately thin, and its thinness is the point — the same
 * point {@see DocumentRoutingInboxSource} makes one file over. It is not a
 * delivery channel and it is emphatically not a document-specific mailer: it
 * reads an event the engine already emits, works out who should be told and over
 * which channels, and hands each one to {@see NotificationDispatcher}, which has
 * owned per-channel delivery, retry, templating and per-user preferences since
 * long before routing existed.
 *
 * WHY THIS EXISTS AT ALL RATHER THAN A CALL FROM THE ENGINE
 * ---------------------------------------------------------
 * {@see DocumentRouter} is the system of record for what happened to a document.
 * Its job ends when the trail and the recipient rows are right. A notification is
 * a CONSEQUENCE of that, it can fail without the routing act being wrong, and the
 * next consequence somebody wants — a webhook, a digest, an SMS to a duty phone —
 * must not mean editing the engine again. So the engine broadcasts and this
 * subscribes, which is also what lets a plugin add its own consumer beside this
 * one without core knowing.
 *
 * THE EVENT IT LISTENS TO IS THE SYNCHRONOUS ONE, AND THAT IS NOT AN OVERSIGHT
 * ----------------------------------------------------------------------------
 * #1054 records that routing events "are already published" through
 * `HookManager::dispatchAsync()`, and that only a subscriber was missing. The
 * first half is true and the second is half true, in a way worth writing down
 * because believing it would have produced a feature that looked wired up and did
 * nothing at all:
 *
 *   `dispatchAsync()` PERSISTS an event to `domain_events` and the outbox
 *   (migration 066). IT RUNS NO LISTENERS. And nothing in this codebase drains
 *   the outbox yet — {@see \Whity\Core\Events\DomainEventStore} has the whole
 *   reserve / relay / dead-letter API, and no worker calls it.
 *
 * A listener bound to `document.routed.async` would therefore never have been
 * invoked. So {@see DocumentRouter::broadcast()} now emits BOTH — `document.routed`
 * synchronously for listeners and `document.routed.async` onto the durable spine
 * — which is exactly the pair every other core writer already emits
 * ({@see \Whity\Api\OusApiHandler}, {@see \Whity\Api\RolesApiHandler}). This
 * class binds to the synchronous name.
 *
 * IT RUNS AFTER THE COMMIT. The engine dispatches outside its own transaction,
 * deliberately, so nothing this class does can roll back a routing act that has
 * already succeeded. Every failure here is caught and logged: a person who was
 * not e-mailed still holds their item, and a document that could not be announced
 * was still routed.
 *
 * WHO IS TOLD COMES FROM THE EVENT, NEVER FROM A RE-READ
 * ------------------------------------------------------
 * The payload carries `recipients` — who the act reached, and whether each of
 * them is being ASKED for anything. Re-deriving that here by querying the open
 * recipient rows would be wrong in exactly the case this whole issue is about: a
 * DELIVERY step's rows are already closed by the time any listener runs, so the
 * query would find nobody and would announce nothing to the very people the step
 * existed to tell.
 *
 * THE STEP SAYS WHAT; THE TENANT SAYS HOW
 * ---------------------------------------
 * Which notification TYPE a person gets follows from the step's
 * {@see RouteSatisfaction} — being told and being asked are different messages
 * and must not read alike. Which CHANNELS it goes out on comes from
 * `documents.routing_notification_channels`, resolved per-tenant, then global,
 * then the registry default, and narrowed again per person by
 * {@see \Whity\Core\Notification\NotificationPreferenceResolver} inside the
 * dispatcher. Nothing about a channel appears on a route step, which is what lets
 * an operator move a tenant from in-app to e-mail without re-authoring a single
 * route.
 *
 * Neither type is TRANSACTIONAL, so both can be muted per profile. That is right:
 * a circular is not a password reset. The routing RECORD is unaffected either
 * way — the recipient row still says the person was reached, because being
 * notified and being sent something are different facts, and only one of them is
 * the organisation's record.
 *
 * STATELESS between calls, so it is safe on a long-lived worker.
 */
final class RoutingNotifications
{
    /**
     * "You are holding this, and something is expected of you."
     *
     * Sent to everybody an act opened an OPEN recipient row for — an ordinary
     * circulation step, a decision step, and the predecessor a `returned` handed
     * the document back to.
     */
    public const TYPE_AWAITING = 'document.routing.awaiting';

    /**
     * "This was sent to you. There is nothing to do."
     *
     * Sent to everybody a {@see RouteSatisfaction::DELIVERY} step reached. A
     * SEPARATE type rather than a flag on the first, for two reasons that both
     * bite:
     *
     *  - the words differ, and telling three hundred instructors that a policy
     *    circular "is waiting for you" produces three hundred people looking for
     *    a button that is not there — their item was closed the instant it was
     *    created, and every act on it is a 422;
     *  - preferences are keyed on `(type, channel)`, so two types are what lets a
     *    person keep the notifications that ask them for something and mute the
     *    ones that do not. One type carrying a flag inside `data` could not be
     *    muted separately, because the preference layer never opens `data`.
     */
    public const TYPE_DELIVERED = 'document.routing.delivered';

    /**
     * "The person who sent this to you took it back." (WHIT-1856). A type of its
     * own, so it is not muted with the ones that ask for something.
     */
    public const TYPE_TAKEN_BACK = 'document.routing.taken_back';

    /** "The person who sent this to you changed what they sent." (WHIT-1856). */
    public const TYPE_CHANGED = 'document.routing.changed';

    /** "The person who sent this on asks you to return it." (WHIT-1856). */
    public const TYPE_RETURN_ASKED = 'document.routing.return_asked';

    /**
     * "4 requests were moved to you." (WHIT-1957). Its own kind, because Updates leaves
     * out {@see self::TYPE_AWAITING}: with that one, nobody would see it in the app.
     */
    public const TYPE_MOVED = 'document.routing.moved';

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly SettingsService $settings,
        /**
         * E2: when set, {@see SignRequestEmail} emails people at a `sign` step,
         * so their routing notice leaves `email` out (one email, not two).
         */
        private readonly ?\PDO $signRequestsEmailed = null,
        /**
         * WHIT-1856: which application a notice is about, by its title and who
         * sent it. Everybody a route reaches may open both. Without it a notice
         * names the form only.
         */
        private readonly ?SubmissionNames $submissions = null,
        /** WHIT-1859: when set, it emails what is passed on along the easy review pages, with the summary. */
        private readonly ?\Whity\Core\Document\RouteTemplate\GuidedReviewEmail $reviewsEmailed = null,
        /** Null tells no stand-in (WHIT-2104). */
        private readonly ?RouteRecipientRepository $recipients = null,
    ) {
    }

    /**
     * Bind to the two routing events. Both carry the same `recipients` shape, so
     * one handler serves them.
     */
    public function subscribe(HookManager $hooks): void
    {
        $hooks->listen(\Whity\Sdk\Hooks\Events::DOCUMENT_ROUTED, [$this, 'onRoutingEvent']);
        $hooks->listen(\Whity\Sdk\Hooks\Events::DOCUMENT_ROUTE_ACTED, [$this, 'onRoutingEvent']);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function onRoutingEvent(array $data, array $context): array
    {
        try {
            $this->announce($data);
        } catch (Throwable $e) {
            // FAIL-SOFT, for the same reason the engine dispatches after its
            // commit: the routing act has already happened and is already
            // recorded. Letting a notification failure escape would turn a
            // successful forward into a 500 for the person who made it, and they
            // would reasonably conclude the document had not moved.
            error_log('[RoutingNotifications] announcing a routing event failed: ' . $e->getMessage());
        }

        // The payload back unchanged. A hook callback returns what it was given
        // unless it means to modify it, and this one only observes.
        return $data;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function announce(array $payload): void
    {
        // WHIT-1856: about what somebody already has, or had, rather than a new item.
        $about = match ($payload['action'] ?? null) {
            RouteAction::TAKEN_BACK => [self::TYPE_TAKEN_BACK, 'taken_from'],
            RouteAction::CHANGED => [self::TYPE_CHANGED, 'changed_for'],
            RouteAction::RETURN_ASKED => [self::TYPE_RETURN_ASKED, 'return_asked_of'],
            default => null,
        };
        if ($about !== null) {
            $this->announceToHolders($payload, ...$about);

            return;
        }
        $recipients = $payload['recipients'] ?? null;
        if (!is_array($recipients) || $recipients === []) {
            // Every `noted`, and every act that opened nothing — a terminal
            // acknowledgement, a rejection with nowhere to go. Nothing reached
            // anybody, so there is nobody to tell.
            return;
        }

        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        if ($tenantId <= 0) {
            return;
        }

        $channels = self::channelsFor($this->settings, $tenantId);
        if ($channels === []) {
            // The operator turned routing notifications off. Returned BEFORE the
            // dispatcher is called rather than handing it an empty list, because
            // `NotificationDispatcher::resolveChannels()` reads an empty list as
            // "use the defaults" — so passing it through would deliver on
            // `in_app` while reading here as though the setting were honoured.
            return;
        }

        // WHIT-920: null on a route whose subject has no document yet.
        $documentId = isset($payload['document_id']) ? (int) $payload['document_id'] : null;
        $routeId = (int) ($payload['route_id'] ?? 0);
        $title = is_string($payload['title'] ?? null) && trim((string) $payload['title']) !== ''
            ? trim((string) $payload['title'])
            : null;
        $names = $this->namesOf($payload);
        $titleAr = $this->titleInArabic($payload, $title);
        // Whoever it goes back to for changes is the person who sent it.
        $own = ($payload['action'] ?? null) === RouteAction::SENT_BACK;

        // WHIT-1713: a form that emails its send-backs itself, with the note and
        // the link, makes this the in-app notice only: one email, not two.
        $emailedByTheForm = $this->signRequestsEmailed !== null
            && ($payload['action'] ?? null) === RouteAction::SENT_BACK
            && ($payload['subject_type'] ?? null) === FormSubmissionRouteSubject::TYPE
            && FormSentBackEmail::isOnFor($this->signRequestsEmailed, $tenantId, (int) ($payload['subject_id'] ?? 0));
        $emailedByTheForm = $emailedByTheForm || ($this->reviewsEmailed?->sends($payload) ?? false);

        foreach ([...$recipients, ...($own ? [] : $this->standIns($tenantId, $recipients))] as $recipient) {
            if (!is_array($recipient) || !isset($recipient['profile_id'])) {
                continue;
            }

            // WHIT-2133: whoever moved it to themselves knows.
            if (($payload['action'] ?? null) === RouteAction::HANDED_ON && (int) $recipient['profile_id'] === (int) ($payload['actor_profile_id'] ?? 0)) {
                continue;
            }

            $delivery = RouteSatisfaction::isDelivery($recipient['satisfied_by'] ?? null);

            $recipientChannels = $channels;
            // The emails that take this one's place go to the person themselves, never to their stand-in.
            $insteadOf = isset($recipient['instead_of']) ? (string) $recipient['instead_of'] : null;
            if ($insteadOf === null && $this->signRequestsEmailed !== null && isset($recipient['step_id'])
                && SignRequestEmail::isSignStep($this->signRequestsEmailed, $tenantId, (int) $recipient['step_id'])) {
                $recipientChannels = array_values(array_diff($channels, ['email']));
                if ($recipientChannels === []) {
                    // Not handed over empty: the dispatcher reads that as "the defaults".
                    continue;
                }
            }

            if ($insteadOf === null && $emailedByTheForm && !($own && $this->signRequestsEmailed !== null
                && !FormSentBackEmail::goesToSender($this->signRequestsEmailed, $tenantId, (int) ($payload['subject_id'] ?? 0), (int) $recipient['profile_id']))) {
                $recipientChannels = array_values(array_diff($recipientChannels, ['email']));
                if ($recipientChannels === []) {
                    continue;
                }
            }

            $this->notifications->dispatch(
                $tenantId,
                (int) $recipient['profile_id'],
                $delivery ? self::TYPE_DELIVERED : self::TYPE_AWAITING,
                [
                    'channels' => $recipientChannels,
                    // Inline wording, which the tenant's own
                    // `notification_templates` row for this type overrides
                    // wholesale when it has one — the renderer already resolves
                    // per (tenant, type, channel, locale) and falls back to this
                    // when it does not. Core ships no template for either type on
                    // purpose: an operator's phrasing for a circular is a
                    // decision about their own organisation, and a seeded English
                    // sentence would be the thing they had to discover and undo.
                    'subject' => ($words = self::words($type = $delivery ? self::TYPE_DELIVERED : self::TYPE_AWAITING, 'en', $title, $names, $own, $insteadOf))[0],
                    'body' => $words[1],
                    // Enough for a client to open the right thing without a
                    // second request, and nothing that is not already on the wire
                    // elsewhere. `satisfied_by` rides along so a template can vary
                    // on it without core shipping two of everything.
                    'data' => self::arabic($type, $titleAr, $names, $own, $insteadOf) + [
                        'document_id' => $documentId,
                        'subject_type' => isset($payload['subject_type']) ? (string) $payload['subject_type'] : null,
                        'subject_id' => isset($payload['subject_id']) ? (int) $payload['subject_id'] : null,
                        'route_id' => $routeId,
                        'step_id' => isset($recipient['step_id']) ? (int) $recipient['step_id'] : null,
                        'recipient_id' => isset($recipient['recipient_id'])
                            ? (int) $recipient['recipient_id']
                            : null,
                        'satisfied_by' => $delivery ? RouteSatisfaction::DELIVERY : RouteSatisfaction::ACT,
                        'action' => isset($payload['action']) ? (string) $payload['action'] : null,
                    ],
                ]
            );
        }
    }

    /**
     * Whoever stands in for somebody away who was just asked: it is on their list too
     * (WHIT-2104). Once each, and not when it came to them anyway.
     *
     * @param array<int|string, mixed> $recipients
     * @return list<array<string, mixed>>
     */
    private function standIns(int $tenantId, array $recipients): array
    {
        $asked = array_filter($recipients, static fn (mixed $one): bool => is_array($one) && isset($one['profile_id'], $one['step_id'])
            && !RouteSatisfaction::isDelivery($one['satisfied_by'] ?? null));
        $told = array_map(intval(...), array_column($asked, 'profile_id'));
        $out = [];
        foreach ($asked as $one) {
            $standIn = $this->recipients?->standInFor($tenantId, (int) $one['step_id'], (int) $one['profile_id']);
            if ($this->recipients === null || $standIn === null || in_array($standIn, $told, true)) {
                continue;
            }
            $told[] = $standIn;
            $out[] = ['profile_id' => $standIn, 'instead_of' => $this->recipients->memberName($tenantId, (int) $one['profile_id'])] + $one;
        }

        return $out;
    }

    /**
     * Tell the people who have it, or had it, what the sender did (WHIT-1856).
     *
     * @param array<string, mixed> $payload
     */
    private function announceToHolders(array $payload, string $type, string $who): void
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $people = $payload[$who] ?? null;
        $channels = $tenantId > 0 ? self::channelsFor($this->settings, $tenantId) : [];
        if (!is_array($people) || $people === [] || $channels === []) {
            return;
        }
        $title = trim((string) ($payload['title'] ?? ''));
        $title = $title !== '' ? $title : null;
        $names = $this->namesOf($payload);
        [$subject, $body] = self::words($type, 'en', $title, $names, false);
        foreach ($people as $profileId) {
            $this->notifications->dispatch($tenantId, (int) $profileId, $type, [
                'channels' => $channels,
                'subject' => $subject,
                'body' => $body,
                'data' => self::arabic($type, $this->titleInArabic($payload, $title), $names, false) + [
                    'document_id' => isset($payload['document_id']) ? (int) $payload['document_id'] : null,
                    'subject_type' => (string) ($payload['subject_type'] ?? DocumentRouteSubject::TYPE),
                    'subject_id' => (int) ($payload['subject_id'] ?? 0),
                    'route_id' => (int) ($payload['route_id'] ?? 0),
                    'action' => (string) $payload['action'],
                ],
            ]);
        }
    }

    /**
     * One message about forms the office moved to somebody (WHIT-1957), however many:
     * a move announces nothing by itself, so without this they were found by chance.
     *
     * @param list<int> $submissionIds
     */
    public function movedTo(int $tenantId, int $profileId, array $submissionIds): void
    {
        $channels = self::channelsFor($this->settings, $tenantId);
        $count = count($submissionIds);
        if ($channels === [] || $count === 0) {
            return;
        }
        // Arabic counts one, two, a few and many apart.
        $many = match (true) {
            $count === 1 => 'طلب واحد',
            $count === 2 => 'طلبان',
            $count % 100 >= 3 && $count % 100 <= 10 => "{$count} طلبات",
            $count % 100 >= 11 => "{$count} طلبًا",
            default => "{$count} طلب",
        };
        $this->notifications->dispatch($tenantId, $profileId, self::TYPE_MOVED, [
            'channels' => $channels,
            'subject' => $count === 1 ? '1 request was moved to you' : "{$count} requests were moved to you",
            'body' => $count === 1 ? 'It now waits for you. You will find it in your inbox.' : 'They now wait for you. You will find them in your inbox.',
            'data' => [
                'subjectAr' => "نُقل إليك: {$many}",
                'bodyAr' => $count === 1 ? 'هو الآن بانتظارك. تجده في الوارد لديك.' : 'هي الآن بانتظارك. تجدها في الوارد لديك.',
                'url' => '/admin/inbox',
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{title: ?string, applicant: ?string}
     */
    private function namesOf(array $payload): array
    {
        return $this->submissions !== null && ($payload['subject_type'] ?? null) === FormSubmissionRouteSubject::TYPE
            ? $this->submissions->of((int) ($payload['tenant_id'] ?? 0), (int) ($payload['subject_id'] ?? 0))
            : ['title' => null, 'applicant' => null];
    }

    /**
     * The form's Arabic name on a notice about a submission (WHIT-1869).
     *
     * @param array<string, mixed> $payload
     */
    private function titleInArabic(array $payload, ?string $title): ?string
    {
        if ($title === null || $this->submissions === null || ($payload['subject_type'] ?? null) !== FormSubmissionRouteSubject::TYPE) {
            return $title;
        }
        $id = (int) ($payload['subject_id'] ?? 0);

        return SubmissionNames::inArabic($title, $this->submissions->forms((int) ($payload['tenant_id'] ?? 0), [$id])[$id] ?? []);
    }

    /**
     * The Arabic for the in-app line and the email of a workspace in Arabic.
     *
     * @param array{title: ?string, applicant: ?string} $names
     * @return array{subjectAr: string, bodyAr: string}
     */
    private static function arabic(string $type, ?string $title, array $names, bool $own, ?string $insteadOf = null): array
    {
        [$subject, $body] = self::words($type, 'ar', $title, $names, $own, $insteadOf);

        return ['subjectAr' => $subject, 'bodyAr' => $body];
    }

    /**
     * "Ethics application from Rana Saleh is waiting for you", with the
     * application's own title below it, so a person with twelve of them can tell
     * which one this is (WHIT-1856).
     *
     * @param array{title: ?string, applicant: ?string} $names
     * @param bool $own The reader sent it, so it does not say who did.
     * @return array{0: string, 1: string}
     */
    private static function words(string $type, string $language, ?string $title, array $names, bool $own, ?string $insteadOf = null): array
    {
        $ar = $language === 'ar';
        $what = $title ?? ($ar ? 'مستند' : 'A document');
        if ($names['applicant'] !== null && !$own) {
            $what .= ($ar ? ' من ' : ' from ') . $names['applicant'];
        }
        $which = $names['title'] === null ? '' : ($ar ? "«{$names['title']}». " : "“{$names['title']}”. ");
        [$subject, $body] = $ar ? match ($type) {
            self::TYPE_AWAITING => ["بانتظارك: {$what}", 'تجده في الوارد لديك.'],
            self::TYPE_DELIVERED => ["أُرسل إليك: {$what}", 'أُرسل إليك للعلم. لا يلزمك شيء، ويبقى في سجلّ مستنداتك إن احتجت إليه.'],
            self::TYPE_CHANGED => ["عُدّل: {$what}", 'عدّل من أرسله إليك ما كتبه. اقرأه من جديد قبل أن تكمل.'],
            self::TYPE_RETURN_ASKED => ["مطلوب إعادته: {$what}", 'يطلب منك من أرسله أن تعيده. افتحه واختر الإعادة، أو أكمل العمل عليه إن كان ذلك أنسب.'],
            default => ["استُرجع: {$what}", 'استرجعه من أرسله إليك. لا يلزمك شيء.'],
        } : match ($type) {
            self::TYPE_AWAITING => ["{$what} is waiting for you", 'It is in your inbox.'],
            self::TYPE_DELIVERED => ["{$what} was sent to you", 'It was sent to you for information. There is nothing you need to do; it stays in your document history if you need it again.'],
            self::TYPE_CHANGED => ["Changed: {$what}", 'The person who sent this to you changed what they wrote. Read it again before you go on.'],
            self::TYPE_RETURN_ASKED => ["Please return: {$what}", 'The person who sent this on asks you to return it. Open it and choose to return it, or go on with it if that is better.'],
            default => ["Taken back: {$what}", 'The person who sent this to you took it back. There is nothing you need to do.'],
        };

        // The column holds 255 characters, and a form's name can be long.
        if ($insteadOf !== null && $insteadOf !== '') {
            $body = ($ar ? "وصلك لأنك تنوب عن {$insteadOf}. " : "It came to you because you stand in for {$insteadOf}. ") . $body;
        }

        return [mb_substr($subject, 0, 250), $which . $body];
    }

    /**
     * The channels this tenant offers routing notifications on: per-tenant, then
     * global, then the registry default. Never hardcoded.
     *
     * A stored value that will not parse falls back to the REGISTRY DEFAULT
     * rather than to nothing, and the asymmetry is the point. A mangled setting
     * that silently meant "notify nobody" would be a feature that had quietly
     * stopped working and that nobody would think to report; falling back to
     * `in_app` keeps the record where somebody will see it and notice that the
     * e-mail they expected is missing.
     *
     * An EXPLICIT empty value is different and is honoured — that is an operator
     * saying so, not a value nothing can read.
     *
     * @return list<string>
     */
    public static function channelsFor(SettingsService $settings, int $tenantId): array
    {
        $effective = $settings->effective($tenantId);
        $configured = $effective[SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS] ?? null;

        if (is_string($configured)) {
            if (trim($configured) === '') {
                return [];
            }
            $invalid = SettingsRegistry::validate(
                SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS,
                $configured
            );
            if ($invalid === null) {
                return self::split($configured);
            }
        }

        return self::split(
            SettingsRegistry::defaults()[SettingsRegistry::DOCUMENTS_ROUTING_NOTIFICATION_CHANNELS] ?? ''
        );
    }

    /**
     * @return list<string>
     */
    private static function split(string $value): array
    {
        $out = [];
        foreach (explode(',', $value) as $channel) {
            $channel = trim($channel);
            if ($channel !== '' && !in_array($channel, $out, true)) {
                $out[] = $channel;
            }
        }

        return $out;
    }
}
