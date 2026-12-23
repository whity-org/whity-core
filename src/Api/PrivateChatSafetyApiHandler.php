<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\PrivateChats\PrivateChatReports;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;

/**
 * Files, editing, taking back, stopping, closing and reports in private chats
 * (WHIT-1744, design section 51 §8), for groups and one to one alike: the
 * routes under `/direct/` are one to one.
 *
 * The routes name no permission: being in the chat, or being the one a report
 * is for, is the check ({@see PrivateChatReports} asks for `chat:moderate`).
 * That permission opens no chat: nothing here reads one for it.
 */
final class PrivateChatSafetyApiHandler extends PrivateChatsHandler
{
    public function __construct(
        private readonly PrivateGroups $groups,
        private readonly PrivateDirects $directs,
        private readonly PrivateChatReports $reports,
    ) {
    }

    /** @param array<string, string> $params */
    public function upload(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            try {
                $part = UploadedFilePart::read($request, 'file');
            } catch (UploadedFilePartException $e) {
                return Response::error($e->clientMessage, $e->status, ['code' => $e->status === 413 ? 'file_too_large' : 'file_not_stored']);
            }

            return Response::json(['data' => $this->chat($request)->upload($tenantId, $me, self::id($params), $part['bytes'], $part['media_type'], $part['filename'])], 201);
        });
    }

    /** @param array<string, string> $params */
    public function file(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => self::download($this->chat($request)->file($tenantId, $me, self::id($params), self::id($params, 'file'))));
    }

    /** @param array<string, string> $params */
    public function edit(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request)['body'] ?? null;

            return Response::json(['data' => $this->chat($request)->edit($tenantId, $me, self::id($params), self::id($params, 'message'), is_string($body) ? $body : '')]);
        });
    }

    /** @param array<string, string> $params */
    public function remove(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $this->chat($request)->remove($tenantId, $me, self::id($params), self::id($params, 'message'));

            return Response::json(['data' => ['id' => self::id($params, 'message')]]);
        });
    }

    /** @param array<string, string> $params */
    public function stop(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $person = $body['profile_id'] ?? null;
            if (!is_int($person) || $person <= 0) {
                return Response::error('Say who (profile_id).', 422);
            }

            return Response::json(['data' => $this->groups->stop($tenantId, $me, self::id($params), $person, $body['for'] ?? null)]);
        });
    }

    /** @param array<string, string> $params */
    public function letWrite(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->groups->letWrite($tenantId, $me, self::id($params), self::id($params, 'person'))]));
    }

    /** @param array<string, string> $params */
    public function close(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->setClosed($tenantId, $me, self::id($params), true)]));
    }

    /** @param array<string, string> $params */
    public function openAgain(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->directs->setClosed($tenantId, $me, self::id($params), false)]));
    }

    /** @param array<string, string> $params */
    public function report(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->reports->report($tenantId, $me, self::id($params), self::id($params, 'message'), $body['reason'] ?? null, $body['note'] ?? null)], 201);
        });
    }

    /** @param array<string, string> $params */
    public function whoHandles(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->reports->whoHandles($tenantId, $me, self::id($params), self::id($params, 'message'))]));
    }

    /** @param array<string, string> $params */
    public function myReports(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->reports->mine($tenantId, $me)]));
    }

    /** @param array<string, string> $params */
    public function toDecide(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request): Response {
            if (!$this->reports->decides($tenantId, $me)) {
                throw new ChatException('Reported messages are for the people who handle them.', 403, 'not_a_handler');
            }

            return Response::json(['data' => $this->reports->toDecide($tenantId, $me, (MessagesApiHandler::query($request)['decided'] ?? '') !== '1')]);
        });
    }

    /** @param array<string, string> $params */
    public function showReport(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->reports->show($tenantId, $me, self::id($params))]));
    }

    /** @param array<string, string> $params */
    public function reportFile(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => self::download($this->reports->file($tenantId, $me, self::id($params), self::id($params, 'file'))));
    }

    /** @param array<string, string> $params */
    public function decide(Request $request, array $params = []): Response
    {
        return $this->guard($request, function (int $tenantId, int $me) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!is_array($body['actions'] ?? null)) {
                return Response::error('Say what to do (actions). An empty list dismisses the report.', 422);
            }

            return Response::json(['data' => $this->reports->decide($tenantId, $me, self::id($params), $body['actions'], $body['stop_for'] ?? null)]);
        });
    }

    /** @param array<string, string> $params */
    public function openAfterReport(Request $request, array $params = []): Response
    {
        return $this->guard($request, fn (int $tenantId, int $me): Response => Response::json(['data' => $this->reports->openAgain($tenantId, $me, self::id($params))]));
    }

    private function chat(Request $request): PrivateGroups|PrivateDirects
    {
        return str_contains($request->getPath(), '/private-chats/direct/') ? $this->directs : $this->groups;
    }

    /** @param array{bytes: string, content_type: string, filename: string, inline: bool} $file */
    private static function download(array $file): Response
    {
        $name = str_replace(['"', '\\', "\r", "\n"], '', $file['filename']);

        return new Response(200, $file['bytes'], [
            'Content-Type' => $file['content_type'],
            'Content-Length' => (string) strlen($file['bytes']),
            'Content-Disposition' => ($file['inline'] ? 'inline' : 'attachment') . '; filename="' . (preg_replace('/[^\x20-\x7e]/', '_', $name) ?? 'file')
                . '"; filename*=UTF-8\'\'' . rawurlencode($name),
            'X-Content-Type-Options' => 'nosniff',
            // Asked for again every time: somebody taken off the list has it no longer.
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
