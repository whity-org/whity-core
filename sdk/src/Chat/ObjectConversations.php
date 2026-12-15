<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * A conversation about one of the workspace's things, with people from
 * outside it (design 45 §9.1, MK10, WHIT-1594): the customer, the vendor and
 * the courier of an order talk in one place.
 *
 * A host service, resolved from the container:
 *
 *     $talk = \Whity\app(\Whity\Sdk\Chat\ObjectConversations::class);
 *     $id = $talk?->open('acme_orders:order', '42', 'Order 42', [$staffId]);
 *     $talk?->addGuest($id, $customerProfileId, ObjectConversations::CUSTOMER);
 *     $talk?->addGuest($id, $courierProfileId, ObjectConversations::MOVER, $courierWorkspaceId);
 *     // the order was delivered:
 *     $talk?->close($id);
 *
 * THE WORKSPACE that owns the conversation is the one the call runs in, never
 * an argument. Its staff are the conversation's members and see it in Chat as
 * a chat linked to the record. Everyone else is a **guest**: they see this one
 * conversation, from when they joined, in their own list
 * (`/api/me/conversations`) whatever workspace they are signed in to, with
 * names, workspaces and roles but never an email or a phone number.
 *
 * THE THING is a resource type and an id: your plugin's own type, namespaced
 * as the host registered it (`acme_orders:order`), or a core one (`booking`).
 * There is one conversation per thing; opening it again answers the same id
 * and adds the staff given who are not in it yet.
 *
 * Closing it (the order was delivered or cancelled) lets guests read it for
 * 30 days and write nothing more; staff keep it as before.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeObjectConversations}. Absent (null
 * from the container) on a host older than this SDK minor.
 */
interface ObjectConversations
{
    /** The person ordered or booked: they take part for themselves. */
    public const CUSTOMER = 'customer';
    /** Staff of another workspace that sells, on the same platform. */
    public const VENDOR = 'vendor';
    /** Staff of the workspace that delivers or visits: a courier. */
    public const MOVER = 'mover';
    /** Staff of the platform the order was placed on. */
    public const PLATFORM = 'platform';

    public const ROLES = [self::CUSTOMER, self::VENDOR, self::MOVER, self::PLATFORM];

    /**
     * The conversation on a thing, started if new.
     *
     * @param string    $type  a registered resource type: `acme_orders:order`, or a core one
     * @param string    $id    the thing's id: letters, digits, `_`, `.` and `-`, up to 40
     * @param string    $label what the conversation is called, up to 120 characters
     * @param list<int> $staff profile ids of this workspace's own people to put in it
     * @return int the conversation's id
     * @throws ConversationRefused `no_workspace`, `invalid` or `not_staff`
     */
    public function open(string $type, string $id, string $label, array $staff = []): int;

    /**
     * Someone from outside the workspace takes part. Adding someone already in
     * it changes nothing.
     *
     * @param string   $role         one of {@see self::ROLES}
     * @param int|null $fromTenantId the workspace they work for, where they must be
     *                               active staff; null for a customer, required otherwise
     * @throws ConversationRefused `no_workspace`, `not_found`, `invalid`, `not_staff` or `closed`
     */
    public function addGuest(int $conversationId, int $profileId, string $role, ?int $fromTenantId = null): void;

    /**
     * A guest no longer takes part, and no longer sees the conversation.
     *
     * @throws ConversationRefused `no_workspace` or `not_found`
     */
    public function removeGuest(int $conversationId, int $profileId): void;

    /**
     * The thing closed. Guests read for 30 days and write no more. Closing
     * again changes nothing.
     *
     * @throws ConversationRefused `no_workspace` or `not_found`
     */
    public function close(int $conversationId): void;

    /**
     * The conversation on a thing, if it has one.
     *
     * @throws ConversationRefused only `no_workspace`
     */
    public function find(string $type, string $id): ?int;
}
