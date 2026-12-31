<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use Closure;
use PDO;
use Whity\Core\Container\HostWiredService;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Messaging\Email\InboundEmailParser;
use Whity\Core\Messaging\WebChat\WebChatChannel;
use Whity\Sdk\Messaging\DeliveryStatusUpdate;
use Whity\Sdk\Messaging\InboundMessage;
use Whity\Sdk\Messaging\MessageChannel;
use Whity\Sdk\Messaging\OutboundMessage;

/**
 * The one way a message is written (ADR 0016 §2).
 *
 * Staff replies, agent drafts, booking reminders from the calendar and anything
 * else in core all come through here, so every message lands in the customer's
 * conversation, is counted once against the plan, and leaves through a
 * background job rather than inside a request.
 *
 * Outbound messages are written `queued` and handed to `core.messages.deliver`
 * ({@see Jobs\DeliverMessageJob}). An agent's reply is held for
 * {@see AGENT_HOLD_SECONDS} before it goes, which is what makes it undoable:
 * {@see cancel()} works while it is still queued.
 */
final class MessagingService implements HostWiredService
{
    public const DELIVER_JOB = 'core.messages.deliver';
    public const NOTICE_JOB = 'core.messages.notice';
    public const AGENT_HOLD_SECONDS = 300;
    public const MAX_DELIVERY_ATTEMPTS = 3;
    /** `status_detail` of a message whose sending was cut off: it may have arrived (WHIT-2033). */
    public const CUT_OFF = 'cut_off';

    /** `status_detail` of a failed message somebody sent again, as a new message. */
    public const SENT_AGAIN = 'sent_again';
    private const PAGE = 200;

    /**
     * @param Closure(string, array<string, mixed>, array<string, mixed>): mixed $enqueue
     *        Queues a job: name, payload, options (`tenant_id`, `delay`, `idempotency_key`).
     */
    public function __construct(
        private readonly PDO $db,
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly MessageChannelRegistry $channels,
        private readonly Closure $enqueue,
        private readonly ?MeterService $meters = null,
    ) {
        $this->contacts = new ConversationContacts($db);
    }

    /** C5: who a customer is, whatever channel they write on. */
    private ConversationContacts $contacts;

    /** The usage ledger (BM.17): every outbound message, on its channel. Null: not recorded. */
    private ?\Whity\Core\Usage\UsageLedger $usage = null;

    public function useUsageLedger(\Whity\Core\Usage\UsageLedger $usage): void
    {
        $this->usage = $usage;
    }

    /** UC.12: says whether a sender is blocked; what they send is then dropped. */
    private ?Closure $blocked = null;

    /** UC.4: the workspace's bots, after a customer's message is filed. */
    private ?Closure $afterInbound = null;

    /**
     * Rules for what customers send (design 3.5, WHIT-1097): blocked senders
     * are dropped before anything is filed, and the workspace's bots run after.
     *
     * @param Closure(int, string, string): bool|null $blocked tenant, channel, address
     * @param Closure(MessagingService, int, int, bool): void|null $afterInbound tenant, conversation, whether it is new
     */
    public function useInboundRules(?Closure $blocked, ?Closure $afterInbound): void
    {
        $this->blocked = $blocked;
        $this->afterInbound = $afterInbound;
    }

    /** WHIT-1495: tells open browsers that a conversation has something new. */
    private ?Closure $changed = null;

    /** @param Closure(int, int): void $changed tenant, conversation */
    public function useChangeNotice(Closure $changed): void
    {
        $this->changed = $changed;
    }

    private function noticeChange(int $tenantId, int $conversationId): void
    {
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $conversationId);
        }
    }

    public function conversations(): ConversationRepository
    {
        return $this->conversations;
    }

    public function messages(): MessageRepository
    {
        return $this->messages;
    }

    /** C5: who a customer is across channels. */
    public function contacts(): ConversationContacts
    {
        return $this->contacts;
    }

    public function channels(): MessageChannelRegistry
    {
        return $this->channels;
    }

    /**
     * Send to a person or an address, in their open conversation on the channel
     * or a new one. For other core modules, each with its own `source`. The
     * calendar's booking emails and reminders don't go through here yet: they
     * go to the Mailer through EmailBookingMessenger.
     *
     * @return array<string, mixed> the message
     *
     * @throws MessagingException when the channel is unknown or off, or the body or address is not usable
     */
    public function send(int $tenantId, Recipient $to, string $body, SendOptions $options = new SendOptions()): array
    {
        $channel = $this->channel($tenantId, $options->channel);

        $customerId = null;
        $name = $to->name;
        if ($to->profileId !== null) {
            [$address, $personName] = $this->addressOf($tenantId, $to->profileId, $options->channel);
            $customerId = $this->isCustomer($tenantId, $to->profileId) ? $to->profileId : null;
            $name ??= $personName;
        } else {
            $address = (string) $to->address;
        }
        if ($options->channel === 'email' && filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new MessagingException('The email address is not valid.', reason: 'email_wrong');
        }

        // C5: the customer's conversation on any channel, then this address's.
        $contactId = $this->contacts->contactFor($tenantId, $address);
        $existing = $options->newConversation
            ? null
            : $this->contacts->conversationFor($tenantId, $options->channel, $address, $contactId, $customerId);
        if ($existing === null && !$options->newConversation) {
            $open = $this->conversations->findOpenForContact($tenantId, $options->channel, $address);
            $existing = $open !== null ? (int) $open['id'] : null;
        }
        $conversationId = $existing ?? $this->conversations->create($tenantId, $options->channel, $address, $name, $options->subject, $customerId);
        $this->contacts->remember($tenantId, $options->channel, $address, $conversationId, $contactId);

        return $this->queueOutbound($tenantId, $conversationId, $channel, $body, $options->authorProfileId, $options->byAgent, $options->source, [], $options->channel, $address);
    }

    /**
     * A reply in an existing conversation, on its channel.
     *
     * @param array<string, mixed> $meta what the team sees with it (a block, UC.5); the customer gets the words
     * @return array<string, mixed> the message
     */
    public function reply(int $tenantId, int $conversationId, ?int $authorProfileId, string $body, bool $byAgent = false, ?string $source = null, array $meta = [], ?string $sendBy = null): array
    {
        if ($source !== null && preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/', $source) !== 1) {
            throw new MessagingException('The source must be a short lowercase word such as calendar.reminder.');
        }
        $conversation = $this->conversations->find($tenantId, $conversationId);
        if ($conversation === null) {
            throw new MessagingException('Conversation not found.', reason: 'chat_gone');
        }
        // C5 (UC.3): by the channel the customer last wrote on, unless "Send by"
        // chose another they have; the conversation's own channel when they
        // haven't written yet.
        $addresses = $this->contacts->addresses($tenantId, $conversationId);
        $key = $sendBy ?? (array_key_first($addresses) ?? (string) $conversation['channel']);
        $address = $addresses[$key] ?? ($key === (string) $conversation['channel'] ? (string) $conversation['contact_address'] : null);
        if ($address === null) {
            throw new MessagingException('This customer has not written on that channel, so there is no address to send to.', reason: 'no_address_there');
        }
        if (WebsiteRequests::is($address)) {
            throw new MessagingException('This person wrote from the website form, so an answer here can\'t reach them. Write to the address they gave, shown with the request.', reason: 'from_website');
        }
        $channel = $this->channel($tenantId, $key);

        $lastOnChannel = $this->messages->lastInboundAt($tenantId, $conversationId, $key)
            ?? ($key === (string) $conversation['channel'] ? $conversation['last_inbound_at'] : null);
        $lastInbound = $lastOnChannel !== null ? strtotime((string) $lastOnChannel . ' UTC') : false;
        $since = $lastInbound === false ? null : max(0, time() - $lastInbound);
        if (!$channel->capabilities()->allowsFreeform($since)) {
            throw new MessagingException('This channel only allows an approved template now, because the customer has not written recently.', reason: 'template_only');
        }

        return $this->queueOutbound(
            $tenantId,
            $conversationId,
            $channel,
            $body,
            $authorProfileId,
            $byAgent,
            $source ?? ($byAgent ? 'agent.reply' : 'staff.reply'),
            $meta,
            $key,
            $address,
        );
    }

    /**
     * An internal note: staff only, never sent, not counted.
     *
     * @return array<string, mixed>
     */
    public function note(int $tenantId, int $conversationId, int $authorProfileId, string $body, bool $byAgent = false): array
    {
        if ($this->conversations->find($tenantId, $conversationId) === null) {
            throw new MessagingException('Conversation not found.', reason: 'chat_gone');
        }
        $body = self::cleanBody($body, 20000);
        $id = $this->messages->insert($tenantId, $conversationId, [
            'kind' => MessageRepository::KIND_NOTE,
            'status' => 'noted',
            'body_text' => $body,
            'author_profile_id' => $authorProfileId,
            'by_agent' => $byAgent,
            'source' => 'staff.note',
        ]);
        $this->noticeChange($tenantId, $conversationId);

        return (array) $this->messages->find($tenantId, $id);
    }

    /**
     * File a message a customer sent. Null when it repeats one already filed
     * (providers retry webhooks).
     *
     * @param int|null $conversationId Put it here (web chat knows its conversation).
     * @param int|null $customerProfileId The signed-in customer who wrote it.
     * @param array<string, mixed> $meta What the team's side keeps with it (the website form's fields).
     *
     * @return array<string, mixed>|null the message
     */
    public function ingest(int $tenantId, string $channelKey, InboundMessage $in, ?int $conversationId = null, ?int $customerProfileId = null, array $meta = []): ?array
    {
        if (!$this->channels->has($channelKey)) {
            throw new MessagingException('Unknown channel.', reason: 'channel_off');
        }
        // A blocked sender's message goes nowhere (UC.12); the sender is not told.
        if ($this->blocked !== null && ($this->blocked)($tenantId, $channelKey, $in->from)) {
            return null;
        }

        $recordInbound = function () use ($tenantId, $channelKey, $in, $customerProfileId, $conversationId, $meta): ?array {
            if ($in->externalId !== null && $this->messages->hasExternalIdInTenant($tenantId, $in->externalId)) {
                return null;
            }

            $customerProfileId ??= $channelKey === 'email' ? $this->conversations->customerByEmail($tenantId, $in->from) : null;
            $contactId = $this->contacts->contactFor($tenantId, $in->from);
            // C5 (owner Q35.2): a reply's own ids first; then who the customer is,
            // on any channel (a conversation closed within 30 days reopens, Q11);
            // then the older per-channel matches.
            $known = $conversationId !== null;
            $byReply = $known ? null : $this->threadByIds($tenantId, $in);
            // WHIT-2051: answering a thread is not owning it. Somebody it was copied to is filed
            // there under their own address; the thread, and the team's answers, stay the other person's.
            $copied = $byReply !== null && !$this->contacts->isTheirs($tenantId, $byReply, $in->from, $contactId, $customerProfileId);
            $conversationId ??= $byReply
                ?? $this->contacts->conversationFor($tenantId, $channelKey, $in->from, $contactId, $customerProfileId)
                ?? $this->threadFor($tenantId, $channelKey, $in, $contactId, $customerProfileId);
            $isNew = $conversationId === null;
            if ($conversationId === null) {
                $subject = $in->subject !== null ? InboundEmailParser::baseSubject($in->subject) : null;
                $conversationId = $this->conversations->create(
                    $tenantId,
                    $channelKey,
                    $in->from,
                    $in->fromName,
                    $subject !== '' ? $subject : null,
                    $customerProfileId
                );
            } elseif ($customerProfileId !== null && !$copied && ($known || $this->contacts->isOnlyTheirs($tenantId, $conversationId, $in->from, $contactId))) {
                $this->conversations->linkCustomer($tenantId, $conversationId, $customerProfileId);
            }

            if ($in->externalId !== null && $this->messages->hasExternalId($tenantId, $conversationId, $in->externalId)) {
                return null;
            }

            if (!$copied) {
                $this->contacts->remember($tenantId, $channelKey, $in->from, $conversationId, $contactId);
                $this->conversations->useChannel($tenantId, $conversationId, $channelKey, $in->from);
            }

            $id = $this->messages->insert($tenantId, $conversationId, [
                'channel' => $channelKey,
                'channel_address' => $in->from,
                'kind' => MessageRepository::KIND_INBOUND,
                'status' => 'received',
                'body_text' => self::cleanBody($in->body, InboundEmailParser::MAX_BODY_CHARS, true),
                'body_html' => $in->htmlBody,
                'external_id' => $in->externalId,
                'in_reply_to' => $in->inReplyTo,
                'attachments_not_shown' => max(0, $in->attachmentsNotShown),
                'source' => $copied ? MessageRepository::SOURCE_COPIED : 'customer',
                'chat_meta' => $meta,
            ]);
            $this->conversations->touch($tenantId, $conversationId, true);

            return ['message' => $this->messages->find($tenantId, $id), 'conversation_id' => $conversationId, 'is_new' => $isNew];
        };

        $recorded = $in->externalId !== null
            ? $this->messages->withInboundExternalLock($tenantId, $in->externalId, $recordInbound)
            : $recordInbound();
        if ($recorded === null) {
            return null;
        }
        $filed = $recorded['message'];
        $this->noticeChange($tenantId, $recorded['conversation_id']);
        if ($this->afterInbound !== null) {
            try {
                ($this->afterInbound)($this, $tenantId, $recorded['conversation_id'], $recorded['is_new']);
            } catch (\Throwable) {
                // The customer's message is filed whatever a bot does.
            }
        }
        // WHIT-2072: the team is told in the background, after a bot gave the
        // conversation to somebody. The message is filed whatever happens to it.
        // Not of an answer from somebody it was copied to: that may not be the customer.
        if (($filed['source'] ?? null) === MessageRepository::SOURCE_COPIED) {
            return $filed;
        }
        try {
            ($this->enqueue)(
                self::NOTICE_JOB,
                ['tenant_id' => $tenantId, 'message_id' => (int) ($filed['id'] ?? 0)],
                ['tenant_id' => $tenantId, 'idempotency_key' => 'message-notice:' . (int) ($filed['id'] ?? 0)],
            );
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[messages] the notice about a new message could not be queued', $e);
        }

        return $filed;
    }

    /**
     * The id a signed-in customer's app gives one message (`request_id`,
     * WHIT-2082), as the message's external id: the same id again is the same
     * message, as for the website form's (WHIT-2072). Scoped to the person,
     * so two customers' ids never meet.
     */
    public static function customerRequestId(int $profileId, string $requestId): string
    {
        return 'customer-app:' . $profileId . ':' . $requestId;
    }

    /**
     * A customer's message sent again with its external id: the first one,
     * when the words are the same. Other words under the same id throw
     * {@see RequestIdConflict}, and so does a first one in another
     * conversation than [conversationId] when one is given: a reply to one
     * conversation is never answered with another's message. Null when
     * nothing is filed under it.
     *
     * @return array<string, mixed>|null
     */
    public function sentBefore(int $tenantId, string $externalId, string $body, ?int $conversationId = null): ?array
    {
        $first = $this->messages->findByExternalIdInTenant($tenantId, $externalId);
        if ($first === null) {
            return null;
        }
        if ($conversationId !== null && (int) $first['conversation_id'] !== $conversationId) {
            throw new RequestIdConflict();
        }
        if ((string) ($first['body_text'] ?? '') !== self::cleanBody($body, InboundEmailParser::MAX_BODY_CHARS, true)) {
            throw new RequestIdConflict();
        }

        return $first;
    }

    /** A provider's delivery news. Moves a message's status forward only. */
    public function applyStatus(int $tenantId, string $channelKey, DeliveryStatusUpdate $update): int
    {
        return $this->messages->applyStatus($tenantId, $update->externalId, $update->status, $update->detail);
    }

    /**
     * Send a message that failed, or that nobody knows the end of, once more as
     * a new message. Two people who press it at once make one: the row is held
     * while it is done, and the second finds it already sent again.
     *
     * @return array<string, mixed>|null the new message; null when there is nothing to send again
     */
    public function sendAgain(int $tenantId, int $messageId, int $authorProfileId): ?array
    {
        $new = $this->messages->withDeliveryLock($tenantId, $messageId, function () use ($tenantId, $messageId, $authorProfileId): ?array {
            $old = $this->messages->find($tenantId, $messageId);
            if (
                $old === null || $old['kind'] !== MessageRepository::KIND_OUTBOUND
                || $old['status'] !== 'failed' || $old['status_detail'] === self::SENT_AGAIN
            ) {
                return null;
            }
            $meta = is_string($old['chat_meta'] ?? null) ? json_decode((string) $old['chat_meta'], true) : null;
            $new = $this->reply(
                $tenantId,
                (int) $old['conversation_id'],
                $authorProfileId,
                (string) $old['body_text'],
                meta: is_array($meta) ? $meta : [],
                sendBy: is_string($old['channel'] ?? null) && $old['channel'] !== '' ? $old['channel'] : null,
            );
            $this->messages->markSentAgain($tenantId, $messageId);

            return $new;
        });
        if ($new !== null) {
            // Told again now that it is kept: browsers that looked earlier saw the old state.
            $this->noticeChange($tenantId, (int) $new['conversation_id']);
        }

        return $new;
    }

    /** Stop a message that has not left yet (an agent's held reply). */
    public function cancel(int $tenantId, int $messageId): bool
    {
        return $this->messages->cancel($tenantId, $messageId);
    }

    /**
     * Hand one queued message to its channel. Called by the deliver job.
     *
     * @return string `sent`, `failed`, `retry` or `skipped`
     */
    public function deliver(int $tenantId, int $messageId, int $attempt = 1): string
    {
        // Noted, and kept, before anything goes out: a worker that is gone half-way
        // leaves the note, and then nobody sends the message a second time.
        $first = $this->messages->startSending($tenantId, $messageId);

        return $this->messages->withDeliveryLock($tenantId, $messageId, function () use ($tenantId, $messageId, $attempt, $first): string {
            $message = $this->messages->find($tenantId, $messageId);
            if ($message === null || $message['status'] !== 'queued' || $message['kind'] !== MessageRepository::KIND_OUTBOUND) {
                return 'skipped';
            }

            if ($message['send_after'] !== null) {
                $wait = (int) strtotime((string) $message['send_after'] . ' UTC') - time();
                if ($wait > 0) {
                    // A NEW key for the deferral: the job running now still holds
                    // this attempt's key, so re-using it would be dropped as a
                    // duplicate and the held message would never go (#2220).
                    $this->queueDelivery($tenantId, $messageId, $wait, $attempt, 'defer:' . sprintf('%.6F', microtime(true)));

                    return 'skipped';
                }
            }

            // Asked again: one that was held a moment ago may just have come due.
            if (!$first && !$this->messages->startSending($tenantId, $messageId)) {
                $this->messages->markFailed($tenantId, $messageId, self::CUT_OFF);

                return 'failed';
            }

            $conversation = $this->conversations->find($tenantId, (int) $message['conversation_id']);
            if ($conversation === null) {
                return 'skipped';
            }
            // C5: a message goes on its own channel to its own address; older
            // messages without one use the conversation's.
            $channelKey = is_string($message['channel'] ?? null) && $message['channel'] !== '' ? (string) $message['channel'] : (string) $conversation['channel'];
            $to = is_string($message['channel_address'] ?? null) && $message['channel_address'] !== '' ? (string) $message['channel_address'] : (string) $conversation['contact_address'];
            $channel = $this->channels->get($channelKey);
            if ($channel === null) {
                $this->messages->markFailed($tenantId, $messageId, 'This channel is no longer installed.');

                return 'failed';
            }

            $thread = $this->messages->threadIds($tenantId, (int) $conversation['id'], $channelKey);
            $outbound = new OutboundMessage(
                tenantId: $tenantId,
                conversationId: (int) $conversation['id'],
                messageId: $messageId,
                to: $to,
                toName: $conversation['contact_name'] !== null ? (string) $conversation['contact_name'] : null,
                subject: $conversation['subject'] !== null ? (string) $conversation['subject'] : null,
                body: (string) $message['body_text'],
                inReplyTo: $thread !== [] ? $thread[count($thread) - 1] : null,
                references: $thread,
            );

            try {
                $outcome = $channel->send($outbound);
            } catch (\Throwable $e) {
                error_log("[MessagingService] channel {$channelKey} threw while sending: " . $e->getMessage());
                $outcome = \Whity\Sdk\Messaging\SendOutcome::failed('The channel could not send the message.', true);
            }

            if ($outcome->sent) {
                $this->messages->markSent($tenantId, $messageId, $outcome->externalId);

                return 'sent';
            }
            if ($outcome->retryable && $attempt < self::MAX_DELIVERY_ATTEMPTS) {
                $this->messages->notSent($tenantId, $messageId);
                $this->queueDelivery($tenantId, $messageId, 60 * $attempt, $attempt + 1);

                return 'retry';
            }
            $this->messages->markFailed($tenantId, $messageId, (string) $outcome->reason);

            return 'failed';
        });
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function queueOutbound(
        int $tenantId,
        int $conversationId,
        MessageChannel $channel,
        string $body,
        ?int $authorProfileId,
        bool $byAgent,
        string $source,
        array $meta = [],
        ?string $channelKey = null,
        ?string $address = null,
    ): array {
        $body = self::cleanBody($body, $channel->capabilities()->maxBodyLength);
        // WHIT-2154: one that waited after its approval goes now, as the person was told.
        $hold = $byAgent && !\Whity\Core\Agent\HeldRun::active() ? self::AGENT_HOLD_SECONDS : 0;

        $id = $this->messages->insert($tenantId, $conversationId, [
            'kind' => MessageRepository::KIND_OUTBOUND,
            'status' => 'queued',
            'body_text' => $body,
            'author_profile_id' => $authorProfileId,
            'by_agent' => $byAgent,
            'source' => $source,
            'send_after_seconds' => $hold,
            'chat_meta' => $meta,
            'channel' => $channelKey,
            'channel_address' => $address,
        ]);
        $this->conversations->touch($tenantId, $conversationId, false);
        $this->count($tenantId, $channel->key());

        // Web chat has no provider to wait for: the visitor sees it once it is
        // marked sent, so it is marked now unless it is being held.
        if ($hold === 0 && $channel instanceof WebChatChannel) {
            $this->deliver($tenantId, $id);
        } else {
            $this->queueDelivery($tenantId, $id, $hold, 1);
        }
        $this->noticeChange($tenantId, $conversationId);

        return (array) $this->messages->find($tenantId, $id);
    }

    private function queueDelivery(int $tenantId, int $messageId, int $delay, int $attempt, ?string $keySuffix = null): void
    {
        ($this->enqueue)(
            self::DELIVER_JOB,
            ['tenant_id' => $tenantId, 'message_id' => $messageId, 'attempt' => $attempt],
            [
                'tenant_id' => $tenantId,
                'delay' => max(0, $delay),
                'idempotency_key' => 'message-deliver:' . $messageId . ':' . $attempt . ($keySuffix !== null ? ':' . $keySuffix : ''),
            ]
        );
    }

    /** Counted when queued, on every channel; warns past the plan's allowance, never refuses. */
    private function count(int $tenantId, string $channelKey): void
    {
        // The durable count, per channel (section 33 §5). Never throws.
        $this->usage?->add($tenantId, \Whity\Core\Usage\UsageMeters::MESSAGES, 1, $channelKey);

        if ($this->meters === null) {
            return;
        }
        try {
            $decision = $this->meters->record($tenantId, [EntitlementRegistry::MESSAGES_OUTBOUND_PER_MONTH]);
            if ($decision->warned) {
                error_log("[MessagingService] workspace {$tenantId} is past its monthly message allowance");
            }
        } catch (\Throwable $e) {
            error_log('[MessagingService] could not count an outbound message: ' . $e->getMessage());
        }
    }

    private function channel(int $tenantId, string $key): MessageChannel
    {
        $channel = $this->channels->get($key);
        if ($channel === null) {
            throw new MessagingException('This channel is not available.', reason: 'channel_off');
        }
        try {
            $enabled = $channel->isEnabled($tenantId);
        } catch (\Throwable $e) {
            error_log("[MessagingService] channel {$key} failed isEnabled: " . $e->getMessage());
            $enabled = false;
        }
        if (!$enabled) {
            throw new MessagingException('This channel is turned off for the workspace.', reason: 'channel_off');
        }

        return $channel;
    }

    /** The conversation a reply names by its ids (In-Reply-To, References, a thread key), on any channel. */
    private function threadByIds(int $tenantId, InboundMessage $in): ?int
    {
        $ids = $in->references;
        if ($in->inReplyTo !== null) {
            $ids[] = $in->inReplyTo;
        }
        if ($in->threadKey !== null) {
            $ids[] = $in->threadKey;
        }
        $byId = $this->messages->conversationForExternalIds($tenantId, $ids);

        return $byId !== null && $this->conversations->find($tenantId, $byId) !== null ? $byId : null;
    }

    /** The older per-channel matches: by sender and subject (email), or the address's open conversation. */
    private function threadFor(int $tenantId, string $channelKey, InboundMessage $in, ?int $contactId, ?int $customerProfileId): ?int
    {
        if ($channelKey === 'email') {
            $subject = InboundEmailParser::baseSubject($in->subject);
            $match = $subject !== '' ? $this->conversations->findBySubject($tenantId, $channelKey, $in->from, $subject) : null;
        } else {
            $match = $this->conversations->findOpenForContact($tenantId, $channelKey, $in->from);
        }

        return $match !== null && $this->contacts->isTheirs($tenantId, (int) $match['id'], $in->from, $contactId, $customerProfileId) ? (int) $match['id'] : null;
    }

    /**
     * The person's address on the channel, and their name, if they belong to the workspace.
     *
     * @return array{0: string, 1: ?string}
     */
    private function addressOf(int $tenantId, int $profileId, string $channel): array
    {
        $stmt = $this->db->prepare(
            'SELECT p.display_name, COALESCE(m.contact_email, e.email) AS email
               FROM memberships m
               JOIN profiles p ON p.id = m.profile_id
               LEFT JOIN profile_emails e ON e.profile_id = m.profile_id
              WHERE m.tenant_id = :tid AND m.profile_id = :pid AND m.status = \'active\'
              ORDER BY e.is_primary DESC, e.id ASC LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new MessagingException('That person is not in this workspace.', reason: 'person_gone');
        }
        $name = $row['display_name'] !== null && $row['display_name'] !== '' ? (string) $row['display_name'] : null;

        if ($channel === 'email') {
            if (!is_string($row['email']) || $row['email'] === '') {
                throw new MessagingException('That person has no email address.', reason: 'no_email');
            }

            return [(string) $row['email'], $name];
        }

        return ['profile:' . $profileId, $name];
    }

    private function isCustomer(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM memberships WHERE tenant_id = :tid AND profile_id = :pid AND kind = \'customer\''
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Trimmed, without control characters other than line breaks and tabs, and not longer than allowed. */
    public static function cleanBody(string $body, int $max, bool $truncate = false): string
    {
        $body = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', mb_scrub($body, 'UTF-8'));
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') {
            throw new MessagingException('The message is empty.', reason: 'message_empty');
        }
        if (mb_strlen($body) > $max) {
            if (!$truncate) {
                throw new MessagingException("The message is longer than this channel allows ({$max} characters).", reason: 'message_too_long', values: ['max' => $max]);
            }
            $body = mb_substr($body, 0, $max);
        }

        return $body;
    }

    /** How many items a page of a conversation shows at most. */
    public static function pageSize(): int
    {
        return self::PAGE;
    }
}
