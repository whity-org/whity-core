<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Catalogue\AddOns;
use Whity\Core\Catalogue\CatalogueRejectedException;
use Whity\Core\Catalogue\Categories;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Catalogue\ListingSubject;
use Whity\Core\Contacts\ContactRejectedException;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\Http\PrivateFile;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\States\StateActor;
use Whity\Core\States\StateMachines;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;
use Whity\Sdk\States\State;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateRejected;
use Whity\Sdk\States\Step;

/**
 * The menu and opening hours, for the people who keep them (WHIT-1520, design
 * section 45 §6.5). Customers read {@see PublicMenuApiHandler}.
 *
 * PERMISSIONS: reading on `catalogue:read`, changing on `catalogue:write`;
 * putting the menu online on `settings:write`, as the booking page is. Ids
 * from another workspace answer 404, never 403.
 *
 * AGENTS: the routes are MCP tools in `core.catalogue`. No write declares an
 * undo, so whatever an agent changes is a proposal its person approves.
 */
final class CatalogueApiHandler
{
    /** @param \Closure(int): string $currencyFor the workspace's currency */
    public function __construct(
        private readonly Listings $listings,
        private readonly Categories $categories,
        private readonly AddOns $addOns,
        private readonly ListingMedia $media,
        private readonly OpeningHours $hours,
        private readonly StateMachines $states,
        private readonly SettingsService $settings,
        private readonly RoleChecker $roleChecker,
        private readonly \Closure $currencyFor,
        private readonly TenantHostRepository $tenants,
        private readonly string $webUrl,
    ) {
    }

    // ── listings ─────────────────────────────────────────────────────────

    public function listings(Request $request): Response
    {
        return $this->run($request, 'listings', function (int $tenantId) use ($request): Response {
            $q = self::query($request);
            $page = max(1, (int) ($q['page'] ?? 1));
            $perPage = min(Listings::MAX_PER_PAGE, max(1, (int) ($q['per_page'] ?? 50)));
            $found = $this->listings->list($tenantId, [
                'q' => $q['q'] ?? null,
                'status' => $q['status'] ?? null,
                'category_id' => isset($q['category_id']) ? (int) $q['category_id'] : null,
            ], $perPage, ($page - 1) * $perPage);

            return Response::json(['data' => $found['data'], 'pagination' => [
                'page' => $page, 'perPage' => $perPage, 'total' => $found['total'], 'totalPages' => (int) ceil($found['total'] / $perPage),
            ]]);
        });
    }

    public function createListing(Request $request): Response
    {
        return $this->run($request, 'listing', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->listings->create($tenantId, JsonBody::parsed($request), $actor, $this->permissions($tenantId, $actor)),
        ], 201));
    }

    /** @param array<string, string> $params */
    public function listing(Request $request, array $params): Response
    {
        return $this->run($request, 'listing', function (int $tenantId, ?int $actor) use ($params): Response {
            $id = (int) $params['id'];

            return Response::json(['data' => $this->listings->show($tenantId, $id) + ['steps' => $this->steps($tenantId, $id, $actor)]]);
        });
    }

    /** @param array<string, string> $params */
    public function updateListing(Request $request, array $params): Response
    {
        return $this->run($request, 'listing', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->listings->update($tenantId, (int) $params['id'], JsonBody::parsed($request), $this->permissions($tenantId, $actor)),
        ]));
    }

    /** @param array<string, string> $params */
    public function deleteListing(Request $request, array $params): Response
    {
        return $this->run($request, 'listing', function (int $tenantId) use ($params): Response {
            $this->listings->delete($tenantId, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    /**
     * Takes one step: `to` a state, and a few words why if it asks for them.
     *
     * @param array<string, string> $params
     */
    public function stepListing(Request $request, array $params): Response
    {
        return $this->run($request, 'step', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            if (!is_string($body['to'] ?? null) || !is_string($body['reason'] ?? '')) {
                throw CatalogueRejectedException::field('to', 'to is the state it goes to, such as live');
            }
            $id = (int) $params['id'];
            $this->states->take($tenantId, ListingSubject::SUBJECT, $id, $body['to'], StateActor::person($actor ?? 0), $body['reason'] ?? '');

            return Response::json(['data' => $this->listings->show($tenantId, $id) + ['steps' => $this->steps($tenantId, $id, $actor)]]);
        });
    }

    /** @param array<string, string> $params */
    public function listingHistory(Request $request, array $params): Response
    {
        return $this->run($request, 'history', function (int $tenantId) use ($params): Response {
            $machine = $this->states->machine($tenantId, ListingSubject::SUBJECT);
            $changes = $this->states->history($tenantId, ListingSubject::SUBJECT, (int) $params['id']);
            $names = $this->states->peopleIn($tenantId, $changes);

            return Response::json(['data' => array_map(static fn (StateChange $c): array => [
                'id' => $c->id, 'from' => $c->from, 'to' => $c->to,
                'to_label' => $machine->state($c->to)->label ?? null,
                'by' => $c->by, 'profile_id' => $c->profileId, 'person' => $names[$c->profileId ?? 0] ?? null,
                'agent_id' => $c->agentId, 'reason' => $c->reason, 'at' => $c->at,
            ], $changes)]);
        });
    }

    // ── photos ───────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function addPhoto(Request $request, array $params): Response
    {
        return $this->run($request, 'photo', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $part = UploadedFilePart::read($request, 'file');
            $this->media->add($tenantId, (int) $params['id'], $part['bytes'], $part['filename'], $actor);

            return Response::json(['data' => $this->listings->show($tenantId, (int) $params['id'])], 201);
        });
    }

    /** @param array<string, string> $params */
    public function updatePhoto(Request $request, array $params): Response
    {
        return $this->run($request, 'photo', function (int $tenantId) use ($request, $params): Response {
            $this->media->update($tenantId, (int) $params['id'], (int) $params['photo_id'], JsonBody::parsed($request));

            return Response::json(['data' => $this->listings->show($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function deletePhoto(Request $request, array $params): Response
    {
        return $this->run($request, 'photo', function (int $tenantId) use ($params): Response {
            $this->media->remove($tenantId, (int) $params['id'], (int) $params['photo_id']);

            return Response::json(['data' => $this->listings->show($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function photo(Request $request, array $params): Response
    {
        return $this->run($request, 'photo', function (int $tenantId) use ($request, $params): Response {
            $file = $this->media->bytes($tenantId, (int) $params['id'], false);

            return PrivateFile::ofBytes($request, $file['bytes'], ['Content-Type' => $file['content_type']]);
        });
    }

    /** @param array{bytes: string, content_type: string} $file */
    public static function image(array $file, string $cache): Response
    {
        return new Response(200, $file['bytes'], [
            'Content-Type' => $file['content_type'],
            'Content-Length' => (string) strlen($file['bytes']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $cache,
        ]);
    }

    // ── sections and add-ons ─────────────────────────────────────────────

    public function categories(Request $request): Response
    {
        return $this->run($request, 'sections', fn (int $tenantId): Response => Response::json(['data' => $this->categories->list($tenantId)]));
    }

    public function createCategory(Request $request): Response
    {
        return $this->run($request, 'section', fn (int $tenantId): Response => Response::json(['data' => $this->categories->create($tenantId, JsonBody::parsed($request))], 201));
    }

    /** @param array<string, string> $params */
    public function updateCategory(Request $request, array $params): Response
    {
        return $this->run($request, 'section', fn (int $tenantId): Response => Response::json(['data' => $this->categories->update($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function deleteCategory(Request $request, array $params): Response
    {
        return $this->run($request, 'section', function (int $tenantId) use ($params): Response {
            $this->categories->delete($tenantId, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    public function addOnGroups(Request $request): Response
    {
        return $this->run($request, 'add-ons', fn (int $tenantId): Response => Response::json(['data' => $this->addOns->list($tenantId)]));
    }

    public function createAddOnGroup(Request $request): Response
    {
        return $this->run($request, 'add-ons', fn (int $tenantId): Response => Response::json(['data' => $this->addOns->create($tenantId, JsonBody::parsed($request))], 201));
    }

    /** @param array<string, string> $params */
    public function updateAddOnGroup(Request $request, array $params): Response
    {
        return $this->run($request, 'add-ons', fn (int $tenantId): Response => Response::json(['data' => $this->addOns->update($tenantId, (int) $params['id'], JsonBody::parsed($request))]));
    }

    /** @param array<string, string> $params */
    public function deleteAddOnGroup(Request $request, array $params): Response
    {
        return $this->run($request, 'add-ons', function (int $tenantId) use ($params): Response {
            $this->addOns->delete($tenantId, (int) $params['id']);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    // ── opening hours ────────────────────────────────────────────────────

    /**
     * Its own hours, and the ones in force (a branch with none has the
     * workspace's).
     *
     * @param array<string, string> $params
     */
    public function openingHours(Request $request, array $params): Response
    {
        return $this->run($request, 'hours', fn (int $tenantId): Response => $this->hoursOf($tenantId, $params['type'], (int) $params['id']));
    }

    /** @param array<string, string> $params */
    public function replaceOpeningHours(Request $request, array $params): Response
    {
        return $this->run($request, 'hours', function (int $tenantId) use ($request, $params): Response {
            $this->hours->replace($tenantId, $params['type'], (int) $params['id'], JsonBody::parsed($request));

            return $this->hoursOf($tenantId, $params['type'], (int) $params['id']);
        });
    }

    private function hoursOf(int $tenantId, string $type, int $id): Response
    {
        $now = new \DateTimeImmutable();

        return Response::json(['data' => [
            'subject_type' => $type,
            'subject_id' => $id,
            'own' => OpeningHours::present($this->hours->own($tenantId, $type, $id), $now),
            'in_force' => OpeningHours::present($this->hours->of($tenantId, $type, $id), $now),
            // WHIT-1565 (SH.10): the days the shared calendars close, shown "From the calendar".
            'closures' => $this->hours->closures($tenantId, $type, $id),
        ]]);
    }

    // ── settings ─────────────────────────────────────────────────────────

    public function showSettings(Request $request): Response
    {
        return $this->run($request, 'settings', fn (int $tenantId): Response => Response::json(['data' => $this->settingsFor($tenantId)]));
    }

    public function updateSettings(Request $request): Response
    {
        return $this->run($request, 'settings', function (int $tenantId) use ($request): Response {
            $on = JsonBody::parsed($request)['menu_page_enabled'] ?? null;
            if (!is_bool($on)) {
                throw CatalogueRejectedException::field('menu_page_enabled', 'menu_page_enabled is true or false');
            }
            $this->settings->setTenant($tenantId, SettingsRegistry::CATALOGUE_MENU_PAGE_ENABLED, $on ? 'true' : 'false');

            return Response::json(['data' => $this->settingsFor($tenantId)]);
        });
    }

    /** @return array<string, mixed> */
    private function settingsFor(int $tenantId): array
    {
        $settings = $this->settings->effective($tenantId);
        $slug = (string) $this->tenants->findSlugById($tenantId);
        $base = rtrim($this->webUrl, '/');

        return [
            'menu_page_enabled' => ($settings[SettingsRegistry::CATALOGUE_MENU_PAGE_ENABLED] ?? 'false') === 'true',
            'menu_page_url' => $slug !== '' && $base !== '' ? $base . '/menu/' . rawurlencode($slug) : null,
            'week_start' => (string) ($settings[SettingsRegistry::CALENDAR_WEEK_START] ?? ''),
            'currency' => ($this->currencyFor)($tenantId),
            'pricing_rules' => $this->listings->pricingRules($tenantId),
            'states' => array_map(static fn (State $s): array => ['key' => $s->key, 'label' => $s->label], $this->states->machine($tenantId, ListingSubject::SUBJECT)->states()),
        ];
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the steps this person may take now, for buttons */
    private function steps(int $tenantId, int $id, ?int $actor): array
    {
        return array_map(
            static fn (Step $s): array => ['to' => $s->to, 'label' => $s->label, 'needs_reason' => $s->needsReason],
            $this->states->available($tenantId, ListingSubject::SUBJECT, $id, StateActor::person($actor ?? 0))
        );
    }

    /** @return callable(string): bool what the caller may do, an agent's scope included */
    private function permissions(int $tenantId, ?int $actor): callable
    {
        $caller = \Whity\Mcp\Auth\McpCallerScope::active();

        return fn (string $permission): bool => $actor !== null
            && \Whity\Mcp\Auth\McpCallerScope::permits($caller, $permission, true)
            && $this->roleChecker->hasPermissionForProfile($actor, $permission, $tenantId);
    }

    /** @param callable(int, ?int): Response $work */
    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for the menu', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (CatalogueRejectedException | InventoryRejectedException | ContactRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (StateRejected $e) {
            return Response::error($e->clientMessage, $e->status, ['code' => $e->reason]);
        } catch (UploadedFilePartException $e) {
            return Response::error($e->clientMessage, $e->status, ['field' => 'file', 'code' => 'photo_not_sent']);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[CatalogueApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with the menu. Try again.', 500);
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $parsed);
        foreach ($parsed + $_GET as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $query[$key] = $value;
            }
        }

        return $query;
    }
}
