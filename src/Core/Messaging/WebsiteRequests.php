<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use Whity\Http\Validation\Field;

/**
 * A request from the website's contact form, as the Messages inbox keeps it
 * (WHIT-960, WHIT-2115).
 *
 * Its conversation has no address an answer can go to: the form's `contact` is
 * what somebody typed, and anyone can type anyone's. So the conversation's
 * address is `website:` and a hash, an answer written in the inbox is refused
 * instead of quietly going nowhere, and the screen shows the typed address for
 * a person to write to.
 */
final class WebsiteRequests
{
    public const ADDRESS_PREFIX = 'website:';
    /** Where {@see MessageRepository::insert()}'s chat_meta keeps the form's fields. */
    public const META = 'website_request';

    private function __construct()
    {
    }

    public static function address(string $contact): string
    {
        return self::ADDRESS_PREFIX . substr(hash('sha256', strtolower($contact)), 0, 24);
    }

    public static function is(string $address): bool
    {
        return str_starts_with($address, self::ADDRESS_PREFIX);
    }

    /**
     * What the form said, from a message row; null for any other message, and
     * for a request filed before the fields were kept.
     *
     * @param array<string, mixed> $row
     * @return array{topic: string, name: string, company: string, contact: string, message: string, came_from: string, language: string}|null
     */
    public static function of(array $row): ?array
    {
        $meta = $row['chat_meta'] ?? null;
        $meta = is_string($meta) ? json_decode($meta, true) : $meta;
        $fields = is_array($meta) ? ($meta[self::META] ?? null) : null;
        if (!is_array($fields)) {
            return null;
        }
        $text = static fn (string $key): string => is_string($fields[$key] ?? null) ? $fields[$key] : '';

        return [
            'topic' => $text('topic'),
            'name' => $text('name'),
            'company' => $text('company'),
            'contact' => $text('contact'),
            'message' => $text('message'),
            'came_from' => $text('came_from'),
            'language' => $text('language') === 'ar' ? 'ar' : 'en',
        ];
    }

    /**
     * What the inbox shows above the note box, or null when an answer does
     * reach the person.
     *
     * @param array<string, mixed>        $conversation
     * @param list<array<string, mixed>>  $messages oldest first
     * @return array{contact: ?string, is_email: bool, language: ?string}|null
     */
    public static function forInbox(array $conversation, array $messages): ?array
    {
        if (!self::is((string) $conversation['contact_address'])) {
            return null;
        }
        foreach (array_reverse($messages) as $row) {
            $request = self::of($row);
            if ($request !== null && $request['contact'] !== '') {
                return [
                    'contact' => $request['contact'],
                    'is_email' => self::isEmail($request['contact']),
                    'language' => $request['language'],
                ];
            }
        }

        return ['contact' => null, 'is_email' => false, 'language' => null];
    }

    public static function isEmail(string $contact): bool
    {
        return Field::isEmail($contact);
    }
}
