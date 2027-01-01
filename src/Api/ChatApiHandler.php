<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatBlocking;
use Whity\Core\Chat\ChatBots;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatCommands;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatLater;
use Whity\Core\Chat\CustomerBlocks;
use Whity\Core\Http\PrivateFile;
use Whity\Core\Messaging\MessagesPresenter;
use Whity\Core\Messaging\MessagingException;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Chat\ChatPersonal;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatThreads;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Request;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Response;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Rbac\PermissionResolver;

/**
 * Team chat, `/api/chat/…` (CH.1, CH.2).
 *
 * Ungated at the router, like the Inbox: only staff of the workspace get in
 * (customers are refused), and membership is decided by {@see ChatService}:
 * a chat the caller is not in is "not found".
 *
 * Agents reach the read and post routes as MCP tools. An MCP call carries the
 * agent (`agent_principal_id`), and the agent sees only the chats it is a
 * member of for its person, from its read-from mark. An agent principal that is
 * not a workspace agent sees no chats at all.
 */
final class ChatApiHandler
{
    public function __construct(
        private readonly ChatService $chat,
        private readonly ?ChatInbox $inbox = null,
        private readonly ?PermissionResolver $permissions = null,
        private readonly ?ChatBots $bots = null,
        private readonly ?ChatBlocking $blocking = null,
        private readonly ?CustomerBlocks $customerBlocks = null,
        private readonly ?MessagingService $messaging = null,
        private readonly ?RealtimeHub $live = null,
        private readonly ?ChatChannels $channels = null,
        private readonly ?ChatSearch $everywhere = null,
        private readonly ?ChatThreads $threads = null,
        private readonly ?ChatPersonal $personal = null,
        private readonly ?ChatLater $later = null,
        private readonly ?ChatCommands $commands = null,
        private readonly ?\Whity\Core\Realtime\PluginLiveTopics $pluginTopics = null,
    ) {
    }

    // ── For later (section 47 §6, WHIT-1500) ─────────────────────────────────

    /**
     * Saved messages, messages to send later and drafts.
     *
     * @param array<string, string> $params
     */
    public function later(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->theLater()->all($t, $v)]));
    }

    /**
     * PUT keeps a message for later, with a reminder when `remind_at` says when; DELETE is done with it.
     *
     * @param array<string, string> $params
     */
    public function saveMessage(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $id = (int) ($params['id'] ?? 0);
            if ($request->getMethod() === 'DELETE') {
                $this->theLater()->done($t, $v, $id);

                return Response::json(['data' => ['saved' => false]]);
            }
            $at = JsonBody::parsed($request)['remind_at'] ?? null;
            $this->theLater()->save($t, $v, $id, is_string($at) && $at !== '' ? $at : null);

            return Response::json(['data' => ['saved' => true]]);
        });
    }

    /**
     * POST adds a reminder in the person's own words; PATCH moves one; DELETE is done with it.
     *
     * @param array<string, string> $params
     */
    public function reminders(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $id = (int) ($params['id'] ?? 0);
            if ($request->getMethod() === 'DELETE') {
                $this->theLater()->reminderDone($t, $v, $id);

                return Response::json(['data' => ['done' => true]]);
            }
            $body = JsonBody::parsed($request);
            $at = is_string($body['at'] ?? null) ? $body['at'] : '';
            if ($request->getMethod() === 'PATCH') {
                $this->theLater()->moveReminder($t, $v, $id, $at);

                return Response::json(['data' => ['done' => true]]);
            }
            $id = $this->theLater()->addReminder($t, $v, self::positiveInt($body['chat_id'] ?? null) ?? 0, is_string($body['body'] ?? null) ? $body['body'] : '', $at);

            return Response::json(['data' => ['id' => $id]], 201);
        });
    }

    /**
     * The commands plugins add that this person can use (WHIT-1503).
     *
     * @param array<string, string> $params
     */
    public function commands(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->commands?->forPerson($t, $v) ?? []]));
    }

    /** @param array<string, string> $params */
    public function schedule(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $id = $this->theLater()->schedule(
                $t,
                $v,
                (int) ($params['id'] ?? 0),
                is_string($body['body'] ?? null) ? $body['body'] : '',
                is_array($body['mentions'] ?? null) ? array_values($body['mentions']) : [],
                self::positiveInt($body['thread_root'] ?? null),
                ($body['also_to_chat'] ?? false) === true,
                is_array($body['attachments'] ?? null) ? array_values(array_unique(array_filter($body['attachments'], 'is_int'))) : [],
                is_string($body['at'] ?? null) ? $body['at'] : '',
            );

            return Response::json(['data' => ['id' => $id]], 201);
        });
    }

    /**
     * PATCH changes the words or the time; DELETE takes it back.
     *
     * @param array<string, string> $params
     */
    public function scheduled(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $id = (int) ($params['id'] ?? 0);
            if ($request->getMethod() === 'DELETE') {
                $this->theLater()->cancel($t, $v, $id);
            } else {
                $body = JsonBody::parsed($request);
                $this->theLater()->reschedule($t, $v, $id, is_string($body['body'] ?? null) ? $body['body'] : null, is_string($body['at'] ?? null) ? $body['at'] : null);
            }

            return Response::json(['data' => ['id' => $id]]);
        });
    }

    /** @param array<string, string> $params */
    public function sendScheduled(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->theLater()->sendNow($t, $v, (int) ($params['id'] ?? 0))], 201));
    }

    /** @param array<string, string> $params */
    public function draft(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $this->theLater()->draft(
                $t,
                $v,
                (int) ($params['id'] ?? 0),
                self::positiveInt($body['thread_root'] ?? null),
                is_string($body['body'] ?? null) ? $body['body'] : '',
                is_array($body['mentions'] ?? null) ? array_values($body['mentions']) : [],
            );

            return Response::json(['data' => ['kept' => true]]);
        });
    }

    private function theLater(): ChatLater
    {
        if ($this->later === null) {
            throw new \LogicException('ChatApiHandler was built without its ChatLater.');
        }

        return $this->later;
    }

    // ── Keeping up (section 47 §6, WHIT-1498) ────────────────────────────────

    /**
     * Search every chat the caller can read.
     *
     * @param array<string, string> $params
     */
    public function searchEverywhere(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $q = MessagesApiHandler::query($request);
            $found = $this->everywhere?->find($t, $v, $this->readsCustomers($t, $v), [
                'q' => (string) ($q['q'] ?? ''),
                'from' => self::positiveInt($q['from'] ?? null),
                'in' => self::positiveInt($q['in'] ?? null),
                'before' => (string) ($q['before'] ?? ''),
                'after' => (string) ($q['after'] ?? ''),
                'file' => ($q['has'] ?? '') === 'file',
                'tz' => (string) ($q['tz'] ?? ''),
                'cursor' => self::positiveInt($q['cursor'] ?? null),
            ]);

            return Response::json($found ?? ['data' => [], 'words' => [], 'more' => false]);
        });
    }

    /**
     * The threads the caller follows.
     *
     * @param array<string, string> $params
     */
    public function threads(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $q = MessagesApiHandler::query($request);

            return Response::json($this->threads?->list($t, $v, ($q['unread'] ?? '') === '1', self::positiveInt($q['cursor'] ?? null)) ?? ['data' => [], 'more' => false]);
        });
    }

    /** @param array<string, string> $params */
    public function followThread(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $following = (JsonBody::parsed($request)['following'] ?? true) !== false;
            $this->chat->followThread($t, $v, (int) ($params['id'] ?? 0), $following);

            return Response::json(['data' => ['following' => $following]]);
        });
    }

    /** @param array<string, string> $params */
    public function readThread(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $this->chat->readThread($t, $v, (int) ($params['id'] ?? 0), (int) (JsonBody::parsed($request)['message_id'] ?? 0));

            return Response::json(['data' => ['read' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function markUnread(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            $this->chat->markUnread($t, $v, (int) ($params['id'] ?? 0));

            return Response::json(['data' => ['unread' => true]]);
        });
    }

    // ── Channels (section 47 §5, WHIT-1496) ──────────────────────────────────

    /** The channels the caller can find, and what they may do about channels. */
    /** @param array<string, string> $params */
    public function browseChannels(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $q = MessagesApiHandler::query($request);
            if (!$v->isAgent()) {
                $this->theChannels()->ensure($t);
            }

            return Response::json($this->theChannels()->browse($t, $v, (string) ($q['q'] ?? ''), ($q['archived'] ?? '') === '1'));
        });
    }

    /** @param array<string, string> $params */
    public function joinChannel(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            $id = (int) ($params['id'] ?? 0);
            $this->theChannels()->join($t, $v, $id);

            return Response::json(['data' => $this->chat->show($t, $v, $id)]);
        });
    }

    /** For the workspace: who makes channels, and whether links show what they are about. */
    /** @param array<string, string> $params */
    public function channelSettings(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $body = JsonBody::parsed($request);
            $chosen = array_filter(
                ['admins_only' => $body['admins_only'] ?? null, 'link_previews' => $body['link_previews'] ?? null],
                static fn (mixed $on): bool => $on !== null,
            );
            if ($chosen === [] || array_filter($chosen, 'is_bool') !== $chosen) {
                return Response::error('admins_only and link_previews are true or false.', 422);
            }
            $this->theChannels()->choose($t, $v, $chosen['admins_only'] ?? null, $chosen['link_previews'] ?? null);

            return Response::json(['data' => $chosen]);
        });
    }

    private function theChannels(): ChatChannels
    {
        if ($this->channels === null) {
            throw new \LogicException('ChatApiHandler was built without its ChatChannels.');
        }

        return $this->channels;
    }

    // ── Forward and customer blocks (UC.5, UC.9, UC.10; WHIT-1106) ───────────

    /** @param array<string, string> $params */
    public function forward(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $to = (int) (JsonBody::parsed($request)['chat_id'] ?? 0);

            return Response::json(['data' => $this->chat->forward($t, $v, (int) ($params['id'] ?? 0), $to)], 201);
        });
    }

    /** What a customer chat's + can send here: booking times, forms. */
    /** @param array<string, string> $params */
    public function customerBlockOptions(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v): Response {
            if (!$this->repliesToCustomers($t, $v) || $this->customerBlocks === null) {
                return Response::error('Replying to customers needs the "Reply to customers" permission.', 403, ['code' => 'needs_reply']);
            }

            return Response::json(['data' => $this->customerBlocks->options($t)]);
        });
    }

    /** Send booking times, a form or a payment link to a customer (UC.5). */
    /** @param array<string, string> $params */
    public function sendCustomerBlock(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if (!$this->repliesToCustomers($t, $v) || $this->customerBlocks === null || $this->messaging === null) {
                return Response::error('Replying to customers needs the "Reply to customers" permission.', 403, ['code' => 'needs_reply']);
            }
            $conversation = (int) ($params['id'] ?? 0);
            if ($this->messaging->conversations()->find($t, $conversation) === null) {
                return Response::error('Chat not found', 404, ['code' => 'chat_gone']);
            }
            $body = JsonBody::parsed($request);
            $built = $this->customerBlocks->build($t, $body);
            // UC.3: by the channel "Send by" chose, else where the customer last wrote.
            $sendBy = is_string($body['channel'] ?? null) && $body['channel'] !== '' ? $body['channel'] : null;
            try {
                $message = $this->messaging->reply($t, $conversation, $v->profileId, $built['text'], false, 'staff.reply', ['block' => $built['block']], $sendBy);
            } catch (MessagingException $e) {
                // Its plain sentence, written for people; the detail stays in the log.
                error_log('[ChatApiHandler] customer block not sent: ' . $e->getMessage());

                return Response::error($e->plain(), 422, $e->details());
            }

            return Response::json(['data' => MessagesPresenter::message($message)], 201);
        });
    }

    private function repliesToCustomers(int $tenantId, ChatViewer $viewer): bool
    {
        return !$viewer->isAgent()
            && $this->permissions !== null
            && $this->permissions->hasPermission($viewer->profileId, $tenantId, CorePermissions::MESSAGES_REPLY);
    }

    // ── Mute, blocking and bots (UC.4, UC.8, UC.12; WHIT-1097) ───────────────

    /** @param array<string, string> $params */
    public function mute(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if ($v->isAgent()) {
                return Response::error('Agents can\'t mute chats.', 403);
            }
            $muted = (JsonBody::parsed($request)['muted'] ?? true) !== false;
            $this->theInbox()->setLevel($t, $v, (int) ($params['id'] ?? 0), $muted ? 'mentions' : 'all', $this->readsCustomers($t, $v));

            return Response::json(['data' => ['muted' => $muted]]);
        });
    }

    /**
     * All messages, Mentions or Nothing from one chat (WHIT-1499).
     *
     * @param array<string, string> $params
     */
    public function notify(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if ($v->isAgent()) {
                return Response::error('Agents have no notifications.', 403);
            }
            $level = JsonBody::parsed($request)['level'] ?? null;
            $level = is_string($level) ? $level : '';
            $this->theInbox()->setLevel($t, $v, (int) ($params['id'] ?? 0), $level, $this->readsCustomers($t, $v));

            return Response::json(['data' => ['notify' => $level]]);
        });
    }

    /**
     * The caller's status: PUT sets it, DELETE clears it. Answers everyone's.
     *
     * @param array<string, string> $params
     */
    public function status(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            if ($v->isAgent() || $this->personal === null) {
                return Response::error('Only people have a status.', 403);
            }
            if ($request->getMethod() === 'DELETE') {
                $this->personal->clearStatus($t, $v->profileId);
            } else {
                $body = JsonBody::parsed($request);
                $word = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
                $this->personal->setStatus($t, $v->profileId, $word('emoji'), $word('text'), $word('until') !== '' ? $word('until') : null, ($body['paused'] ?? false) === true);
            }

            return Response::json(['data' => ['statuses' => $this->personal->statuses($t)]]);
        });
    }

    /**
     * The words that notify the caller like a mention.
     *
     * @param array<string, string> $params
     */
    public function keywords(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            if ($v->isAgent() || $this->personal === null) {
                return Response::error('Agents have no notifications.', 403);
            }
            if ($request->getMethod() !== 'PUT') {
                return Response::json(['data' => ['keywords' => $this->personal->keywords($t, $v->profileId)]]);
            }
            $words = JsonBody::parsed($request)['keywords'] ?? null;
            if (!is_array($words)) {
                return Response::error('Send your words as a list.', 422);
            }

            return Response::json(['data' => ['keywords' => $this->personal->setKeywords($t, $v->profileId, $words)]]);
        });
    }

    /** Whether a customer conversation's contact is blocked, and since when. */
    /** @param array<string, string> $params */
    public function blockStatus(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            if (!$this->readsCustomers($t, $v) || $this->blocking === null) {
                return Response::error('Chat not found', 404, ['code' => 'chat_gone']);
            }

            return Response::json(['data' => $this->blocking->forConversation($t, (int) ($params['id'] ?? 0))]);
        });
    }

    /** Block a customer conversation's contact (admins: messages.manage). */
    /** @param array<string, string> $params */
    public function block(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if (!$this->manages($t, $v) || $this->blocking === null) {
                return Response::error('Only people who manage customer messages can block someone.', 403, ['code' => 'needs_messages']);
            }
            $spam = (JsonBody::parsed($request)['report_spam'] ?? false) === true;

            return Response::json(['data' => $this->blocking->blockConversation($t, (int) ($params['id'] ?? 0), $spam, $v->profileId)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function blocked(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v): Response {
            if (!$this->manages($t, $v) || $this->blocking === null) {
                return Response::error('Only people who manage customer messages see who is blocked.', 403, ['code' => 'needs_messages']);
            }

            return Response::json(['data' => $this->blocking->list($t)]);
        });
    }

    /** @param array<string, string> $params */
    public function unblock(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            if (!$this->manages($t, $v) || $this->blocking === null) {
                return Response::error('Only people who manage customer messages can unblock someone.', 403, ['code' => 'needs_messages']);
            }
            if (!$this->blocking->unblock($t, (int) ($params['id'] ?? 0))) {
                return Response::error('Not found', 404);
            }

            return Response::json(['data' => ['ok' => true]]);
        });
    }

    /** The workspace's bots (Settings › Chat). */
    /** @param array<string, string> $params */
    public function bots(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if (!$this->manages($t, $v) || $this->bots === null) {
                return Response::error('Only people who manage customer messages set up bots.', 403, ['code' => 'needs_messages']);
            }
            if ($request->getMethod() === 'PUT') {
                $body = JsonBody::parsed($request);

                return Response::json(['data' => $this->bots->save(
                    $t,
                    (string) ($params['kind'] ?? ''),
                    ($body['enabled'] ?? false) === true,
                    is_array($body['settings'] ?? null) ? $body['settings'] : [],
                    $v->profileId,
                )]);
            }

            return Response::json(['data' => $this->bots->all($t)]);
        });
    }

    private function manages(int $tenantId, ChatViewer $viewer): bool
    {
        return !$viewer->isAgent()
            && $this->permissions !== null
            && $this->permissions->hasPermission($viewer->profileId, $tenantId, CorePermissions::MESSAGES_MANAGE);
    }

    /**
     * One chat (UC.1): the viewer's team chats and, when they may read customer
     * conversations, the workspace's customer conversations, in one list.
     *
     * @param array<string, string> $params
     */
    public function inbox(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v): Response {
            $customers = $this->readsCustomers($t, $v);
            if (!$v->isAgent()) {
                $this->channels?->ensure($t);
            }

            return Response::json([
                'data' => $this->theInbox()->list($t, $v, $customers),
                'customers' => $customers,
                'threads' => ['unread' => $this->threads?->unread($t, $v) ?? 0],
                'later' => $this->later?->summary($t, $v) ?? ['due' => 0, 'not_sent' => 0, 'saved' => [], 'drafts' => []],
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function pin(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if ($v->isAgent()) {
                return Response::error('Agents can\'t pin chats.', 403);
            }
            $pinned = (JsonBody::parsed($request)['pinned'] ?? true) !== false;
            $this->theInbox()->pin($t, $v, (int) ($params['id'] ?? 0), $pinned, $this->readsCustomers($t, $v));

            return Response::json(['data' => ['pinned' => $pinned]]);
        });
    }

    /**
     * How far the viewer has read a customer conversation in Chat.
     *
     * @param array<string, string> $params
     */
    public function readCustomer(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            if ($v->isAgent()) {
                return Response::error('Chat not found', 404, ['code' => 'chat_gone']);
            }
            $messageId = (int) (JsonBody::parsed($request)['message_id'] ?? 0);
            $this->theInbox()->readCustomer($t, $v, (int) ($params['id'] ?? 0), $messageId, $this->readsCustomers($t, $v));

            return Response::json(['data' => ['ok' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->list($t, $v)]));
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->show($t, $v, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function messages(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $q = MessagesApiHandler::query($request);
            $after = isset($q['after']) && ctype_digit($q['after']) ? (int) $q['after'] : null;
            $before = isset($q['before']) && ctype_digit($q['before']) ? (int) $q['before'] : null;
            $limit = isset($q['limit']) && ctype_digit($q['limit']) ? (int) $q['limit'] : ChatService::PAGE;

            return Response::json(['data' => $this->chat->messages($t, $v, (int) ($params['id'] ?? 0), $after, $before, $limit)]);
        });
    }

    /** Start a group, or open (start if new) a direct chat with a person or one of your agents. */
    /** @param array<string, string> $params */
    public function create(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $body = JsonBody::parsed($request);
            $type = (string) ($body['type'] ?? 'group');
            if ($type === 'direct') {
                $id = isset($body['agent_id'])
                    ? $this->chat->directWithAgent($t, $v, (int) $body['agent_id'])
                    : $this->chat->directWithPerson($t, $v, (int) ($body['profile_id'] ?? 0));
            } elseif ($type === 'group' || $type === 'channel') {
                $people = is_array($body['people'] ?? null) ? array_values($body['people']) : [];
                $people = array_values(array_map('intval', array_filter($people, 'is_numeric')));
                $title = is_string($body['title'] ?? null) ? $body['title'] : '';
                $id = $type === 'group'
                    ? $this->chat->createGroup($t, $v, $title, $people, self::linkOf($body['link'] ?? null))
                    : $this->theChannels()->create(
                        $t,
                        $v,
                        $title,
                        is_string($body['topic'] ?? null) ? $body['topic'] : '',
                        is_string($body['visibility'] ?? null) ? $body['visibility'] : 'public',
                        $people,
                    );
            } else {
                return Response::error('type is channel, group or direct.', 422);
            }

            return Response::json(['data' => $this->chat->show($t, $v, $id)], 201);
        });
    }

    /**
     * "Discuss in chat" from a board, a meeting or a record (merge map C2): the
     * chat linked to it, started if new. 201 when it was started, 200 when it
     * was already there.
     *
     * @param array<string, string> $params
     */
    public function discuss(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $body = JsonBody::parsed($request);
            $link = self::linkOf($body['link'] ?? null);
            if ($link === null) {
                return Response::error('link is a board, a meeting or a record, with its id and name.', 422);
            }
            $found = $this->chat->discuss($t, $v, $link);

            return Response::json(['data' => $this->chat->show($t, $v, $found['id']) + ['created' => $found['created']]], $found['created'] ? 201 : 200);
        });
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $id = (int) ($params['id'] ?? 0);
            if ($this->channels?->isChannel($t, $id) === true) {
                $this->channels->update($t, $v, $id, $body);

                return Response::json(['data' => $this->chat->show($t, $v, $id)]);
            }
            $this->chat->update(
                $t,
                $v,
                $id,
                array_key_exists('title', $body) ? (string) $body['title'] : null,
                array_key_exists('link', $body),
                self::linkOf($body['link'] ?? null),
            );

            return Response::json(['data' => $this->chat->show($t, $v, $id)]);
        });
    }

    /** @param array<string, string> $params */
    public function addMember(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $id = (int) ($params['id'] ?? 0);
            if (isset($body['agent_id'])) {
                $this->chat->addAgent(
                    $t,
                    $v,
                    $id,
                    (int) $body['agent_id'],
                    (int) ($body['works_for'] ?? $v->profileId),
                    (string) ($body['reads'] ?? 'now'),
                    is_array($body['actions'] ?? null) ? $body['actions'] : [],
                );
            } else {
                $this->chat->addPerson($t, $v, $id, (int) ($body['profile_id'] ?? 0));
            }

            return Response::json(['data' => $this->chat->show($t, $v, $id)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function removeMember(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            $id = (int) ($params['id'] ?? 0);
            $this->chat->removeMember($t, $v, $id, (int) ($params['member'] ?? 0));

            return Response::json(['data' => ['removed' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function post(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $mentions = is_array($body['mentions'] ?? null) ? array_values(array_filter($body['mentions'], 'is_array')) : [];

            return Response::json(['data' => $this->chat->post(
                $t,
                $v,
                (int) ($params['id'] ?? 0),
                (string) ($body['body'] ?? ''),
                $mentions,
                ($body['style'] ?? null) === 'line' ? 'line' : 'message',
                self::positiveInt($body['reply_to'] ?? null),
                self::positiveInt($body['thread_root'] ?? null),
                ($body['also_to_chat'] ?? false) === true,
                is_array($body['attachments'] ?? null) ? array_values(array_filter($body['attachments'], 'is_int')) : [],
                $body['block'] ?? null,
                is_string($body['client_id'] ?? null) ? $body['client_id'] : null,
            )], 201);
        });
    }

    // ── The parts of a message (UC.6–UC.12) ──────────────────────────────────

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->chat->edit($t, $v, (int) ($params['id'] ?? 0), (string) ($body['body'] ?? ''))]);
        });
    }

    /** @param array<string, string> $params */
    public function deleteMessage(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->delete($t, $v, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function react(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->chat->react($t, $v, (int) ($params['id'] ?? 0), (string) ($body['emoji'] ?? ''))]);
        });
    }

    /** @param array<string, string> $params */
    public function pinMessage(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $pinned = (JsonBody::parsed($request)['pinned'] ?? true) !== false;

            return Response::json(['data' => $this->chat->pinMessage($t, $v, (int) ($params['id'] ?? 0), $pinned)]);
        });
    }

    /** @param array<string, string> $params */
    public function thread(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->thread($t, $v, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function search(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $q = MessagesApiHandler::query($request);

            return Response::json(['data' => $this->chat->search(
                $t,
                $v,
                (int) ($params['id'] ?? 0),
                (string) ($q['q'] ?? ''),
                self::positiveInt($q['from'] ?? null),
            )]);
        });
    }

    /** @param array<string, string> $params */
    public function state(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $q = MessagesApiHandler::query($request);
            $since = isset($q['since']) && $q['since'] !== '' ? mb_substr($q['since'], 0, 40) : null;

            return Response::json(['data' => $this->chat->state($t, $v, (int) ($params['id'] ?? 0), self::positiveInt($q['after'] ?? null) ?? 0, $since)]);
        });
    }

    /** @param array<string, string> $params */
    public function typing(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            $this->chat->typing($t, $v, (int) ($params['id'] ?? 0));

            return Response::json(['data' => ['ok' => true]]);
        });
    }

    // ── Blocks inside messages (UC.5) ────────────────────────────────────────

    /** @param array<string, string> $params */
    public function vote(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $choices = JsonBody::parsed($request)['choices'] ?? [];

            return Response::json(['data' => $this->chat->vote($t, $v, (int) ($params['id'] ?? 0), is_array($choices) ? array_values(array_filter($choices, 'is_int')) : [])]);
        });
    }

    /** @param array<string, string> $params */
    public function records(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            $q = MessagesApiHandler::query($request);
            $kind = in_array($q['type'] ?? null, ['booking', 'document'], true) ? (string) $q['type'] : 'booking';

            return Response::json(['data' => $this->chat->findRecords($t, $v, $kind, (string) ($q['q'] ?? ''))]);
        });
    }

    // ── Files, photos and voice (UC.10) ──────────────────────────────────────

    /**
     * Upload one file (multipart field `file`) to a chat; `?duration_ms=`,
     * `?width=` and `?height=` describe a voice message, video or photo.
     *
     * @param array<string, string> $params
     */
    public function upload(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            try {
                $part = UploadedFilePart::read($request, 'file');
            } catch (UploadedFilePartException $e) {
                return Response::error($e->clientMessage, $e->status);
            }
            $q = MessagesApiHandler::query($request);

            return Response::json(['data' => $this->chat->upload($t, $v, (int) ($params['id'] ?? 0), $part['bytes'], $part['media_type'], $part['filename'], [
                'duration_ms' => self::positiveInt($q['duration_ms'] ?? null),
                'width' => self::positiveInt($q['width'] ?? null),
                'height' => self::positiveInt($q['height'] ?? null),
            ])], 201);
        });
    }

    /** @param array<string, string> $params */
    public function transcribe(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $text = (string) (JsonBody::parsed($request)['transcript'] ?? '');

            return Response::json(['data' => $this->chat->transcribe($t, $v, (int) ($params['id'] ?? 0), $text)]);
        });
    }

    /**
     * A file's bytes. Photos, videos, voice and PDF show in the browser; the
     * rest download. Never sniffed by the browser, and asked for again before
     * each use ({@see PrivateFile}).
     *
     * @param array<string, string> $params
     */
    public function file(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $file = $this->chat->file($t, $v, (int) ($params['id'] ?? 0));
            $name = str_replace(['"', '\\', "\r", "\n"], '', $file['filename']);

            return PrivateFile::ofBytes($request, $file['bytes'], [
                'Content-Type' => $file['content_type'],
                'Content-Disposition' => ($file['inline'] ? 'inline' : 'attachment') . '; filename="' . (preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'file')
                    . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            ]);
        });
    }

    /**
     * The picture of a page somebody linked to.
     *
     * @param array<string, string> $params
     */
    public function linkPicture(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $picture = $this->chat->linkPicture($t, $v, (string) ($params['hash'] ?? ''));

            return PrivateFile::ofBytes($request, $picture['bytes'], [
                'Content-Type' => $picture['type'],
                'Content-Disposition' => 'inline',
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function removePreview(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->removePreview($t, $v, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function media(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $kind = MessagesApiHandler::query($request)['kind'] ?? null;

            return Response::json(['data' => $this->chat->media($t, $v, (int) ($params['id'] ?? 0), in_array($kind, ['photos', 'files'], true) ? $kind : null)]);
        });
    }

    /** The person's own choices for their chat: layout (UC.7), sections and whether they show as active. */
    /** @param array<string, string> $params */
    public function preferences(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request): Response {
            if ($request->getMethod() === 'PUT') {
                $body = JsonBody::parsed($request);
                $shows = $body['show_active'] ?? null;
                $sections = $body['sections'] ?? null;
                if (is_array($sections)) {
                    $this->chat->setSections($v->profileId, $sections);
                }
                if (array_key_exists('layout', $body) || (!is_bool($shows) && !is_array($sections))) {
                    $this->chat->setLayout($v->profileId, (string) ($body['layout'] ?? ''));
                }
                if (is_bool($shows)) {
                    $this->chat->setShowsActive($v->profileId, $shows);
                }
            }

            return Response::json(['data' => [
                'layout' => $this->chat->layout($v->profileId),
                'show_active' => $this->chat->showsActive($v->profileId),
                'sections' => $this->chat->sections($v->profileId),
            ]]);
        });
    }

    // ── Live (section 47 §4, WHIT-1495) ──────────────────────────────────────

    /** @param array<string, string> $params */
    public function here(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => [
            'active' => $this->chat->here($t, $v),
            'statuses' => $this->personal?->statuses($t) ?? [],
        ]]));
    }

    /**
     * What the caller's browser may listen to, and a short-lived token for it.
     * The web server opens the hub with it, so no page ever holds it.
     *
     * @param array<string, string> $params
     */
    public function liveToken(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v): Response {
            if ($this->live === null || $v->isAgent()) {
                return Response::error('Live updates are for people in a browser.', 403);
            }
            // The line carries plugin screens too: those a private person keeps, without the chat.
            $chats = $this->chat->repository()->isStaff($t, $v->profileId);

            $line = $this->live->subscription($t, $v->profileId, $chats && $this->readsCustomers($t, $v), $this->pluginTopicsFor($t, $v), $chats);
            if ($line['topics'] === []) {
                return Response::error('There are no live updates for you here.', 403);
            }

            return Response::json(['data' => $line])
                ->withHeaders(['Cache-Control' => 'no-store']);
        }, forEveryMember: true);
    }

    /** @param array<string, string> $params */
    public function shareProposal(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->chat->shareProposal(
                $t,
                $v,
                (int) ($params['id'] ?? 0),
                (int) ($body['proposal_id'] ?? 0),
                self::agentPrincipalId($request) ?? '',
                (string) ($body['body'] ?? ''),
            )], 201);
        });
    }

    /** @param array<string, string> $params */
    public function markRead(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $this->chat->markRead($t, $v, (int) ($params['id'] ?? 0), (int) ($body['message_id'] ?? 0));

            return Response::json(['data' => ['read' => true]]);
        });
    }

    /**
     * POST /api/chat/chats/{id}/focus `{focused: bool}`: the person is looking
     * at this chat in a focused window (sent every ChatPushNotifier::HEARTBEAT
     * seconds), or stopped. No push for that chat while they look (WHIT-1077).
     *
     * @param array<string, string> $params
     */
    public function focus(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $focused = ($body['focused'] ?? true) !== false;
            $this->chat->focus($t, $v, (int) ($params['id'] ?? 0), $focused);

            return Response::json(['data' => ['focused' => $focused]]);
        });
    }

    /** @param array<string, string> $params */
    public function approve(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->decideHeld($t, $v, (int) ($params['id'] ?? 0), true)]));
    }

    /** @param array<string, string> $params */
    public function decline(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->chat->decideHeld($t, $v, (int) ($params['id'] ?? 0), false)]));
    }

    /** @param array<string, string> $params */
    public function directory(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t) use ($request): Response {
            $q = MessagesApiHandler::query($request);

            return Response::json(['data' => $this->chat->directory($t, (string) ($q['q'] ?? ''))]);
        });
    }

    /**
     * Runs `$fn(tenantId, viewer)` with the workspace and the caller bound.
     *
     * @param callable(int, ChatViewer): Response $fn
     * @param bool $forEveryMember let private people in too ({@see ChatAudience}); $fn shows them no chat
     */
    private function guard(Request $request, callable $fn, bool $forEveryMember = false): Response
    {
        $tenantId = TenantContext::getTenantId();
        $user = $request->user;
        $profileId = is_object($user) ? ($user->profile_id ?? null) : null;
        if ($tenantId === null || !is_int($profileId) || $profileId <= 0) {
            return Response::error('Tenant context is required', 403);
        }

        try {
            // An agent answers for its person, so this comes first.
            $people = $this->chat->repository();
            if (!($forEveryMember ? $people->isMember($tenantId, $profileId) : $people->isStaff($tenantId, $profileId))) {
                return Response::error('Team chat is for the people who work here.', 403, ['code' => 'staff_only']);
            }
            $viewer = ChatViewer::person($profileId);
            if (($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT) {
                $principal = self::agentPrincipalId($request);
                $agent = $principal === null ? null : $this->chat->agentViewer($tenantId, $principal);
                // Not a workspace agent (or not this person's): it is in no chat.
                $viewer = $agent !== null && $agent->profileId === $profileId ? $agent : ChatViewer::agent(0, $profileId, '');
            }

            return $fn($tenantId, $viewer);
        } catch (ChatException $e) {
            return Response::error($e->plain(), $e->status(), $e->details());
        } catch (\Throwable $e) {
            error_log('[ChatApiHandler] request failed: ' . $e->getMessage());

            return Response::error('Something went wrong with Chat. Please try again.', 500);
        }
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value) && $value !== '0') {
            return (int) $value;
        }

        return null;
    }

    private function theInbox(): ChatInbox
    {
        if ($this->inbox === null) {
            throw new \LogicException('ChatApiHandler was built without its ChatInbox.');
        }

        return $this->inbox;
    }

    /** People who may read the workspace's customer conversations see them in Chat; agents never through Chat. */
    private function readsCustomers(int $tenantId, ChatViewer $viewer): bool
    {
        return !$viewer->isAgent()
            && $this->permissions !== null
            && $this->permissions->hasPermission($viewer->profileId, $tenantId, CorePermissions::MESSAGES_READ);
    }

    /**
     * The plugin topics this person may hear in this workspace (SDK 1.223,
     * #2862): each needs its permission, checked here, every time the token is
     * renewed. Without a permission resolver, none.
     *
     * @return list<array{plugin: string, topic: string}>
     */
    private function pluginTopicsFor(int $tenantId, ChatViewer $viewer): array
    {
        $permissions = $this->permissions;
        if ($this->pluginTopics === null || $permissions === null || $viewer->isAgent()) {
            return [];
        }

        return $this->pluginTopics->readableBy(
            $tenantId,
            static fn (string $permission): bool => $permissions->hasPermission($viewer->profileId, $tenantId, $permission),
        );
    }

    private static function agentPrincipalId(Request $request): ?string
    {
        $user = $request->user;
        $id = is_object($user) ? ($user->agent_principal_id ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array<string, mixed>|null */
    private static function linkOf(mixed $link): ?array
    {
        return is_array($link) ? $link : null;
    }
}
