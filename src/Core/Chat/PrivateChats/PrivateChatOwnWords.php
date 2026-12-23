<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;

/**
 * What one person wrote in the private chats of a workspace, for the file they
 * can keep of their own data (WHIT-1747, design section 51 §10). Nothing
 * anybody else wrote, and not who it was written to.
 */
final class PrivateChatOwnWords
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<array{group: string|null, written_at: string, text: string, files: list<string>}> `group` is null one to one */
    public function of(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            "SELECT m.id, m.body_text, m.created_at, l.name_en
               FROM messages m
               JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'private'
               JOIN private_chats g ON g.conversation_id = c.id AND g.tenant_id = c.tenant_id
               LEFT JOIN chat_lists l ON l.id = g.chat_list_id AND l.tenant_id = g.tenant_id
              WHERE m.tenant_id = :tid AND m.author_profile_id = :pid AND m.source = :source AND m.deleted_at IS NULL
              ORDER BY m.id"
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId, ':source' => PrivateChatLines::WRITTEN]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $files = $this->db->prepare(
            "SELECT a.message_id, f.filename FROM chat_attachments a
               JOIN stored_files f ON f.id = a.stored_file_id AND f.tenant_id = a.tenant_id
               JOIN messages m ON m.id = a.message_id AND m.tenant_id = a.tenant_id
               JOIN conversations c ON c.id = a.conversation_id AND c.tenant_id = a.tenant_id AND c.kind = 'private'
              WHERE a.tenant_id = :tid AND m.author_profile_id = :pid ORDER BY a.id"
        );
        $files->execute([':tid' => $tenantId, ':pid' => $profileId]);
        $names = [];
        foreach ($files->fetchAll(PDO::FETCH_ASSOC) as $file) {
            $names[(int) $file['message_id']][] = (string) $file['filename'];
        }

        return array_values(array_map(static fn (array $row): array => [
            'group' => $row['name_en'] === null ? null : (string) $row['name_en'],
            'written_at' => PrivateChatLines::iso((string) $row['created_at']),
            'text' => (string) $row['body_text'],
            'files' => $names[(int) $row['id']] ?? [],
        ], $rows));
    }
}
