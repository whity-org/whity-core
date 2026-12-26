<?php

declare(strict_types=1);

namespace Tests\Core\Document\Routing;

use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Routing\RouteAction;

/**
 * The trail's action vocabulary is CLOSED, and closed in two places that must
 * agree: {@see RouteAction} in PHP, and the CHECK constraint migration 112 puts
 * on `document_route_events.action`.
 *
 * WHY THIS TEST EXISTS RATHER THAN A COMMENT SAYING "KEEP THESE IN SYNC"
 * ---------------------------------------------------------------------
 * The two can drift in both directions, and each direction fails at a different
 * time and reads differently:
 *
 *  - a verb added to PHP but not the CHECK is a `RouteAction::` constant that
 *    every writer can reference and the DATABASE refuses at insert, so it fails
 *    at run time, in a transaction, as a driver error;
 *  - a verb added to the CHECK but not PHP is a value the schema admits and no
 *    reader in the engine can render, and since the trail is append-only such a
 *    row cannot be corrected afterwards.
 *
 * Both are cheap to prevent and expensive to discover, which is exactly the
 * shape that earns a pin. The migration source is read as TEXT rather than
 * introspected from a live database on purpose: this has to fail on the SQLite
 * unit run too, and SQLite does not expose a CHECK constraint anywhere it can be
 * queried back.
 */
final class RouteActionVocabularyTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../../../database/migrations/112_create_document_routing.php';

    /** WHIT-919: the one migration that widens the trail's CHECK, for the whole routes plan. */
    private const WIDENING = __DIR__ . '/../../../../database/migrations/226_add_route_send_back_and_versions.php';

    /** WHIT-2118: adds `handed_on`. The CHECK in force is the one it installs. */
    private const HANDED_ON = __DIR__ . '/../../../../database/migrations/512_add_route_handed_on.php';

    /** WHIT-1856: adds `changed` and `return_asked`. */
    private const CHANGED = __DIR__ . '/../../../../database/migrations/491_add_route_changed_and_return_asked.php';

    /** WHIT-1856: adds `taken_back`. */
    private const TAKEN_BACK = __DIR__ . '/../../../../database/migrations/487_add_route_taken_back.php';

    public function testThePhpVocabularyAndTheSchemaCheckConstraintAgree(): void
    {
        // The CHECK in force is the one migration 512 installs, over 491's, over 487's, over
        // 226's, over 112's. Each WIDE list must start with the list before it, in order, so
        // widening only ever adds; the pin below compares PHP against the last.
        $original = file_get_contents(self::MIGRATION);
        self::assertIsString($original, 'migration 112 must be readable');
        self::assertSame(1, preg_match("/CHECK \(action IN \(([^)]*)\)\)/", $original, $narrow));
        $narrowList = $narrow[1] ?? '';

        $widening = file_get_contents(self::WIDENING);
        self::assertIsString($widening, 'migration 226 must be readable');
        self::assertStringContainsString(
            'private const NARROW = "CHECK (action IN (' . $narrowList . '))";',
            $widening,
            'migration 226 must widen exactly the CHECK migration 112 wrote'
        );
        self::assertSame(1, preg_match('/private const WIDE = (.*?);/s', $widening, $wide));
        // Join the PHP string concatenation (`"..." . "..."`) back into one list.
        $source = preg_replace('/"\s*\.\s*"/', '', $wide[1] ?? '') ?? '';
        self::assertStringStartsWith('"CHECK (action IN (' . $narrowList . ', ', $source);

        foreach ([487 => self::TAKEN_BACK, 491 => self::CHANGED, 512 => self::HANDED_ON] as $number => $path) {
            $later = file_get_contents($path);
            self::assertIsString($later, "migration {$number} must be readable");
            $joined = preg_replace('/"\s*\.\s*"/', '', $later) ?? '';
            self::assertStringContainsString('private const NARROW = ' . $source . ';', $joined, "migration {$number} must widen exactly the CHECK before it");
            self::assertSame(1, preg_match('/private const WIDE = (.*?);/s', $joined, $wide));
            self::assertStringStartsWith(substr($source, 0, -3) . ', ', $wide[1] ?? '');
            $source = $wide[1] ?? '';
        }

        $matched = preg_match(
            "/CHECK \(action IN \(([^)]*)\)\)/",
            $source,
            $m
        );
        self::assertSame(
            1,
            $matched,
            'migration 512 must still CHECK-constrain `action`. A trail whose action column accepts '
            . 'any string is a trail whose readers must handle any string, and the first typo becomes '
            . 'a permanent row nothing renders.'
        );

        // assertSame above guarantees the match succeeded, so group 1 exists.
        // The emptiness check below is the real guard — a regex that matched
        // with an empty capture would otherwise compare an empty list against
        // an empty list and pass while checking nothing.
        $verbList = $m[1];
        self::assertNotSame('', $verbList, 'the CHECK constraint must expose its verb list');

        preg_match_all("/'([a-z_]+)'/", $verbList, $verbs);
        $inSchema = $verbs[1];
        sort($inSchema);

        $inPhp = RouteAction::all();
        sort($inPhp);

        self::assertSame(
            $inSchema,
            $inPhp,
            'RouteAction::all() and migration 112\'s CHECK constraint have drifted. A verb in one and '
            . 'not the other is either a constant the database refuses at insert, or a value the '
            . 'schema admits that no reader can render — and the trail is append-only, so the second '
            . 'cannot be cleaned up afterwards.'
        );
    }

    public function testEveryConstantIsInTheAllList(): void
    {
        // all() is what the pin above compares, so a constant missing from it
        // would be invisible to that comparison — the pin has to be complete to
        // mean anything.
        $reflection = new \ReflectionClass(RouteAction::class);
        $declared = array_values(array_filter(
            $reflection->getConstants(),
            static fn (mixed $v): bool => is_string($v)
        ));
        sort($declared);

        $all = RouteAction::all();
        sort($all);

        self::assertSame($declared, $all, 'every string constant on RouteAction must appear in all()');
    }

    public function testIssuedIsNotSomethingARecipientCanDo(): void
    {
        // A route is issued by CREATING it. Accepting `issued` as a recipient act
        // would let somebody mint a second beginning for a circulation already
        // under way — a trail with two starts, which no reader can order.
        self::assertNotContains(RouteAction::ISSUED, RouteAction::recipientActions());
        self::assertSame(
            [RouteAction::FORWARDED, RouteAction::ACKNOWLEDGED, RouteAction::RETURNED],
            RouteAction::recipientActions()
        );
        // WHIT-919: sending back and resubmitting are their own entry points,
        // not answers to an ordinary item, so they are not in this list.
        self::assertNotContains(RouteAction::SENT_BACK, RouteAction::recipientActions());
        self::assertNotContains(RouteAction::RESUBMITTED, RouteAction::recipientActions());
    }

    public function testOnlyTheThreeAnsweringActsCloseAnInboxRow(): void
    {
        foreach (RouteAction::recipientActions() as $action) {
            self::assertTrue(RouteAction::closesRecipient($action), "{$action} must close the actor's row");
        }

        // A note records something; it does not answer the item. That is what
        // lets anyone who can see the document add one — including somebody who
        // already acted and has nothing left to close.
        self::assertFalse(RouteAction::closesRecipient(RouteAction::NOTED));
        self::assertFalse(RouteAction::closesRecipient(RouteAction::ISSUED));
    }
}
