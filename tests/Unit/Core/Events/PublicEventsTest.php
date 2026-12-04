<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use PHPUnit\Framework\TestCase;
use Whity\Core\Chat\ChatRecordLinks;
use Whity\Core\Events\PublicEvents;
use Whity\Sdk\Hooks\EventCatalogue;

/** The public events (WHIT-1504) follow only what already happened, and each is about a record Chat can show. */
final class PublicEventsTest extends TestCase
{
    public function testEachFollowsAnEventNobodyCanRefuse(): void
    {
        foreach (PublicEvents::ALL as $name => $event) {
            self::assertMatchesRegularExpression('/^[a-z_]+\.[a-z_]+$/D', $name);
            self::assertLessThanOrEqual(60, strlen($name), 'the column is that wide');
            self::assertSame(EventCatalogue::QUEUED, EventCatalogue::get($event['hook'])?->kind, $name);
            $original = EventCatalogue::get(substr($event['hook'], 0, -strlen('.async')));
            self::assertSame([EventCatalogue::OBSERVE, $event['hook']], [$original?->kind, $original?->async], $name);
            self::assertContains($event['record'], ChatRecordLinks::KINDS, $name);
            self::assertArrayHasKey($event['record'], PublicEvents::API_PATHS, $name);
        }
    }

    public function testItIsAboutTheRecordTheHookCarried(): void
    {
        self::assertSame(3, PublicEvents::about('deal.won', ['deal_id' => 3]));
        self::assertNull(PublicEvents::about('deal.won', []));
        self::assertNull(PublicEvents::about('user.deleted', ['id' => 3]));
        self::assertSame(7, PublicEvents::about('invoice.issued', ['invoice_id' => 7, 'kind' => 'sale']));
        self::assertNull(PublicEvents::about('invoice.issued', ['invoice_id' => 7, 'kind' => 'sale_credit']));
    }
}
