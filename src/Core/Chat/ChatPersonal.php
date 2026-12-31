<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Text\SearchText;

/**
 * What a person says about themself in a workspace's Chat: their status, and
 * the words that notify them like a mention (design section 47 §6, WHIT-1499).
 *
 * A status follows "I'm away" (OR.1): while an away period is in force the team
 * sees the person is away, until when and the message they left, with their own
 * emoji and words when they set some.
 */
final class ChatPersonal
{
    public const MAX_KEYWORDS = 20;
    public const MAX_KEYWORD = 40;
    public const MAX_TEXT = 100;

    public function __construct(
        private readonly PDO $db,
        private readonly AwayService $away,
        private readonly ?\Closure $clock = null,
    ) {
    }

    // ── Status ───────────────────────────────────────────────────────────────

    /**
     * Everyone's status now, for the people who have one.
     *
     * @return list<array{profile_id: int, emoji: string|null, text: string|null, until: string|null, paused: bool, away: array{back_on: string, message: string|null}|null}>
     */
    public function statuses(int $tenantId): array
    {
        $now = $this->now();
        $stmt = $this->db->prepare(
            "SELECT s.profile_id, s.status_emoji, s.status_text, s.status_until, s.status_paused
               FROM chat_profile_settings s
              WHERE s.tenant_id = :tid AND (s.status_emoji IS NOT NULL OR s.status_text IS NOT NULL)
                AND (s.status_until IS NULL OR s.status_until > :now)
                AND EXISTS (SELECT 1 FROM memberships m
                             WHERE m.tenant_id = s.tenant_id AND m.profile_id = s.profile_id AND m.kind = 'member' AND m.status = 'active')
                AND " . ChatAudience::allows('s.profile_id', 's.tenant_id') . "
              ORDER BY s.profile_id LIMIT 2000"
        );
        $stmt->execute([':tid' => $tenantId, ':now' => gmdate('Y-m-d H:i:s', $now)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['profile_id'];
            $out[$id] = [
                'profile_id' => $id,
                'emoji' => $row['status_emoji'] !== null ? (string) $row['status_emoji'] : null,
                'text' => $row['status_text'] !== null ? (string) $row['status_text'] : null,
                'until' => $row['status_until'] !== null ? (new DateTimeImmutable((string) $row['status_until'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z') : null,
                'paused' => DbBool::of($row['status_paused']),
                'away' => null,
            ];
        }
        foreach ($this->away->inForce($tenantId, $this->away->dayIn($tenantId, $now)) as $id => $away) {
            if (!ChatAudience::mayBeIn($this->db, $tenantId, $id)) {
                continue;
            }
            $own = $out[$id] ?? ['profile_id' => $id, 'emoji' => null, 'text' => null, 'until' => null, 'paused' => false, 'away' => null];
            $own['away'] = $away;
            $out[$id] = $own;
        }

        return array_values($out);
    }

    /** @throws ChatException when it says nothing, or ends in the past */
    public function setStatus(int $tenantId, int $profileId, string $emoji, string $text, ?string $until, bool $paused): void
    {
        $emoji = trim($emoji);
        $text = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $text)), 0, self::MAX_TEXT);
        if ($emoji !== '' && !ChatService::isEmoji($emoji)) {
            throw new ChatException('Pick an emoji for your status.', reason: 'status_emoji');
        }
        if ($emoji === '' && $text === '') {
            throw new ChatException('Pick an emoji or write a few words.', reason: 'status_empty');
        }
        $end = null;
        if ($until !== null) {
            $at = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d/', $until) === 1 ? strtotime($until) : false;
            if ($at === false || $at <= $this->now() || $at > $this->now() + 366 * 86400) {
                throw new ChatException('Choose a later time for your status to end, within a year.', reason: 'later_time');
            }
            $end = gmdate('Y-m-d H:i:s', $at);
        }
        $this->write($tenantId, $profileId, $emoji !== '' ? $emoji : null, $text !== '' ? $text : null, $end, $paused);
    }

    public function clearStatus(int $tenantId, int $profileId): void
    {
        $this->write($tenantId, $profileId, null, null, null, false);
    }

    private function write(int $tenantId, int $profileId, ?string $emoji, ?string $text, ?string $until, bool $paused): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO chat_profile_settings (tenant_id, profile_id, status_emoji, status_text, status_until, status_paused, updated_at)
             VALUES (:tid, :pid, :emoji, :text, :until, :paused, :now)
             ON CONFLICT (tenant_id, profile_id) DO UPDATE SET status_emoji = excluded.status_emoji, status_text = excluded.status_text,
                 status_until = excluded.status_until, status_paused = excluded.status_paused, updated_at = excluded.updated_at'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':emoji', $emoji);
        $stmt->bindValue(':text', $text);
        $stmt->bindValue(':until', $until);
        $stmt->bindValue(':paused', $paused, PDO::PARAM_BOOL);
        $stmt->bindValue(':now', gmdate('Y-m-d H:i:s', $this->now()));
        $stmt->execute();
    }

    // ── Keywords ─────────────────────────────────────────────────────────────

    /** @return list<string> */
    public function keywords(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare('SELECT keywords FROM chat_profile_settings WHERE tenant_id = :tid AND profile_id = :pid');
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return self::words($stmt->fetchColumn());
    }

    /**
     * @param array<mixed> $keywords
     * @return list<string> as kept
     * @throws ChatException when there are too many, or one is too long
     */
    public function setKeywords(int $tenantId, int $profileId, array $keywords): array
    {
        $kept = [];
        foreach ($keywords as $word) {
            $word = is_string($word) ? trim((string) preg_replace('/\s+/u', ' ', $word)) : '';
            $folded = SearchText::fold($word);
            if ($folded === '' || isset($kept[$folded])) {
                continue;
            }
            if (mb_strlen($word) > self::MAX_KEYWORD) {
                throw new ChatException('Keep each word or phrase under ' . self::MAX_KEYWORD . ' letters.', reason: 'keyword_long', values: ['max' => self::MAX_KEYWORD]);
            }
            $kept[$folded] = $word;
        }
        if (count($kept) > self::MAX_KEYWORDS) {
            throw new ChatException('You can have up to ' . self::MAX_KEYWORDS . ' words or phrases.', reason: 'keywords_full', values: ['max' => self::MAX_KEYWORDS]);
        }
        $kept = array_values($kept);
        $this->db->prepare(
            'INSERT INTO chat_profile_settings (tenant_id, profile_id, keywords, updated_at) VALUES (:tid, :pid, :words, :now)
             ON CONFLICT (tenant_id, profile_id) DO UPDATE SET keywords = excluded.keywords, updated_at = excluded.updated_at'
        )->execute([
            ':tid' => $tenantId,
            ':pid' => $profileId,
            ':words' => $kept === [] ? null : json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ':now' => gmdate('Y-m-d H:i:s', $this->now()),
        ]);

        return $kept;
    }

    /**
     * Whose keyword a message says, and which one.
     *
     * @return array<int, string> by profile id
     */
    public function keywordsIn(int $tenantId, string $body): array
    {
        if (trim($body) === '') {
            return [];
        }
        $stmt = $this->db->prepare('SELECT profile_id, keywords FROM chat_profile_settings WHERE tenant_id = :tid AND keywords IS NOT NULL');
        $stmt->execute([':tid' => $tenantId]);
        $folded = SearchText::fold($body);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (self::words($row['keywords']) as $word) {
                if (self::says($folded, $word)) {
                    $out[(int) $row['profile_id']] = $word;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Whether folded text says a word, whole: "cat" is not in "category".
     * Arabic writes "and", "with", "to" and "the" onto the next word, so
     * "والطحين" says "طحين".
     */
    private static function says(string $folded, string $word): bool
    {
        $word = SearchText::fold($word);
        $joined = preg_match('/^\p{Arabic}/u', $word) === 1 ? '(?:[وف]?[بكل]?(?:ال|ل)?)' : '';

        return preg_match('/(?<![\p{L}\p{N}])' . $joined . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $folded) === 1;
    }

    /** @return list<string> */
    private static function words(mixed $json): array
    {
        $words = is_string($json) ? json_decode($json, true) : null;

        return is_array($words) ? array_values(array_filter($words, 'is_string')) : [];
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
