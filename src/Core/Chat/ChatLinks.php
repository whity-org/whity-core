<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Queue\QueueService;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Storage\StoredFiles;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Storage\StorageDriverInterface;

/**
 * Link previews in team chat (design section 47 §6, WHIT-1502): the first link
 * of a message gets its page's title, the site's name and a picture; a link to
 * one of Whity's own records gets a live card ({@see ChatRecordLinks}).
 *
 * - The server looks, never the readers' browsers, so nobody's address reaches
 *   the site; the picture is kept here for the same reason. A worker does it
 *   ({@see ChatLinkJob}), so sending never waits for another site.
 * - A page is looked at once for a workspace, and again when somebody sends the
 *   link after {@see FRESH_DAYS} days.
 * - Whoever wrote the message can remove its preview. Admins turn them off.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`.
 */
final class ChatLinks
{
    public const SETTING = SettingsRegistry::CHAT_LINK_PREVIEWS;
    private const FRESH_DAYS = 7;
    /** A page with nothing to show, or that could not be reached, is looked at again sooner. */
    private const NONE_HOURS = 1;
    /** After this long a page nobody looked at shows nothing. */
    private const WAIT_SECONDS = 120;
    private const STORAGE_SEGMENT = 'chat/links';

    public function __construct(
        private readonly PDO $db,
        private readonly TenantSettingsRepository $settings,
        private readonly ?ChatRecordLinks $records = null,
        private readonly ?QueueService $queue = null,
        private readonly ?SharedStoreInterface $store = null,
        private readonly ?StorageDriverInterface $storage = null,
    ) {
    }

    public function enabled(int $tenantId): bool
    {
        return ($this->settings->valuesFor($tenantId, [self::SETTING])[self::SETTING] ?? 'true') !== 'false';
    }

    /** The first web address written in a message, as it shows there; code isn't a link. */
    public static function first(string $body): ?string
    {
        $body = (string) preg_replace(['/```.*?(```|$)/su', '/`[^`\n]+`/u'], ' ', $body);
        if (preg_match('#https?://[^\s<>]+#iu', $body, $m) !== 1) {
            return null;
        }
        $url = $m[0];
        // As web/lib/chat-format.ts does: without the punctuation of the sentence around it.
        while ($url !== '') {
            $unopened = str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(');
            if (!$unopened && preg_match('/[.,!?;:\'"*~،؛؟»”’]$/u', $url) !== 1) {
                break;
            }
            $url = mb_substr($url, 0, -1);
        }

        return preg_match('#^https?://.#i', $url) === 1 ? $url : null;
    }

    /** A message was written or changed: have its link looked at, when nobody has lately. */
    public function noticed(int $tenantId, int $messageId, string $body): void
    {
        $url = self::first($body);
        if ($url === null || $this->queue === null || ($this->records !== null && $this->records->ours($url)) || !$this->enabled($tenantId)) {
            return;
        }
        $address = LinkPage::address($url);
        if ($address === null) {
            return;
        }
        try {
            $hash = hash('sha256', $address);
            $row = $this->rows($tenantId, [$hash])[$hash] ?? null;
            if ($row !== null && self::fresh($row)) {
                return;
            }
            if ($this->store !== null && RateLimits::chatLinkPreview()->hit($this->store, 'chat:links:' . $tenantId) !== null) {
                return;
            }
            if ($row === null) {
                $this->db->prepare('INSERT INTO chat_link_previews (tenant_id, url_hash, url, created_at) VALUES (:tid, :hash, :url, NOW()) ON CONFLICT (tenant_id, url_hash) DO NOTHING')
                    ->execute([':tid' => $tenantId, ':hash' => $hash, ':url' => $address]);
            }
            $this->queue->dispatch(ChatLinkJob::NAME, ['tenant_id' => $tenantId, 'hash' => $hash, 'message_id' => $messageId], ['tenant_id' => $tenantId]);
        } catch (\Throwable) {
            // A message is never lost for want of its preview.
        }
    }

    /** Look at the page, and keep what is worth showing. */
    public function fetch(int $tenantId, string $hash, LinkPage $page): void
    {
        $row = $this->rows($tenantId, [$hash])[$hash] ?? null;
        if ($row === null || self::fresh($row) || !$this->enabled($tenantId)) {
            return;
        }
        $found = $page->read((string) $row['url']);
        $file = null;
        if ($found !== null && $found['picture'] !== null && $this->storage !== null) {
            try {
                $stored = StoredFiles::store($this->storage, $tenantId, self::STORAGE_SEGMENT, substr($hash, 0, 2), $found['picture']['bytes'], $found['picture']['type'], $found['picture']['ext']);
                $file = StoredFiles::remember($this->db, $tenantId, StoredFiles::CHAT_LINK_PICTURE, $stored, null, null);
            } catch (\Throwable) {
                // Without its picture, then.
            }
        }
        // A page that can't be reached this time keeps what it showed before.
        $keeps = $found === null && $row['state'] === 'shown';
        $this->db->prepare('UPDATE chat_link_previews SET state = :state, title = :title, site = :site, picture_file_id = :file, fetched_at = NOW() WHERE tenant_id = :tid AND url_hash = :hash')
            ->execute([
                ':state' => $found !== null || $keeps ? 'shown' : 'none',
                ':title' => $keeps ? $row['title'] : ($found['title'] ?? ''),
                ':site' => $keeps ? $row['site'] : ($found['site'] ?? ''),
                ':file' => $keeps ? $row['picture_file_id'] : $file,
                ':tid' => $tenantId,
                ':hash' => $hash,
            ]);
        if (!$keeps && $row['storage_key'] !== null) {
            try {
                $this->storage?->delete((string) $row['storage_key']);
            } catch (\Throwable) {
                // Nothing points at it any more.
            }
            StoredFiles::forget($this->db, $tenantId, (string) $row['storage_key']);
        }
    }

    /**
     * What stands under each message.
     *
     * @param array<int, string> $bodies what each message says, by its id
     * @param int $profileId the person reading, for the records
     * @return array<int, array<string, mixed>> by message id
     */
    public function present(int $tenantId, array $bodies, int $profileId): array
    {
        $out = [];
        $hashes = [];
        $cards = [];
        foreach ($bodies as $id => $body) {
            $url = str_contains($body, '://') ? self::first($body) : null;
            if ($url === null) {
                continue;
            }
            if ($this->records !== null && $this->records->ours($url)) {
                $link = $this->records->parse($url);
                if ($link !== null) {
                    $out[$id] = $cards[$link['href']] ??= $this->records->card($tenantId, $profileId, $link);
                }
                continue;
            }
            $address = LinkPage::address($url);
            if ($address !== null) {
                $hashes[$id] = [hash('sha256', $address), $url];
            }
        }
        if ($hashes === [] || !$this->enabled($tenantId)) {
            return $out;
        }
        $rows = $this->rows($tenantId, array_values(array_unique(array_column($hashes, 0))));
        foreach ($hashes as $id => [$hash, $url]) {
            $row = $rows[$hash] ?? null;
            if ($row === null || $row['state'] === 'none') {
                continue;
            }
            if ($row['state'] === 'waiting') {
                if ((int) strtotime($row['created_at'] . ' UTC') > time() - self::WAIT_SECONDS) {
                    $out[$id] = ['type' => 'waiting'];
                }
                continue;
            }
            $out[$id] = [
                'type' => 'link',
                'url' => $url,
                'title' => (string) $row['title'],
                'site' => (string) $row['site'],
                'picture' => $row['storage_key'] !== null ? '/api/v1/chat/link-pictures/' . $hash : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed>|null the card of one of Whity's own records, for the person reading */
    public function record(int $tenantId, int $profileId, string $kind, int $id): ?array
    {
        $link = ChatRecordLinks::link($kind, $id);

        return $link === null ? null : $this->records?->card($tenantId, $profileId, $link);
    }

    /** @return array{bytes: string, type: string}|null only somebody who knows the address can ask for its picture */
    public function picture(int $tenantId, string $hash): ?array
    {
        $row = $this->rows($tenantId, [$hash])[$hash] ?? null;
        if ($row === null || $row['storage_key'] === null || $this->storage === null || !$this->enabled($tenantId)) {
            return null;
        }
        try {
            return ['bytes' => $this->storage->get((string) $row['storage_key']), 'type' => (string) $row['content_type']];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $row */
    private static function fresh(array $row): bool
    {
        return $row['fetched_at'] !== null
            && (int) strtotime($row['fetched_at'] . ' UTC') > time() - ($row['state'] === 'none' ? self::NONE_HOURS * 3600 : self::FRESH_DAYS * 86400);
    }

    /**
     * @param list<string> $hashes
     * @return array<string, array<string, mixed>> by hash
     */
    private function rows(int $tenantId, array $hashes): array
    {
        if ($hashes === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($hashes), '?'));
        $stmt = $this->db->prepare("SELECT l.url_hash, l.url, l.state, l.title, l.site, l.picture_file_id, l.fetched_at, l.created_at, f.storage_key, f.content_type
              FROM chat_link_previews l LEFT JOIN stored_files f ON f.tenant_id = l.tenant_id AND f.id = l.picture_file_id
             WHERE l.tenant_id = ? AND l.url_hash IN ({$marks})");
        $stmt->execute([$tenantId, ...$hashes]);

        return array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'url_hash');
    }
}
