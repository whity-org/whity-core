<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The proposal option catalog and the provider price book (WHIT-1472, design
 * section 44 §4, §9), under `/api/proposals`: catalogs, groups, options with
 * their drafts and published versions, templates, and price-book entries
 * with their checks.
 *
 * Every route is gated in the router: reading with `proposals:read`,
 * changing with `proposals:catalog`. An agent's change is a proposal its
 * person accepts (no write declares an undo).
 */
final class ProposalsCatalogApiHandler
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly PriceBook $priceBook,
    ) {
    }

    // ── catalogs, groups, templates ──────────────────────────────────────

    public function catalogs(Request $request): Response
    {
        return $this->run($request, 'catalogs', fn (int $tenantId): Response => Response::json([
            'data' => $this->catalog->catalogs($tenantId, (self::query($request)['archived'] ?? '') === 'true'),
        ]));
    }

    public function createCatalog(Request $request): Response
    {
        return $this->run($request, 'catalogs', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->catalog->createCatalog($tenantId, JsonBody::parsed($request), $actor)], 201));
    }

    /** @param array<string, string> $params */
    public function catalogShow(Request $request, array $params): Response
    {
        return $this->run($request, 'catalogs', fn (int $tenantId): Response => Response::json([
            'data' => $this->catalog->catalog($tenantId, (int) $params['id'], (self::query($request)['archived'] ?? '') === 'true'),
        ]));
    }

    /** @param array<string, string> $params */
    public function updateCatalog(Request $request, array $params): Response
    {
        return $this->run($request, 'catalogs', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->updateCatalog($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function createGroup(Request $request, array $params): Response
    {
        return $this->run($request, 'groups', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->createGroup($tenantId, (int) $params['id'], JsonBody::parsed($request))], 201));
    }

    /** @param array<string, string> $params */
    public function updateGroup(Request $request, array $params): Response
    {
        return $this->run($request, 'groups', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->updateGroup($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function createTemplate(Request $request, array $params): Response
    {
        return $this->run($request, 'templates', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->catalog->createTemplate($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)], 201));
    }

    /** @param array<string, string> $params */
    public function updateTemplate(Request $request, array $params): Response
    {
        return $this->run($request, 'templates', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->updateTemplate($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    // ── options ──────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function createOption(Request $request, array $params): Response
    {
        return $this->run($request, 'options', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->catalog->createOption($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)], 201));
    }

    /** @param array<string, string> $params */
    public function option(Request $request, array $params): Response
    {
        return $this->run($request, 'options', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->option($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function updateOption(Request $request, array $params): Response
    {
        return $this->run($request, 'options', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->updateOption($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function saveDraft(Request $request, array $params): Response
    {
        return $this->run($request, 'options', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->catalog->saveDraft($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)]));
    }

    /** @param array<string, string> $params */
    public function discardDraft(Request $request, array $params): Response
    {
        return $this->run($request, 'options', function (int $tenantId) use ($params): Response {
            $this->catalog->discardDraft($tenantId, (int) $params['id']);

            return Response::json(['data' => $this->catalog->option($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function publish(Request $request, array $params): Response
    {
        return $this->run($request, 'options', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $note = JsonBody::parsed($request)['note'] ?? '';
            if (!is_string($note)) {
                throw ProposalsRejectedException::field('note', 'note is a line on what changed');
            }

            return Response::json(['data' => $this->catalog->publish($tenantId, (int) $params['id'], $note, $actor)]);
        });
    }

    /** @param array<string, string> $params */
    public function publishReady(Request $request, array $params): Response
    {
        return $this->run($request, 'options', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $note = JsonBody::parsed($request)['note'] ?? '';
            if (!is_string($note)) {
                throw ProposalsRejectedException::field('note', 'note is a line on what changed');
            }

            return Response::json(['data' => $this->catalog->publishReady($tenantId, (int) $params['id'], $note, $actor)]);
        });
    }

    /** @param array<string, string> $params */
    public function version(Request $request, array $params): Response
    {
        return $this->run($request, 'options', fn (int $tenantId): Response => Response::json(['data' => $this->catalog->version($tenantId, (int) $params['id'])]));
    }

    // ── the price book ───────────────────────────────────────────────────

    public function priceBook(Request $request): Response
    {
        return $this->run($request, 'price book', function (int $tenantId) use ($request): Response {
            $q = self::query($request);

            return Response::json($this->priceBook->list($tenantId, [
                'q' => $q['q'] ?? null,
                'stale' => ($q['stale'] ?? '') === 'true',
                'archived' => ($q['archived'] ?? '') === 'true',
            ]));
        });
    }

    public function createPrice(Request $request): Response
    {
        return $this->run($request, 'price book', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->priceBook->create($tenantId, JsonBody::parsed($request), $actor)], 201));
    }

    /** @param array<string, string> $params */
    public function price(Request $request, array $params): Response
    {
        return $this->run($request, 'price book', fn (int $tenantId): Response => Response::json(['data' => $this->priceBook->get($tenantId, (int) $params['id'])]));
    }

    /** @param array<string, string> $params */
    public function updatePrice(Request $request, array $params): Response
    {
        return $this->run($request, 'price book', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->priceBook->update($tenantId, (int) $params['id'], JsonBody::parsed($request), $actor)]));
    }

    /** @param array<string, string> $params */
    public function priceChecks(Request $request, array $params): Response
    {
        return $this->run($request, 'price book', fn (int $tenantId): Response => Response::json(['data' => $this->priceBook->checks($tenantId, (int) $params['id'])]));
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for proposals', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (ProposalsRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[ProposalsCatalogApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with the proposal catalog. Try again.', 500);
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }
}
