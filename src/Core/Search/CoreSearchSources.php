<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use DateTimeZone;
use PDO;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Branch\BranchAccess;

/**
 * The record types core searches (WHIT-783): documents, forms, people, units,
 * items, deals, leads, contacts, invoices, bills, quotes, bookings and messages. Each applies the same visibility as its list route.
 *
 * The queries are written here rather than borrowed from each list route's
 * repository, deliberately: those repositories match with `LOWER(...) LIKE`,
 * which folds nothing in Arabic, and the document repository is being reworked
 * by the editor's M4c. The visibility rules are restated, not reinvented: the
 * document rule mirrors {@see \Whity\Core\Document\DocumentRepository}'s
 * VISIBLE_TO_CALLER, and its real-engine test pins that the two agree.
 */
final class CoreSearchSources
{
    /**
     * @param \Closure(int): DateTimeZone $zone a workspace's own clock
     * @return list<SearchSource>
     */
    public static function all(PDO $db, BranchAccess $branches, \Closure $zone): array
    {
        $invoices = new BranchedInvoices($db, $branches);

        return [
            new DocumentsSearchSource($db),
            new FormsSearchSource($db),
            new PeopleSearchSource($db),
            new OusSearchSource($db),
            new ItemsSearchSource($db),
            new DealsSearchSource($db),
            new LeadsSearchSource($db),
            new ContactsSearchSource($db),
            new InvoicesSearchSource($db, $invoices),
            new InvoicesSearchSource($db, $invoices, bills: true),
            new QuotesSearchSource($db),
            new BookingsSearchSource($db, $zone),
            new MessagesSearchSource($db),
            new MessagesSearchSource($db, team: true),
        ];
    }

    /**
     * Fetch every row of a prepared statement bound with $params and the integer $limit.
     *
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    public static function fetch(PDO $db, string $sql, array $params, int $limit): array
    {
        $stmt = $db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
