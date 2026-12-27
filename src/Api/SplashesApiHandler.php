<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Form\FormBanner;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Splash\OperatorKinds;
use Whity\Core\Splash\ReadySplash;
use Whity\Core\Splash\SplashRefused;
use Whity\Core\Splash\Splashes;
use Whity\Core\Splash\SplashForPerson;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Splash\Splash;
use Whity\Storage\MimeTypes;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageKey;

/**
 * Splash screens after sign-in (WHIT-1802, design section 52).
 *
 * `/api/v1/me/splash`: the one waiting for the signed-in person, and their
 * answer. `/api/v1/splashes`: a workspace's own, for people with
 * `splash:manage`; in the system workspace, the operator's for every workspace.
 */
final class SplashesApiHandler
{
    /** @param null|\Closure(int): list<array{plugin: string, splash: Splash}> $ready the plugins' own, ready made */
    public function __construct(
        private readonly Splashes $splashes,
        private readonly SplashForPerson $person,
        private readonly OperatorKinds $kinds,
        private readonly StorageDriverInterface $storage,
        private readonly ?AuditLogger $audit = null,
        private readonly ?\Closure $ready = null,
    ) {
    }

    // ── The signed-in person ─────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function waiting(Request $request, array $params = []): Response
    {
        return $this->run($request, fn (int $tenantId, ?int $me): Response => Response::json([
            'data' => $me === null ? null : $this->person->waiting($tenantId, $me),
        ]));
    }

    /** @param array<string, string> $params */
    public function answer(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request, $params): Response {
            $answer = self::body($request)['answer'] ?? null;
            if ($me === null) {
                throw SplashRefused::notFound();
            }
            $this->person->answer($tenantId, $me, (int) $params['id'], is_string($answer) ? $answer : '');

            return new Response(204);
        });
    }

    // ── The people who make them ─────────────────────────────────────────

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->splashes->list($tenantId)]));
    }

    /** @param array<string, string> $params */
    public function get(Request $request, array $params): Response
    {
        return $this->run($request, fn (int $tenantId): Response => Response::json(['data' => $this->splashes->get($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function create(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request): Response {
            $body = self::body($request);
            $from = isset($body['start_from']) ? $this->readyMade($tenantId, $body['start_from']) : null;
            unset($body['start_from']);
            $picture = $from === null ? null : ReadySplash::picture($from);
            $splash = $this->splashes->create($tenantId, $from === null ? $body : $body + ReadySplash::body($from), $me);
            if ($picture !== null) {
                $splash = $this->usePicture($tenantId, $splash['id'], ...$picture);
            }
            $this->record('splash.created', $tenantId, $me, $splash);

            return Response::json(['data' => $splash], 201);
        });
    }

    /** @param array<string, string> $params */
    public function change(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request, $params): Response {
            $before = $this->splashes->get($tenantId, (int) $params['id']);
            $splash = $this->splashes->change($tenantId, (int) $params['id'], self::body($request));
            $changed = array_values(array_filter(array_keys($splash), static fn (string $key): bool => $key !== 'numbers' && $splash[$key] !== $before[$key]));
            if ($changed !== []) {
                $this->record('splash.changed', $tenantId, $me, $splash, ['changed' => $changed]);
            }

            return Response::json(['data' => $splash]);
        });
    }

    /** @param array<string, string> $params */
    public function picture(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request, $params): Response {
            $id = (int) $params['id'];
            $this->splashes->get($tenantId, $id);
            $splash = $this->usePicture($tenantId, $id, ...self::uploaded($request));
            $this->record('splash.changed', $tenantId, $me, $splash, ['changed' => ['picture_url']]);

            return Response::json(['data' => $splash]);
        });
    }

    /** @param array<string, string> $params */
    public function publish(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($params): Response {
            $splash = $this->splashes->publish($tenantId, (int) $params['id']);
            $this->record('splash.published', $tenantId, $me, $splash);

            return Response::json(['data' => $splash]);
        });
    }

    /** @param array<string, string> $params */
    public function end(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($params): Response {
            $splash = $this->splashes->end($tenantId, (int) $params['id']);
            $this->record('splash.ended', $tenantId, $me, $splash);

            return Response::json(['data' => $splash]);
        });
    }

    /** @param array<string, string> $params */
    public function copy(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($params): Response {
            $splash = $this->splashes->copy($tenantId, (int) $params['id'], $me);
            $this->record('splash.created', $tenantId, $me, $splash, ['copy_of' => (int) $params['id']]);

            return Response::json(['data' => $splash], 201);
        });
    }

    /** @param array<string, string> $params */
    public function delete(Request $request, array $params): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($params): Response {
            $was = $this->splashes->delete($tenantId, (int) $params['id']);
            $this->forget($tenantId, is_string($was['picture']) ? $was['picture'] : '');
            $this->record('splash.deleted', $tenantId, $me, $was);

            return Response::json(['data' => ['id' => $was['id'], 'deleted' => true]]);
        });
    }

    /** @param array<string, string> $params */
    public function settings(Request $request, array $params = []): Response
    {
        return $this->run($request, fn (int $tenantId): Response => $this->settingsJson($tenantId));
    }

    /** @param array<string, string> $params */
    public function changeSettings(Request $request, array $params = []): Response
    {
        return $this->run($request, function (int $tenantId, ?int $me) use ($request): Response {
            $shows = self::body($request)['shows'] ?? null;
            if (!is_array($shows)) {
                throw new SplashRefused('Some values need fixing.', 422, ['shows' => 'Give true or false for each kind.']);
            }
            $was = $this->kinds->shows($tenantId);
            $this->kinds->choose($tenantId, $shows);
            $changed = array_diff_assoc($this->kinds->shows($tenantId), $was);
            if ($changed !== []) {
                $this->audit?->record('splash.kinds.changed', [
                    'tenant_id' => $tenantId, 'actor_user_id' => $me, 'target_type' => 'tenant', 'target_id' => $tenantId,
                    'metadata' => ['shows' => $changed],
                ]);
            }

            return $this->settingsJson($tenantId);
        });
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> the splash with its new picture */
    private function usePicture(int $tenantId, int $id, string $bytes, string $ext): array
    {
        $bytes = \Whity\Core\Storage\PictureMetadata::strip($bytes);
        $name = 'splash-' . substr(hash('sha256', $bytes), 0, 24) . '.' . $ext;
        $this->storage->put(StorageKey::build($tenantId, 'branding', $name), $bytes, ['ContentType' => MimeTypes::forExtension($ext)]);
        try {
            $previous = $this->splashes->setPicture($tenantId, $id, $name);
        } catch (SplashRefused $e) {
            $this->forget($tenantId, $name);
            throw $e;
        }
        if ($previous !== $name) {
            $this->forget($tenantId, $previous);
        }

        return $this->splashes->get($tenantId, $id);
    }

    private function readyMade(int $tenantId, mixed $id): Splash
    {
        foreach ($this->ready === null ? [] : ($this->ready)($tenantId) as $one) {
            if ($id === $one['plugin'] . '/' . $one['splash']->id) {
                return $one['splash'];
            }
        }
        throw new SplashRefused('Some values need fixing.', 422, ['start_from' => 'This ready-made splash screen is not here any more.']);
    }

    private function settingsJson(int $tenantId): Response
    {
        return Response::json(['data' => [
            'shows' => $this->kinds->shows($tenantId),
            'may_choose' => $this->kinds->mayChoose($tenantId),
            'hidden_in' => $tenantId === Splashes::OPERATOR ? $this->kinds->hiddenIn() : null,
            // The operator's splashes reach every workspace, and roles belong to one.
            'roles' => $tenantId === Splashes::OPERATOR ? [] : $this->splashes->rolesToChoose($tenantId),
            'ready' => array_map(
                static fn (array $one): array => ['id' => $one['plugin'] . '/' . $one['splash']->id, 'plugin' => $one['plugin'], 'heading' => $one['splash']->heading],
                $this->ready === null ? [] : ($this->ready)($tenantId),
            ),
        ]]);
    }

    /**
     * @param array<string, mixed> $splash
     * @param array<string, mixed> $extra
     */
    private function record(string $action, int $tenantId, ?int $me, array $splash, array $extra = []): void
    {
        $texts = is_array($splash['texts']) ? $splash['texts'] : [];
        $name = ($texts['en']['heading'] ?? '') !== '' ? $texts['en']['heading'] : ($texts['ar']['heading'] ?? '');
        if ($splash['kind'] !== null) {
            $extra += ['kind' => $splash['kind']];
        }
        if ($splash['kind'] === OperatorKinds::REQUIRED) {
            $extra += ['notice_for' => $splash['notice_for'], 'reason' => $splash['reason']];
        }
        $this->audit?->record($action, [
            'tenant_id' => $tenantId, 'actor_user_id' => $me, 'target_type' => 'splash', 'target_id' => $splash['id'],
            'metadata' => ['name' => $name === '' ? '#' . $splash['id'] : $name, 'reach' => $splash['reach'], 'link' => $splash['link']] + $extra,
        ]);
    }

    /** Deletes a picture nothing shows any more. Best effort: one left behind costs storage only. */
    private function forget(int $tenantId, string $name): void
    {
        if ($name === '' || $this->splashes->uses($tenantId, $name)) {
            return;
        }
        try {
            $this->storage->delete(StorageKey::build($tenantId, 'branding', $name));
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[SplashesApiHandler] could not delete a picture', $e);
        }
    }

    /** @return array{0: string, 1: string} the bytes and the extension */
    private static function uploaded(Request $request): array
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        $path = $file?->getStreamPath() ?? '';
        $bytes = $path !== '' && is_file($path) ? file_get_contents($path) : false;
        if ($bytes === false || $bytes === '') {
            throw new SplashRefused('Choose a picture.', 422, ['file' => 'Choose a picture.']);
        }
        if (strlen($bytes) > FormBanner::IMAGE_MAX_BYTES) {
            throw new SplashRefused('The picture is too big.', 422, ['file' => 'The picture must be 5 MB or smaller.']);
        }
        $ext = FormBanner::imageExtension($bytes);
        if ($ext === null) {
            throw new SplashRefused('This file is not a picture we can show.', 422, ['file' => 'Use a PNG, JPEG or WebP picture.']);
        }

        return [$bytes, $ext];
    }

    /** @return array<array-key, mixed> */
    private static function body(Request $request): array
    {
        $body = json_decode($request->getBody() !== '' ? $request->getBody() : '{}', true);
        if (!is_array($body)) {
            throw new SplashRefused('Send a JSON object.', 400);
        }

        return $body;
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Choose a workspace first.', 403);
            }
            $user = $request->user;

            return $work($tenantId, is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null);
        } catch (SplashRefused $e) {
            return Response::error($e->clientMessage, $e->status, $e->fields === [] ? [] : ['fields' => $e->fields]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[SplashesApiHandler]', $e);

            return Response::error('Something went wrong with the splash screens. Try again.', 500);
        }
    }
}
