<?php

declare(strict_types=1);

namespace Tests\Sdk\Chat;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Chat\ObjectConversations;

/**
 * The promises of {@see ObjectConversations} (WHIT-1594), kept by the host and
 * by the fake plugins test with. The calls run in workspace 1, whose staff is
 * person 10; person 12 is staff of workspace 2; person 14 is a customer.
 */
abstract class ObjectConversationsContractTestCase extends TestCase
{
    protected const WORKSPACE = 1;
    protected const OTHER = 2;
    protected const STAFF = 10;
    protected const COURIER = 12;
    protected const CUSTOMER = 14;

    abstract protected function conversations(): ObjectConversations;

    public function testOneConversationPerThing(): void
    {
        $c = $this->conversations();
        $id = $c->open('acme_orders:order', '42', 'Order 42', [self::STAFF]);

        self::assertSame($id, $c->open('acme_orders:order', '42', 'Order 42'));
        self::assertSame($id, $c->find('acme_orders:order', '42'));
        self::assertNull($c->find('acme_orders:order', '43'));
        self::assertNotSame($id, $c->open('acme_orders:order', '43', 'Order 43'));
    }

    public function testGuestsAndTheirWorkspaces(): void
    {
        $c = $this->conversations();
        $id = $c->open('acme_orders:order', '42', 'Order 42');
        $c->addGuest($id, self::CUSTOMER, ObjectConversations::CUSTOMER);
        $c->addGuest($id, self::CUSTOMER, ObjectConversations::CUSTOMER);
        $c->addGuest($id, self::COURIER, ObjectConversations::MOVER, self::OTHER);
        $c->removeGuest($id, self::COURIER);

        $this->refused(fn () => $c->addGuest($id, self::CUSTOMER, ObjectConversations::CUSTOMER, self::OTHER), ConversationRefused::INVALID);
        $this->refused(fn () => $c->addGuest($id, self::COURIER, ObjectConversations::MOVER), ConversationRefused::INVALID);
        $this->refused(fn () => $c->addGuest($id, self::COURIER, 'driver', self::OTHER), ConversationRefused::INVALID);
        $this->refused(fn () => $c->addGuest($id, self::STAFF, ObjectConversations::VENDOR, self::WORKSPACE), ConversationRefused::INVALID);
        $this->refused(fn () => $c->addGuest($id, self::CUSTOMER, ObjectConversations::MOVER, self::OTHER), ConversationRefused::NOT_STAFF);
        $this->refused(fn () => $c->addGuest(999999, self::CUSTOMER, ObjectConversations::CUSTOMER), ConversationRefused::NOT_FOUND);
    }

    public function testNobodyJoinsAClosedConversation(): void
    {
        $c = $this->conversations();
        $id = $c->open('acme_orders:order', '42', 'Order 42');
        $c->close($id);
        $c->close($id);

        $this->refused(fn () => $c->addGuest($id, self::CUSTOMER, ObjectConversations::CUSTOMER), ConversationRefused::CLOSED);
    }

    public function testWhatIsRefused(): void
    {
        $c = $this->conversations();
        $this->refused(fn () => $c->open('acme_orders:order', '1 OR 1', 'x'), ConversationRefused::INVALID);
        $this->refused(fn () => $c->open('acme_orders:order', '1', ''), ConversationRefused::INVALID);
        $this->refused(fn () => $c->open('acme_orders:order', '1', 'x', [self::COURIER]), ConversationRefused::NOT_STAFF);
        $this->refused(fn () => $c->close(999999), ConversationRefused::NOT_FOUND);
    }

    protected function refused(callable $call, string $reason): void
    {
        try {
            $call();
            self::fail('Expected ' . $reason);
        } catch (ConversationRefused $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());
        }
    }
}
