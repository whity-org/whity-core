<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Inventory\BranchedPlaces;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\PlaceScope;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Sales\SalesOrders;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Sales orders (WHIT-1584, design section 31 §3.8, register IV.9).
 *
 * Signed in, under `/api/sales/orders`: list, take an order directly, show,
 * change one nothing has gone out against, deliver (in parts), invoice (in
 * parts) and cancel. Every route is gated by `sales_orders:read` or
 * `sales_orders:write` in the router; invoicing also needs `invoices:write`,
 * checked here. An accepted quote becomes an order through the quote's
 * `convert` route (target `sales_order`).
 */
final class SalesOrdersApiHandler
{
    private const MAX_PER_PAGE = 200;

    /** @param (\Closure(int, ?int): DealViewer)|null $viewer which deals a person sees; all when left out */
    public function __construct(
        private readonly SalesOrders $orders,
        private readonly ?RoleChecker $roleChecker = null,
        private readonly ?\Closure $viewer = null,
        private readonly ?BranchedInvoices $branched = null,
        private readonly ?BranchedPlaces $places = null,
    ) {
    }

    public function list(Request $request): Response
    {
        return $this->run($request, 'orders', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $int = static fn (string $k): ?int => isset($q[$k]) && ctype_digit($q[$k]) ? (int) $q[$k] : null;

            $places = $this->places($tenantId, $actor, CorePermissions::SALES_ORDERS_READ);

            return Response::json($places->stamp(['data' => $this->orders->list($tenantId, [
                'status' => isset($q['status']) && $q['status'] !== '' ? $q['status'] : null,
                'contact_id' => $int('contact_id'),
                'deal_id' => $int('deal_id'),
                'quote_id' => $int('quote_id'),
            ], max(1, min(self::MAX_PER_PAGE, (int) ($q['limit'] ?? 50))), max(0, (int) ($q['offset'] ?? 0)), $places->orderSql('o.location_id', 'o.created_by_profile_id', $actor))]));
        });
    }

    public function create(Request $request): Response
    {
        return $this->run($request, 'order', function (int $tenantId, ?int $actor) use ($request): Response {
            $body = BranchedPlaces::shipping($this->places($tenantId, $actor, CorePermissions::SALES_ORDERS_WRITE), JsonBody::parsed($request), true);
            $result = $this->orders->create($tenantId, $actor, $body, [
                'idempotency_key' => self::key($body),
            ], $this->viewer($tenantId, $actor));

            return Response::json(['data' => $this->seen($tenantId, $actor, $result['order'])], $result['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run($request, 'order', fn (int $tenantId, ?int $actor): Response => Response::json(['data' => $this->seen($tenantId, $actor, $this->orders->get($tenantId, $this->order($tenantId, $actor, $params, CorePermissions::SALES_ORDERS_READ)))]));
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params): Response
    {
        return $this->run($request, 'order', fn (int $tenantId, ?int $actor): Response => Response::json([
            'data' => $this->seen($tenantId, $actor, $this->orders->update($tenantId, $this->order($tenantId, $actor, $params), $actor, BranchedPlaces::shipping($this->places($tenantId, $actor, CorePermissions::SALES_ORDERS_WRITE), JsonBody::parsed($request), false), $this->viewer($tenantId, $actor))),
        ]));
    }

    /** @param array<string, string> $params */
    public function deliver(Request $request, array $params): Response
    {
        return $this->run($request, 'delivery', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $lines = $body['lines'] ?? null;
            if ($lines !== null && (!is_array($lines) || !array_is_list($lines))) {
                throw SalesRejectedException::field('lines', 'lines is a list of {line_id, quantity}, or left out to deliver everything left');
            }
            $result = $this->orders->deliver(
                $tenantId,
                $this->order($tenantId, $actor, $params),
                $actor,
                $lines,
                is_string($body['note'] ?? null) ? $body['note'] : '',
                is_string($body['delivered_on'] ?? null) ? $body['delivered_on'] : null,
                ['idempotency_key' => self::key($body)],
            );

            return Response::json(['data' => $this->seen($tenantId, $actor, $result['order']), 'delivery' => $result['delivery']], $result['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function invoice(Request $request, array $params): Response
    {
        return $this->run($request, 'invoice', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            if ($actor === null || !$this->may($tenantId, $actor, CorePermissions::INVOICES_WRITE)) {
                return Response::error('You need permission to create invoices', 403, ['code' => 'forbidden']);
            }
            $body = JsonBody::parsed($request);
            $lines = $body['lines'] ?? null;
            if ($lines !== null && (!is_array($lines) || !array_is_list($lines))) {
                throw SalesRejectedException::field('lines', 'lines is a list of {line_id, quantity}, or left out to invoice what is ready');
            }
            $result = $this->orders->invoice($tenantId, $this->order($tenantId, $actor, $params), $actor, $lines, ['idempotency_key' => self::key($body)]);

            return Response::json(['data' => $this->seen($tenantId, $actor, $result['order']), 'invoice' => $result['invoice']], $result['repeated'] ? 200 : 201);
        });
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->run($request, 'order', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            $body = JsonBody::parsed($request);

            return Response::json(['data' => $this->seen($tenantId, $actor, $this->orders->cancel($tenantId, $this->order($tenantId, $actor, $params), $actor, is_string($body['reason'] ?? null) ? $body['reason'] : ''))]);
        });
    }

    /** @param array<string, string> $params */
    public function delivery(Request $request, array $params): Response
    {
        return $this->run($request, 'delivery', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->order($tenantId, $actor, $params, CorePermissions::SALES_ORDERS_READ);
            $delivery = $this->orders->delivery($tenantId, (int) $params['deliveryId']);
            if ($delivery['order_id'] !== (int) $params['id']) {
                return Response::error('Delivery not found', 404);
            }

            return Response::json(['data' => $delivery + ['order' => $this->orders->customerView($tenantId, (int) $params['id'])]]);
        });
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function places(int $tenantId, ?int $actor, string $permission): PlaceScope
    {
        return $this->places?->scope($tenantId, $actor, $permission) ?? PlaceScope::whole();
    }

    /** @param array<string, string> $params the id of an order this person works with (WHIT-1897) */
    private function order(int $tenantId, ?int $actor, array $params, string $permission = CorePermissions::SALES_ORDERS_WRITE): int
    {
        $this->places?->salesOrder($tenantId, $this->places($tenantId, $actor, $permission), (int) $params['id'], $actor);

        return (int) $params['id'];
    }

    private function viewer(int $tenantId, ?int $actor): DealViewer
    {
        return $this->viewer === null ? DealViewer::everyone() : ($this->viewer)($tenantId, $actor);
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function seen(int $tenantId, ?int $actor, array $order): array
    {
        $order = $this->orders->seenBy($tenantId, $order, $this->viewer($tenantId, $actor));

        // The order's invoices are the books': null, not none, for somebody who doesn't read invoices.
        if ($actor !== null && !$this->may($tenantId, $actor, CorePermissions::INVOICES_READ, true)) {
            return ['invoices' => null, 'invoiced_minor' => null] + $order;
        }
        if ($actor === null || $this->branched === null || !is_array($order['invoices'] ?? null)) {
            return $order;
        }
        $theirs = array_values(array_filter($order['invoices'], fn (array $i): bool => !$this->branched->hidden($tenantId, $actor, 'invoice', (int) $i['id'])));

        return count($theirs) === count($order['invoices']) ? $order : [
            'invoices' => $theirs,
            'invoiced_minor' => array_sum(array_map(static fn (array $i): int => $i['status'] === 'cancelled' ? 0 : (int) $i['total_minor'], $theirs)),
        ] + $order;
    }

    private function may(int $tenantId, int $profileId, string $permission, bool $readOnly = false): bool
    {
        if ($this->roleChecker === null) {
            return true;
        }

        return $this->roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId)
            && \Whity\Mcp\Auth\McpCallerScope::permits(\Whity\Mcp\Auth\McpCallerScope::active(), $permission, $readOnly);
    }

    /** @param array<string, mixed> $body */
    private static function key(array $body): ?string
    {
        return is_string($body['idempotency_key'] ?? null) && $body['idempotency_key'] !== '' ? $body['idempotency_key'] : null;
    }

    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for sales orders', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (SalesRejectedException | InventoryRejectedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[SalesOrdersApiHandler] ' . $area . ' failed', $e);

            return Response::error('Something went wrong with sales orders. Try again.', 500);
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
