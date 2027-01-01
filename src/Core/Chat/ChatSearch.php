<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Text\SearchText;

/**
 * Search every chat a person can read (design section 47 §6, WHIT-1498).
 *
 * It finds what opening the chats would show them and nothing else: the chats
 * they are in, from where they may read; public channels; and customer
 * conversations, for those who may read them.
 *
 * Words match anywhere, in Arabic with or without vowel marks and in the common
 * letter forms ({@see SearchText}). They match inside a word too: Arabic writes
 * "the", "and" and "to" onto the word that follows, so whole-word search would
 * miss most of what people look for.
 *
 * Besides words, a person may type `from:`, `in:`, `before:`, `after:` and
 * `has:file` (or the same in Arabic), or choose them with buttons.
 */
final class ChatSearch
{
    public const PAGE = 30;

    private const MAX_WORDS = 8;

    /** What may be typed before a colon, in either language. */
    private const OPERATORS = [
        'from' => 'from', 'من' => 'from',
        'in' => 'in', 'في' => 'in',
        'before' => 'before', 'قبل' => 'before',
        'after' => 'after', 'بعد' => 'after',
        'has' => 'has', 'فيه' => 'has',
    ];

    private const FILES = ['file', 'files', 'ملف', 'ملفات'];

    public function __construct(private readonly PDO $db, private readonly ChatService $chat)
    {
    }

    /**
     * Which messages `$alias` a person may read, over the aliases
     * {@see self::joins()} makes. Bind `:me` to their profile.
     */
    public static function readable(string $alias): string
    {
        return "(({$alias}.id > me.reads_after_message_id) OR (me.id IS NULL AND h.type = 'channel' AND h.visibility = 'public'))";
    }

    /** The chat a message is in and the person's place in it. */
    public static function joins(string $alias): string
    {
        return "JOIN conversations c ON c.id = {$alias}.conversation_id AND c.tenant_id = {$alias}.tenant_id
                LEFT JOIN chats h ON h.conversation_id = c.id AND h.tenant_id = c.tenant_id
                LEFT JOIN chat_members me ON me.conversation_id = c.id AND me.tenant_id = c.tenant_id
                      AND me.profile_id = :me AND me.removed_at IS NULL" . ChatAudience::memberStays('me');
    }

    /**
     * @param array{q?: string, from?: int|null, in?: int|null, before?: string, after?: string, file?: bool, tz?: string, cursor?: int|null} $asked
     * @return array{data: list<array<string, mixed>>, words: list<string>, more: bool} `words` are those to mark in what was found
     * @throws ChatException when a date cannot be read
     */
    public function find(int $tenantId, ChatViewer $viewer, bool $customers, array $asked): array
    {
        if ($viewer->isAgent()) {
            throw new ChatException('Agents can\'t search chats.', 403);
        }
        $typed = self::parse(mb_substr((string) ($asked['q'] ?? ''), 0, 300));
        $zone = self::zone((string) ($asked['tz'] ?? ''));
        $where = [];
        $params = [':tid' => $tenantId, ':me' => $viewer->profileId];
        $n = 0;
        $like = static function (string $text) use (&$params, &$n): string {
            $key = ':w' . $n++;
            $params[$key] = SearchText::containsPattern(SearchText::fold($text));

            return $key . " ESCAPE '\\'";
        };

        foreach ($typed['from'] as $name) {
            if (in_array(mb_strtolower($name), ['me', 'أنا', 'انا'], true)) {
                $where[] = 'x.author_profile_id = :self' . $n . ' AND x.by_agent = FALSE';
                $params[':self' . $n++] = $viewer->profileId;
                continue;
            }
            $where[] = '((x.by_agent = FALSE AND ' . SearchText::sqlFold("COALESCE(p.display_name, '')") . ' LIKE ' . $like($name) . ')'
                . " OR (x.by_agent = TRUE AND x.source = 'chat.agent' AND " . SearchText::sqlFold("COALESCE(x.chat_meta->'agent'->>'name', '')") . ' LIKE ' . $like($name) . ')'
                . " OR (x.source = 'chat.webhook' AND " . SearchText::sqlFold("COALESCE(x.chat_meta->'webhook'->>'name', '')") . ' LIKE ' . $like($name) . ')'
                . " OR (x.kind = 'inbound' AND " . SearchText::sqlFold("COALESCE(c.contact_name, '')") . ' LIKE ' . $like($name) . '))';
        }
        foreach ($typed['in'] as $name) {
            $where[] = '(' . SearchText::sqlFold("COALESCE(c.subject, '') || ' ' || COALESCE(c.contact_name, '')") . ' LIKE ' . $like($name)
                . " OR (h.type = 'direct' AND EXISTS (SELECT 1 FROM chat_members o
                         LEFT JOIN profiles op ON op.id = o.profile_id
                         LEFT JOIN agents oa ON oa.id = o.agent_id AND oa.tenant_id = o.tenant_id
                        WHERE o.tenant_id = c.tenant_id AND o.conversation_id = c.id AND o.id <> me.id
                          AND " . SearchText::sqlFold("COALESCE(op.display_name, oa.name, '')") . ' LIKE ' . $like($name) . ')))';
        }
        if (($asked['from'] ?? null) !== null) {
            $where[] = 'x.author_profile_id = :author AND x.by_agent = FALSE';
            $params[':author'] = (int) $asked['from'];
        }
        if (($asked['in'] ?? null) !== null) {
            $where[] = 'x.conversation_id = :chat';
            $params[':chat'] = (int) $asked['in'];
        }
        foreach (['before' => '<', 'after' => '>='] as $side => $op) {
            foreach (array_filter([...$typed[$side], (string) ($asked[$side] ?? '')], static fn (string $d): bool => $d !== '') as $day) {
                $where[] = "x.created_at {$op} :d{$n}";
                $params[':d' . $n++] = self::startOf($day, $zone);
            }
        }
        if ($typed['file'] || ($asked['file'] ?? false) === true) {
            $where[] = 'EXISTS (SELECT 1 FROM chat_attachments g WHERE g.tenant_id = x.tenant_id AND g.message_id = x.id)';
        }
        if ($where === [] && $typed['words'] === []) {
            return ['data' => [], 'words' => [], 'more' => false];
        }
        if (($asked['cursor'] ?? null) !== null) {
            $where[] = 'x.id < :cursor';
            $params[':cursor'] = (int) $asked['cursor'];
        }

        // Words in the message, then words in its files. Asked apart, so that
        // the first can use the index of messages' words (migration 396).
        $shared = $params;
        $inBody = [];
        foreach ($typed['words'] as $word) {
            $inBody[] = SearchText::sqlFold('x.body_text') . ' LIKE ' . $like($word);
        }
        $rows = $this->rows($customers, [...$where, ...$inBody], $params);
        if ($typed['words'] !== []) {
            $params = $shared;
            // Not tied to the message outside: the database reads the few files once, not once per message.
            $inFiles = ['x.id IN (SELECT i.message_id FROM chat_attachments i WHERE i.tenant_id = :tidf)'];
            $params[':tidf'] = $tenantId;
            foreach ($typed['words'] as $word) {
                $inFiles[] = '(' . SearchText::sqlFold('x.body_text') . ' LIKE ' . $like($word)
                    . ' OR EXISTS (SELECT 1 FROM chat_attachments f LEFT JOIN stored_files sf ON sf.id = f.stored_file_id AND sf.tenant_id = f.tenant_id
                                    WHERE f.tenant_id = x.tenant_id AND f.message_id = x.id AND '
                    . SearchText::sqlFold("COALESCE(sf.filename, '') || ' ' || COALESCE(f.transcript, '')") . ' LIKE ' . $like($word) . '))';
            }
            $rows += $this->rows($customers, [...$where, ...$inFiles], $params);
            krsort($rows);
        }

        return [
            'data' => $this->present($tenantId, $viewer, array_slice(array_values($rows), 0, self::PAGE)),
            'words' => $typed['words'],
            'more' => count($rows) > self::PAGE,
        ];
    }

    /**
     * @param list<string>             $where
     * @param array<string, int|string> $params
     * @return array<int, array<string, mixed>> by message id, newest first
     */
    private function rows(bool $customers, array $where, array $params): array
    {
        $team = "(c.kind = 'team' AND x.source IN ('chat.person', 'chat.agent', 'chat.webhook') AND x.status = 'noted' AND " . self::readable('x') . ')';
        $stmt = $this->db->prepare(
            'SELECT x.id, x.conversation_id, x.thread_root_id, x.body_text, x.chat_meta, x.by_agent, x.kind, x.source, x.created_at,
                    x.author_profile_id, p.display_name AS author_name, c.kind AS chat_kind, c.subject, c.contact_name, c.contact_address
               FROM messages x ' . self::joins('x') . '
               LEFT JOIN profiles p ON p.id = x.author_profile_id
              WHERE x.tenant_id = :tid AND x.deleted_at IS NULL AND ' . ($customers ? "({$team} OR c.kind = 'customer')" : $team) . '
                AND ' . implode(' AND ', $where) . '
              ORDER BY x.id DESC LIMIT ' . (self::PAGE + 1)
        );
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /**
     * What was typed, taken apart: words, "exact words" in quotes, and the
     * operators, whose value may be in quotes too.
     *
     * @return array{words: list<string>, from: list<string>, in: list<string>, before: list<string>, after: list<string>, file: bool}
     */
    public static function parse(string $q): array
    {
        // Invisible marks that keep a date left to right in Arabic text come along when it is copied.
        $q = (string) preg_replace('/[\x{200E}\x{200F}\x{2066}-\x{2069}]/u', '', $q);
        $out = ['words' => [], 'from' => [], 'in' => [], 'before' => [], 'after' => [], 'file' => false];
        preg_match_all('/(?:(\p{L}+):)?(?:["“”]([^"“”]*)["“”]?|(\S+))/u', $q, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($found as $m) {
            $before = $m[1] ?? '';
            $value = trim($m[2] ?? $m[3] ?? '');
            $operator = self::OPERATORS[mb_strtolower($before)] ?? null;
            if ($value === '') {
                continue;
            }
            if ($operator === 'has' && in_array(mb_strtolower($value), self::FILES, true)) {
                $out['file'] = true;
            } elseif ($operator !== null && $operator !== 'has') {
                $value = ltrim($value, '@#');
                if ($value !== '') {
                    $out[$operator][] = $value;
                }
            } else {
                // Not one of ours ("https://…", "note:"): words like any other.
                $word = $before !== '' ? $before . ':' . $value : $value;
                if (SearchText::fold($word) !== '') {
                    $out['words'][] = $word;
                }
            }
        }
        $out['words'] = array_slice($out['words'], 0, self::MAX_WORDS);
        foreach (['from', 'in', 'before', 'after'] as $key) {
            $out[$key] = array_slice($out[$key], 0, 2);
        }

        return $out;
    }

    /** When a day begins where the person is, in the database's UTC. */
    private static function startOf(string $day, \DateTimeZone $zone): string
    {
        $western = SearchText::fold($day);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $western, $zone);
        if ($date === false || $date->format('Y-m-d') !== $western) {
            throw new ChatException('Write the date as year, month and day, like 2026-12-31.', 422, reason: 'date_wrong');
        }

        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function zone(string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name !== '' ? $name : 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * @param list<int> $messageIds
     * @return array<int, list<array{kind: string, text: string}>> a file's name, or what a voice message says
     */
    private function files(int $tenantId, array $messageIds): array
    {
        if ($messageIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($messageIds), '?'));
        $stmt = $this->db->prepare("SELECT a.message_id, a.kind, a.transcript, sf.filename FROM chat_attachments a
              LEFT JOIN stored_files sf ON sf.id = a.stored_file_id AND sf.tenant_id = a.tenant_id
             WHERE a.tenant_id = ? AND a.message_id IN ({$marks}) ORDER BY a.id");
        $stmt->execute([$tenantId, ...$messageIds]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['message_id']][] = ['kind' => (string) $r['kind'], 'text' => (string) (($r['kind'] === 'voice' ? $r['transcript'] : $r['filename']) ?? '')];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, ChatViewer $viewer, array $rows): array
    {
        $team = [];
        foreach ($rows as $r) {
            if ($r['chat_kind'] !== 'customer') {
                $team[(int) $r['conversation_id']] = true;
            }
        }
        $chats = $this->chat->titles($tenantId, $viewer, array_keys($team));
        $files = $this->files($tenantId, array_map(static fn (array $r): int => (int) $r['id'], $rows));

        return array_map(static function (array $r) use ($chats, $files): array {
            $customer = $r['chat_kind'] === 'customer';
            $agent = DbBool::of($r['by_agent']);
            $meta = is_string($r['chat_meta']) ? (array) json_decode($r['chat_meta'], true) : [];
            $contact = (string) ($r['contact_name'] ?? '') !== '' ? (string) $r['contact_name'] : (string) ($r['contact_address'] ?? '');
            $name = match (true) {
                $r['kind'] === 'inbound' => $contact,
                $agent && isset($meta['agent']['name']) => (string) $meta['agent']['name'],
                isset($meta['webhook']['name']) => (string) $meta['webhook']['name'],
                default => (string) ($r['author_name'] ?? ''),
            };

            return [
                'id' => (int) $r['id'],
                'thread_root_id' => $r['thread_root_id'] !== null ? (int) $r['thread_root_id'] : null,
                'chat' => $customer
                    ? ['id' => (int) $r['conversation_id'], 'kind' => 'customer', 'type' => null, 'title' => $contact]
                    : ['kind' => 'team'] + $chats[(int) $r['conversation_id']],
                'author' => ['name' => $name, 'agent' => $agent],
                'body' => (string) $r['body_text'],
                'posted' => ChatService::postedEvent($meta),
                'files' => $files[(int) $r['id']] ?? [],
                'created_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $r['created_at'] . ' UTC')),
            ];
        }, $rows);
    }
}
