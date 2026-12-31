<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\ChatEventPosts;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\ChatWebhooks;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * Incoming webhooks (design section 47 §6, WHIT-1501): making and deleting
 * them, for the people who look after a channel, and the address programs
 * post to; and which Whity events a channel posts (WHIT-1504).
 *
 * {@see receive()} needs no sign-in: the secret in the address names the
 * webhook, and its row the workspace and the channel. It answers in plain text
 * because the programs that already post to Slack look for "ok".
 */
final class ChatWebhooksApiHandler
{
    public function __construct(
        private readonly ChatWebhooks $webhooks,
        private readonly ChatRepository $chats,
        private readonly SharedStoreInterface $store,
        private readonly ?ChatEventPosts $events = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function events(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $events = $this->events ?? throw new ChatException('Whity can\'t post here yet.', 404);
            $chatId = (int) ($params['id'] ?? 0);
            if ($request->getMethod() !== 'PUT') {
                return Response::json(['data' => $events->list($t, $v, $chatId)]);
            }
            $names = JsonBody::parsed($request)['events'] ?? null;
            if (!is_array($names)) {
                throw new ChatException('Choose from the list.');
            }

            return Response::json(['data' => $events->choose($t, $v, $chatId, $names)]);
        });
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $t, ChatViewer $v): Response => Response::json(['data' => $this->webhooks->list($t, $v, (int) ($params['id'] ?? 0))]));
    }

    /** @param array<string, string> $params */
    public function create(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($request, $params): Response {
            $name = JsonBody::parsed($request)['name'] ?? null;
            $made = $this->webhooks->create($t, $v, (int) ($params['id'] ?? 0), is_string($name) ? $name : '');

            return Response::json(['data' => [
                'id' => $made['id'],
                'name' => $made['name'],
                'address' => ODataFeedHandler::origin($request) . '/api/v1/public/chat-webhooks/' . $made['secret'],
            ]], 201);
        });
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $t, ChatViewer $v) use ($params): Response {
            $this->webhooks->delete($t, $v, (int) ($params['id'] ?? 0), (int) ($params['webhook'] ?? 0));

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function receive(Request $request, array $params = []): Response
    {
        try {
            $webhook = $this->webhooks->bySecret((string) ($params['secret'] ?? ''));
            if ($webhook === null) {
                return self::plain('This address does not work. It may have been deleted in Whity.', 404);
            }
            $limited = RateLimits::chatWebhook()->hit($this->store, 'chat:webhook:' . $webhook['id']);
            if ($limited !== null) {
                return $limited;
            }
            if (TenantContext::getTenantId() !== $webhook['tenant_id']) {
                TenantContext::setTenantId($webhook['tenant_id']);
            }
            $this->webhooks->receive($webhook, JsonBody::parsed($request));

            return self::plain('ok', 200);
        } catch (ChatException $e) {
            return self::plain($e->plain(), $e->status());
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ChatWebhooksApiHandler] a post failed', $e);

            return self::plain('It was not posted. Try again later.', 500);
        }
    }

    private static function plain(string $words, int $status): Response
    {
        return new Response($status, $words, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** @param callable(int, ChatViewer): Response $fn */
    private function guard(Request $request, callable $fn): Response
    {
        $tenantId = TenantContext::getTenantId();
        $user = $request->user;
        $profileId = is_object($user) ? ($user->profile_id ?? null) : null;
        if ($tenantId === null || !is_int($profileId) || $profileId <= 0) {
            return Response::error('Tenant context is required', 403);
        }
        // Nobody's agent lets another program in.
        if (($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT || !$this->chats->isStaff($tenantId, $profileId)) {
            return Response::error('Team chat is for the people who work here.', 403);
        }

        try {
            return $fn($tenantId, ChatViewer::person($profileId));
        } catch (ChatException $e) {
            return Response::error($e->plain(), $e->status(), $e->details());
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ChatWebhooksApiHandler] request failed', $e);

            return Response::error('Something went wrong with Chat. Please try again.', 500);
        }
    }
}
