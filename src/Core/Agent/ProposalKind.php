<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

/**
 * What kind of thing an agent asks for (WHIT-2154): an order, a letter,
 * messages, money, or a change that stays inside. The server says it, from the
 * route the operation runs; never the agent's words, and never the window's
 * guess.
 *
 * What isn't in the lists below has no kind (null), and a client reads that as
 * "open it and read it first". Plugins' own tools have none, because core can't
 * tell what they send.
 */
final class ProposalKind
{
    public const ORDER   = 'order';
    public const LETTER  = 'letter';
    public const MESSAGE = 'message';
    public const MONEY   = 'money';
    public const CHANGE  = 'change';

    /** How long what leaves the workspace waits after the yes, when the app asks for it. */
    public const HOLD_SECONDS = 1800;

    /** Paths as {@see ProposalSubjects::plainPath()} writes them. */
    private const ROUTES = [
        '/api/inventory/purchase-orders/{id}/submit'   => self::ORDER,
        '/api/accounting/invoices/{id}/send'           => self::LETTER,
        '/api/sales/quotes/{id}/send'                  => self::LETTER,
        '/api/proposals/{id}/send'                     => self::LETTER,
        '/api/proposals/setups'                        => self::LETTER,
        '/api/messages/conversations'                  => self::MESSAGE,
        '/api/messages/conversations/{id}/replies'     => self::MESSAGE,
        '/api/messages/{id}/send-again'                => self::MESSAGE,
        '/api/chat/inbox/{id}/send-block'              => self::MESSAGE,
        // WHIT-2357: each person asked is told, by email too.
        '/api/routes/{routeId}/opinions'               => self::MESSAGE,
        '/api/payments/intents/{id}/refunds'           => self::MONEY,
        '/api/payments/intents/{id}/capture'           => self::MONEY,
        '/api/accounting/payments'                     => self::MONEY,
        '/api/accounting/payments-made'                => self::MONEY,
        '/api/calendar/bookings/{id}/deposit/refund'   => self::MONEY,
    ];

    /** What can wait before it goes. Money can't: it is asked about once more instead. */
    private const HELD = [self::ORDER, self::LETTER, self::MESSAGE];

    /**
     * @param string|null $path the route the operation runs, or null when it runs none
     * @param int         $tier {@see ProposalTier}
     */
    public static function of(?string $path, int $tier): ?string
    {
        if ($path === null) {
            return null;
        }

        return self::ROUTES[ProposalSubjects::plainPath($path)] ?? ($tier === ProposalTier::ORDINARY ? self::CHANGE : null);
    }

    public static function canWait(?string $kind): bool
    {
        return in_array($kind, self::HELD, true);
    }
}
