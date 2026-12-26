<?php

declare(strict_types=1);

namespace Tests\Unit\Chat;

use PHPUnit\Framework\TestCase;

/**
 * Three kinds of conversation share one set of tables: `team`, `customer` and
 * `private` (WHIT-1742, design section 51 §3). A query that names its kind can
 * never show a private chat. This test finds every query on those tables that
 * names none, and fails for one that isn't in {@see self::DECIDED}.
 *
 * When it fails for a query you wrote: add the kind to it (`c.kind = 'team'`).
 * Where that is wrong or can't be done, add it to the list with the reason
 * no private chat's words, files or people can reach somebody who isn't in it.
 *
 * It reads core's PHP and its plugins as text, one statement at a time. It
 * can't see a table whose name is put together from pieces, so don't do that
 * with these three.
 */
final class ConversationReadersTest extends TestCase
{
    private const TABLES = '/\b(?:FROM|JOIN|UPDATE)\s+(?:conversations|messages|chat_attachments)\b/';

    /** The statement compares the conversation's kind with one of the three, itself or with the constant that does. */
    private const NAMES_ITS_KIND = "/(?<![a-z_.])(?:c\\.)?kind\\s*=\\s*'(?:team|customer|private)'|CUSTOMER_ONLY/";

    /**
     * Class::method, or Class::CONSTANT => how many of its statements name no
     * kind. The comment above each group says why that is safe.
     *
     * @var array<string, int>
     */
    private const DECIDED = [
        // ChatService and ChatThreads reach these with a chat or message that ChatRepository::findChat() or message() found, and both name the kind team.
        'ChatRepository::changedSince' => 1,
        'ChatRepository::decideHeldMessage' => 1,
        'ChatRepository::deleteMessage' => 1,
        'ChatRepository::editMessage' => 1,
        'ChatRepository::floorSince' => 1,
        'ChatRepository::lastReply' => 1,
        'ChatRepository::latestReplies' => 1,
        'ChatRepository::pinnedMessages' => 1,
        'ChatRepository::rename' => 1,
        'ChatRepository::search' => 1,
        'ChatRepository::setPinned' => 1,
        'ChatRepository::threadMessages' => 1,
        'ChatRepository::threadSummaries' => 1,
        'ChatRepository::touch' => 1,
        'ChatRepository::unreadCount' => 1,
        'ChatRepository::unreadLines' => 1,
        'ChatRepository::updateMessage' => 1,
        // As above, and PrivateGroups and PrivateDirects, which ask PrivateChatRule first.
        'ChatRepository::insertMessage' => 1,
        'ChatRepository::maxMessageId' => 1,
        'ChatRepository::messages' => 1,
        'ChatRepository::messagesByIds' => 1,
        'ChatRepository::sentBefore' => 1,
        // Starts from `chats` or `chat_members`, where a private chat has no row.
        'ChannelRepository::addStaff' => 1,
        'ChannelRepository::visible' => 1,
        'ChatGuestPush::posted' => 1,
        'ChatGuests::lastMessageId' => 1,
        'ChatEventPosts::postedAlready' => 1,
        'ChatThreads::UNREAD' => 1,
        'ChatThreads::list' => 1,
        // Pieces of the one query in ChatSearch::rows(), which names team and customer; files() is given what it found.
        'ChatSearch::files' => 1,
        'ChatSearch::find' => 3,
        'ChatSearch::joins' => 1,
        // Reads the kind itself, and answers "not found" for one it doesn't know.
        'ChatInbox::kindOf' => 1,
        'ChatInbox::readCustomer' => 1,
        // By a message or chat that ChatService, or PrivateGroups, PrivateDirects or PrivateChatReports, has found by its kind. FROM is read by the
        // file's id too: ChatService then finds its chat, which names team, and PrivateChatLines compares it with the chat the person can read.
        'ChatAttachments::FROM' => 1,
        'ChatAttachments::attach' => 1,
        // For a private chat alone: PrivateChatKeeping found it in private_chats, and deletes the conversation itself by its kind.
        'ChatAttachments::deleteForConversation' => 1,
        'ChatAttachments::deleteForMessage' => 1,
        'ChatAttachments::media' => 1,
        'ChatAttachments::setTranscript' => 1,
        // Runs for a customer's message that has just arrived, in the conversation it arrived in.
        'ChatBots::handOver' => 1,
        'ChatBots::sentLately' => 1,
        // Its `$live` names the kind customer; it is put together in another statement.
        'ConversationContacts::conversationFor' => 4,
        // MessagingService reaches these with a conversation that ConversationRepository found, which names the kind customer.
        'ConversationContacts::addresses' => 1,
        'ConversationRepository::assign' => 1,
        'ConversationRepository::linkCustomer' => 1,
        'ConversationRepository::setStatus' => 1,
        'ConversationRepository::touch' => 1,
        'ConversationRepository::useChannel' => 1,
        'CoreMessaging::build' => 1,
        'MessageRepository::find' => 1,
        'MessageRepository::forConversation' => 1,
        'MessageRepository::hasExternalId' => 1,
        'MessageRepository::lastInboundAt' => 1,
        'MessageRepository::markFailed' => 1,
        'MessageRepository::markSent' => 1,
        'MessageRepository::threadIds' => 1,
        'MessageRepository::withDeliveryLock' => 1,
        // Its conditions come from filters(), which always starts with the kind customer.
        'ConversationRepository::count' => 1,
        'ConversationRepository::filters' => 1,
        'ConversationRepository::list' => 1,
        // What an export of the workspace leaves out: every conversation but customers' and public team channels. A private chat is never one of those.
        'WorkspaceData::PRIVATE_ROWS' => 1,
        'WorkspaceData::privateRowSql' => 1,
        // How many conversations go with a workspace, private ones too: a number for its owner, and nothing of what is in them.
        'DeletionPreview::COUNTS' => 1,
        // Its OPEN_CONVERSATIONS names the kind customer; only those are assigned to somebody.
        'WorkspaceLeaving::openConversations' => 1,
        'MemberDeparture::unassignConversations' => 1,
        // Only a message to or from a channel is queued, can fail or has a channel's id. A private message has the status noted and no such id.
        'MessageRepository::applyStatus' => 2,
        'MessageRepository::cancel' => 1,
        'MessageRepository::conversationForExternalIds' => 1,
        'MessageRepository::findByExternalIdInTenant' => 1,
        'MessageRepository::hasExternalIdInTenant' => 1,
        'MessageRepository::markSentAgain' => 1,
        'MessageRepository::notSent' => 1,
        'MessageRepository::startSending' => 1,
        'MessageRepository::wasSent' => 1,
        // Count for one person in one private chat, which PrivateGroups or PrivateDirects found by its kind.
        'PrivateChatLines::writtenLately' => 1,
        'PrivateChatLines::unread' => 1,
        // Half of a query: the other half, in the same method, names the kind.
        'PrivateDirects::rows' => 1,
    ];

    public function testEveryReaderOfConversationsNamesItsKindOrIsDecided(): void
    {
        $found = self::readers();
        $decided = self::DECIDED;
        ksort($decided);

        self::assertSame($decided, $found, 'A query reads conversations, messages or their files and names no kind of conversation, or one in the list is gone. Read the comment of this class.');
    }

    public function testItSeesAQueryThatNamesNoKind(): void
    {
        $code = <<<'PHP'
            <?php
            final class Example {
                private const COUNT = 'SELECT COUNT(*) FROM messages m WHERE m.tenant_id = 1';
                public function team(): string { return "SELECT 1 FROM conversations c WHERE c.kind = 'team'"; }
                public function escaped(): string { return 'SELECT 1 FROM conversations c WHERE c.kind = \'team\''; }
                public function members(): string { return "SELECT 1 FROM messages x JOIN memberships m ON m.kind = 'customer'"; }
                public function all(int $id): void {
                    $one = "SELECT 1
                              FROM conversations WHERE id = {$id}";
                    $two = 'SELECT a.id ' . 'FROM chat_attachments a';
                    $call = array_map(static fn (int $x): string => 'DELETE FROM chat_lists', [$id]);
                }
            }
            PHP;

        self::assertSame(['Example::COUNT' => 1, 'Example::all' => 2, 'Example::members' => 1], self::unnamed($code, 'Example'));
    }

    /** @return array<string, int> */
    private static function readers(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [$root . '/public/index.php'];
        foreach (['src', 'plugins', 'sdk/src'] as $folder) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        $found = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents($file);
            if (preg_match(self::TABLES, $code) === 1) {
                $found += self::unnamed($code, basename($file, '.php'));
            }
        }
        ksort($found);

        return $found;
    }

    /** @return array<string, int> Class::method, or Class::CONSTANT => statements that name no kind */
    private static function unnamed(string $code, string $class): array
    {
        $found = [];
        $where = '(outside)';
        $statement = '';
        $expect = null;
        foreach (token_get_all($code) as $token) {
            [$type, $text] = is_array($token) ? $token : [null, $token];
            if ($type === T_FUNCTION || $type === T_CONST) {
                $expect = $type;
            } elseif ($expect !== null && $type !== null && preg_match('/^[A-Za-z_]\w*$/D', $text) === 1) {
                // Not only T_STRING: a method may be called `list`.
                $where = $text;
                $expect = null;
            } elseif ($expect !== null && $text === '(') {
                // A closure has no name of its own; it belongs to its method.
                $expect = null;
            }
            if (in_array($type, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                $statement .= str_replace("\\'", "'", $type === T_CONSTANT_ENCAPSED_STRING ? substr($text, 1, -1) : $text);
            } elseif ($type === T_STRING || $type === T_VARIABLE) {
                $statement .= ' ' . $text . ' ';
            } elseif ($type === null && $text === ';') {
                if (preg_match(self::TABLES, $statement) === 1 && preg_match(self::NAMES_ITS_KIND, $statement) !== 1) {
                    $key = $class . '::' . $where;
                    $found[$key] = ($found[$key] ?? 0) + 1;
                }
                $statement = '';
            }
        }
        ksort($found);

        return $found;
    }
}
