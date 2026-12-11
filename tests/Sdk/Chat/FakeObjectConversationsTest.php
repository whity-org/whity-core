<?php

declare(strict_types=1);

namespace Tests\Sdk\Chat;

use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Chat\ObjectConversations;
use Whity\Sdk\Testing\FakeObjectConversations;

/** The fake plugins test with keeps the host's promises (WHIT-1594). */
final class FakeObjectConversationsTest extends ObjectConversationsContractTestCase
{
    protected function conversations(): ObjectConversations
    {
        return (new FakeObjectConversations(self::WORKSPACE))
            ->staff(self::WORKSPACE, [self::STAFF])
            ->staff(self::OTHER, [self::COURIER]);
    }

    public function testNoWorkspace(): void
    {
        $this->refused(fn () => (new FakeObjectConversations(null))->find('acme_orders:order', '1'), ConversationRefused::NO_WORKSPACE);
    }
}
