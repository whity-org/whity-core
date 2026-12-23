<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Chat\ChatListFileQuestion;

/**
 * Asks the plugins behind some lists whether to ask first about a file (SDK
 * 1.250, WHIT-1794). Nothing a plugin does here can stop the file.
 */
final class ChatListFileQuestions
{
    public function __construct(private readonly PDO $db, private readonly ChatListRegistry $registry)
    {
    }

    /**
     * The first question there is.
     *
     * @param list<int> $listIds
     * @return array{en: string, ar: string}|null
     */
    public function about(int $tenantId, array $listIds, string $bytes): ?array
    {
        if ($listIds === []) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT list_type, list_key FROM chat_lists WHERE tenant_id = ? AND gone_at IS NULL AND id IN ('
            . implode(', ', array_fill(0, count($listIds), '?')) . ') ORDER BY id'
        );
        $stmt->execute([$tenantId, ...$listIds]);
        $sha256 = null;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $source = $this->registry->source((string) $row['list_type'], $tenantId);
            if (!$source instanceof ChatListFileQuestion) {
                continue;
            }
            $sha256 ??= hash('sha256', $bytes);
            try {
                $asked = $source->askBeforeAttaching((string) $row['list_key'], $sha256);
                if ($asked !== null) {
                    return self::checked($asked);
                }
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[private chats] ' . $row['list_type'] . ' could not be asked about a file', $e);
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $asked as a plugin really answered it
     * @return array{en: string, ar: string}
     */
    private static function checked(array $asked): array
    {
        $out = [];
        foreach (['en', 'ar'] as $language) {
            $text = $asked[$language] ?? null;
            if (!is_string($text) || trim($text) === '' || preg_match('/^[^\p{Cc}]{1,300}$/Du', trim($text)) !== 1) {
                throw new \UnexpectedValueException('a question needs English and Arabic words of 1 to 300 characters');
            }
            $out[$language] = trim($text);
        }

        return $out;
    }
}
