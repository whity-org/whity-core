<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Conversations on anything, across workspaces (design 45 §9.1, MK10,
 * WHIT-1594): a customer, a vendor and a courier talk about an order.
 *
 * The conversation is a team chat of the workspace that owns the thing (the
 * order's vendor), linked to it as a record (`link_type = 'record'`,
 * `link_id = '<resource type>:<id>'`, so `acme_orders:order:42`). The owner's
 * staff stay `chat_members`, so team chat works for them as it does today.
 * Everyone from outside is a row here, a **guest** who sees that one
 * conversation and nothing else of the workspace.
 *
 * - `tenant_id` is the workspace that **owns** the conversation, as on every
 *   chat table, so the tenant predicate and its guard apply unchanged. (The
 *   spec's "whose staff they are" is `from_tenant_id`.)
 * - `from_tenant_id`: the workspace the guest works for (a vendor on the same
 *   platform, the courier company), or null for a customer.
 * - `role`: customer, vendor, mover or platform.
 * - `reads_after_message_id`: a guest reads from when they joined, never what
 *   staff wrote before it.
 * - `left_at`: a guest who was taken off keeps the row, so history keeps
 *   names, and loses the conversation.
 *
 * `chats.closed_at`: the thing the conversation is about closed (the order was
 * delivered or cancelled). Guests can still read it for 30 days and then lose
 * it; nobody writes to it as a guest after it closed. Staff are not affected.
 */
final class CreateChatParticipants
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS chat_participants (
                id                     BIGSERIAL    PRIMARY KEY,
                tenant_id              INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                conversation_id        BIGINT       NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                profile_id             INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                from_tenant_id         INTEGER      REFERENCES tenants(id) ON DELETE CASCADE,
                role                   VARCHAR(16)  NOT NULL,
                added_by               VARCHAR(140) NOT NULL DEFAULT '',
                -- @reference-lint-ignore: a position in the chat's message ids (read from after it), not a message; 0 means from the start
                reads_after_message_id BIGINT       NOT NULL DEFAULT 0,
                -- @reference-lint-ignore: a read mark, a position in the chat's message ids, not a message; it stays valid when that message is gone
                last_read_message_id   BIGINT       NOT NULL DEFAULT 0,
                joined_at              TIMESTAMP    NOT NULL DEFAULT NOW(),
                left_at                TIMESTAMP,
                CONSTRAINT chat_participants_role_check CHECK (role IN ('customer', 'vendor', 'mover', 'platform')),
                CONSTRAINT chat_participants_from_check CHECK ((role = 'customer' AND from_tenant_id IS NULL) OR (role <> 'customer' AND from_tenant_id IS NOT NULL))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chat_participants_person_unique ON chat_participants (conversation_id, profile_id) WHERE left_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS chat_participants_profile_idx ON chat_participants (profile_id, left_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS chat_participants_chat_idx ON chat_participants (tenant_id, conversation_id)');

        $db->exec('ALTER TABLE chats ADD COLUMN IF NOT EXISTS closed_at TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE chats DROP COLUMN IF EXISTS closed_at');
        $db->exec('DROP TABLE IF EXISTS chat_participants');
    }
}
