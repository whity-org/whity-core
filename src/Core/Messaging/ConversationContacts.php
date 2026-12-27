<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use PDO;
use Whity\Core\Identity\ProfileProvisioner;

/**
 * Who a customer is, whatever channel they write on (owner Q35.2, merge map
 * C5, WHIT-1121).
 *
 * Maps an address on a channel (an email address, a phone number, a web chat
 * visitor) to the conversation it belongs to, and to the contact it is when
 * known. Filing a message asks here first, so a WhatsApp reply and an email
 * reply from one customer land in one conversation.
 */
final class ConversationContacts
{
    /** How long after closing a conversation a new message still reopens it (owner Q11). */
    public const REOPEN_DAYS = 30;

    public function __construct(private readonly PDO $db)
    {
    }

    /** An address as it is matched: email lowercased, a phone number reduced to its digits and a leading +. */
    public static function key(string $channel, string $address): string
    {
        $address = trim($address);
        if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
            return mb_strtolower($address);
        }
        if (preg_match('/^\+?[\d\s().-]{6,}$/', $address) === 1) {
            return (str_starts_with($address, '+') ? '+' : '') . (string) preg_replace('/\D+/', '', $address);
        }

        return mb_strtolower(mb_substr($address, 0, 320));
    }

    /**
     * The conversation this customer's message continues: by the address on
     * this channel, then by the contact they are on any channel, then by the
     * signed-in customer on any channel. A closed conversation counts only
     * when it closed within {@see self::REOPEN_DAYS}. Null for a new one.
     */
    public function conversationFor(int $tenantId, string $channel, string $address, ?int $contactId, ?int $customerProfileId): ?int
    {
        $live = "c.kind = 'customer' AND (c.status <> 'closed' OR c.closed_at > :cutoff)";
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::REOPEN_DAYS * 86400);

        $byAddress = $this->db->prepare(
            "SELECT c.id FROM conversation_contacts x
               JOIN conversations c ON c.id = x.conversation_id AND c.tenant_id = x.tenant_id
              WHERE x.tenant_id = :tid AND x.channel = :channel AND x.address_key = :key AND {$live}"
        );
        $byAddress->execute([':tid' => $tenantId, ':channel' => $channel, ':key' => self::key($channel, $address), ':cutoff' => $cutoff]);
        $id = $this->firstOfTheirs($byAddress, $tenantId, $address, $contactId, $customerProfileId);
        if ($id !== null) {
            return $id;
        }

        if ($contactId !== null) {
            $byContact = $this->db->prepare(
                "SELECT c.id FROM conversation_contacts x
                   JOIN conversations c ON c.id = x.conversation_id AND c.tenant_id = x.tenant_id
                  WHERE x.tenant_id = :tid AND x.contact_id = :contact AND {$live}
                  ORDER BY c.last_message_at DESC, c.id DESC LIMIT 20"
            );
            $byContact->execute([':tid' => $tenantId, ':contact' => $contactId, ':cutoff' => $cutoff]);
            $id = $this->firstOfTheirs($byContact, $tenantId, $address, $contactId, $customerProfileId);
            if ($id !== null) {
                return $id;
            }

            // Addresses mapped before the contact was known (or before C5):
            // any of the contact's own addresses, on any channel.
            $keys = $this->contactKeys($tenantId, $contactId);
            if ($keys !== []) {
                $params = [':tid' => $tenantId, ':cutoff' => $cutoff];
                $in = [];
                foreach ($keys as $i => $key) {
                    $in[] = ':k' . $i;
                    $params[':k' . $i] = $key;
                }
                $byAddresses = $this->db->prepare(
                    "SELECT c.id FROM conversation_contacts x
                       JOIN conversations c ON c.id = x.conversation_id AND c.tenant_id = x.tenant_id
                      WHERE x.tenant_id = :tid AND x.address_key IN (" . implode(', ', $in) . ") AND {$live}
                      ORDER BY c.last_message_at DESC, c.id DESC LIMIT 20"
                );
                $byAddresses->execute($params);
                $id = $this->firstOfTheirs($byAddresses, $tenantId, $address, $contactId, $customerProfileId);
                if ($id !== null) {
                    return $id;
                }
            }
        }

        if ($customerProfileId !== null) {
            $byCustomer = $this->db->prepare(
                "SELECT c.id FROM conversations c
                  WHERE c.tenant_id = :tid AND c.customer_profile_id = :pid AND {$live}
                  ORDER BY c.last_message_at DESC, c.id DESC LIMIT 20"
            );
            $byCustomer->execute([':tid' => $tenantId, ':pid' => $customerProfileId, ':cutoff' => $cutoff]);
            $id = $this->firstOfTheirs($byCustomer, $tenantId, $address, $contactId, $customerProfileId);
            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }

    /** The first conversation a query found that is this person's ({@see self::isTheirs()}): an address remembered for somebody else's is not used. */
    private function firstOfTheirs(\PDOStatement $found, int $tenantId, string $address, ?int $contactId, ?int $customerProfileId): ?int
    {
        foreach ($found->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($this->isTheirs($tenantId, (int) $id, $address, $contactId, $customerProfileId)) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * The workspace contact with this email address or phone number, if any. A
     * number counts when a colleague entered the contact, or when the contact
     * has no email address: one typed into a public form proves nothing, and
     * would put the number's owner in somebody else's conversation (WHIT-2051;
     * the same rule as {@see \Whity\Core\Contacts\CustomerContacts}).
     */
    public function contactFor(int $tenantId, string $address): ?int
    {
        $key = self::key('', $address);
        if (str_contains($key, '@')) {
            $stmt = $this->db->prepare('SELECT id FROM contacts WHERE tenant_id = :tid AND LOWER(email) = :key ORDER BY id LIMIT 1');
            $stmt->execute([':tid' => $tenantId, ':key' => $key]);
        } else {
            $digits = ltrim($key, '+');
            if (strlen($digits) < 6) {
                return null;
            }
            // Phone numbers are stored as typed; compare their last digits so +962 79… and 079… meet.
            $stmt = $this->db->prepare("SELECT id, mobile, phone FROM contacts WHERE tenant_id = :tid AND (mobile <> '' OR phone <> '')
                AND (created_by_profile_id IS NOT NULL OR COALESCE(email, '') = '') ORDER BY id");
            $stmt->execute([':tid' => $tenantId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                foreach ([$row['mobile'], $row['phone']] as $number) {
                    if (self::samePhone($key, self::key('', (string) $number))) {
                        return (int) $row['id'];
                    }
                }
            }

            return null;
        }
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * The contact's addresses as they are matched: email, and each phone number
     * a colleague entered, in its stored form and as +digits.
     *
     * @return list<string>
     */
    private function contactKeys(int $tenantId, int $contactId): array
    {
        $stmt = $this->db->prepare('SELECT email, mobile, phone, created_by_profile_id FROM contacts WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [];
        }
        $keys = [];
        $entered = $row['created_by_profile_id'] !== null;
        foreach ([$row['email'], $entered ? $row['mobile'] : '', $entered ? $row['phone'] : ''] as $address) {
            $address = trim((string) $address);
            if ($address === '') {
                continue;
            }
            $keys[] = self::key('', $address);
            $digits = (string) preg_replace('/\D+/', '', $address);
            if (strlen($digits) >= 6) {
                $keys[] = '+' . ltrim($digits, '0');
                $keys[] = $digits;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Whether this sender is the person the conversation is with: its own
     * customer, or somebody writing from its address or from another of the
     * same contact's.
     */
    public function isTheirs(int $tenantId, int $conversationId, string $address, ?int $contactId, ?int $customerProfileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT c.customer_profile_id, c.contact_address,
                    (SELECT m.channel_address FROM messages m
                      WHERE m.tenant_id = c.tenant_id AND m.conversation_id = c.id AND m.channel_address <> ''
                      ORDER BY m.id LIMIT 1) AS began_with
               FROM conversations c WHERE c.tenant_id = :tid AND c.id = :id AND c.kind = 'customer'"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $conversationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        // Whom it began with says whose it is: before WHIT-2051 an answer from somebody
        // copied could move the conversation's address, its owner and what is remembered.
        $began = (string) ($row['began_with'] ?? $row['contact_address']);
        if (self::among($began, $this->keysOf($tenantId, $address, $contactId))) {
            return true;
        }
        if ($customerProfileId !== null && $row['customer_profile_id'] !== null && (int) $row['customer_profile_id'] === $customerProfileId) {
            return !str_contains($began, '@') || (new ProfileProvisioner($this->db))->provenOwner($began, $tenantId) === $customerProfileId;
        }
        if ($contactId === null) {
            return false;
        }
        // Their contact's address was changed since: it is still the contact it began with.
        $same = $this->db->prepare(
            'SELECT address_key FROM conversation_contacts WHERE tenant_id = :tid AND conversation_id = :id AND contact_id = :contact'
        );
        $same->execute([':tid' => $tenantId, ':id' => $conversationId, ':contact' => $contactId]);

        return self::among($began, array_values(array_map('strval', $same->fetchAll(PDO::FETCH_COLUMN))));
    }

    /**
     * Whether nobody but this sender ever took part in the conversation, so it
     * may become their account's. Answers filed as copied people's don't count.
     */
    public function isOnlyTheirs(int $tenantId, int $conversationId, string $address, ?int $contactId): bool
    {
        $theirs = $this->keysOf($tenantId, $address, $contactId);
        $stmt = $this->db->prepare(
            "SELECT contact_address FROM conversations WHERE tenant_id = :tid AND id = :id AND kind = 'customer' AND contact_address <> ''
             UNION SELECT m.channel_address FROM messages m
               JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'customer'
              WHERE m.tenant_id = :tid2 AND m.conversation_id = :id2 AND m.channel_address <> '' AND COALESCE(m.source, '') <> :copied"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $conversationId, ':tid2' => $tenantId, ':id2' => $conversationId, ':copied' => MessageRepository::SOURCE_COPIED]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $other) {
            if (!self::among((string) $other, $theirs)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether two numbers, as {@see self::key()} gives them, are one phone. Two
     * whole international ones are compared whole: another country's may end
     * the same. Otherwise their last digits decide, so +962 79… and 079… meet.
     */
    private static function samePhone(string $a, string $b): bool
    {
        if (preg_match('/^\+?\d{6,}$/', $a) !== 1 || preg_match('/^\+?\d{6,}$/', $b) !== 1) {
            return false;
        }

        return $a[0] === '+' && $b[0] === '+' ? $a === $b : substr(ltrim($a, '+'), -9) === substr(ltrim($b, '+'), -9);
    }

    /** @param list<string> $keys */
    private static function among(string $address, array $keys): bool
    {
        $key = self::key('', $address);
        foreach ($keys as $one) {
            if ($one === $key || self::samePhone($one, $key)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the sender's address and their contact's others, as they are matched */
    private function keysOf(int $tenantId, string $address, ?int $contactId): array
    {
        return [self::key('', $address), ...($contactId === null ? [] : $this->contactKeys($tenantId, $contactId))];
    }

    /** Remember that this address on this channel belongs to this conversation (and contact). */
    public function remember(int $tenantId, string $channel, string $address, int $conversationId, ?int $contactId): void
    {
        $key = self::key($channel, $address);
        if ($key === '') {
            return;
        }
        $update = $this->db->prepare(
            'UPDATE conversation_contacts SET conversation_id = :cid, contact_id = COALESCE(:contact, contact_id), updated_at = NOW()
              WHERE tenant_id = :tid AND channel = :channel AND address_key = :key'
        );
        $update->bindValue(':cid', $conversationId, PDO::PARAM_INT);
        $update->bindValue(':contact', $contactId, $contactId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $update->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $update->bindValue(':channel', $channel);
        $update->bindValue(':key', $key);
        $update->execute();
        if ($update->rowCount() > 0) {
            return;
        }
        $insert = $this->db->prepare(
            'INSERT INTO conversation_contacts (tenant_id, channel, address_key, conversation_id, contact_id)
             VALUES (:tid, :channel, :key, :cid, :contact)'
        );
        $insert->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $insert->bindValue(':channel', $channel);
        $insert->bindValue(':key', $key);
        $insert->bindValue(':cid', $conversationId, PDO::PARAM_INT);
        $insert->bindValue(':contact', $contactId, $contactId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $insert->execute();
    }

    /**
     * The addresses this conversation has, by channel, most recently used
     * first: what "Send by …" offers (UC.3).
     *
     * @return array<string, string> channel => address
     */
    public function addresses(int $tenantId, int $conversationId): array
    {
        $stmt = $this->db->prepare(
            "SELECT channel, channel_address FROM messages
              WHERE tenant_id = :tid AND conversation_id = :cid AND kind = 'inbound' AND channel IS NOT NULL AND channel_address IS NOT NULL
                AND COALESCE(source, '') <> :copied
              ORDER BY id DESC"
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $conversationId, ':copied' => MessageRepository::SOURCE_COPIED]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['channel']] ??= (string) $row['channel_address'];
        }

        return $out;
    }
}
