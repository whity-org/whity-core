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

    /**
     * The form's optional choices, each with its English and Arabic words.
     */
    private const TEAM = [
        '1' => ['Just them', 'شخص واحد'],
        '2-10' => ['2 to 10 people', 'من 2 إلى 10'],
        '11-50' => ['11 to 50 people', 'من 11 إلى 50'],
        '51-200' => ['51 to 200 people', 'من 51 إلى 200'],
        '201+' => ['More than 200 people', 'أكثر من 200'],
    ];
    private const HEARD = [
        'ai' => ['An AI assistant', 'مساعد ذكاء اصطناعي'],
        'search' => ['A search engine', 'محرك بحث'],
        'social' => ['Social media', 'وسائل التواصل'],
        'person' => ['Somebody told them', 'أخبره شخص'],
        'event' => ['An event', 'فعالية'],
        'other' => ['Something else', 'شيء آخر'],
    ];
    private const DEVICE = [
        'phone' => ['Phone', 'هاتف'],
        'computer' => ['Computer', 'حاسوب'],
    ];
    /** What {@see extras()} keeps, and nothing else about the visitor. */
    private const EXTRAS = ['business', 'team', 'uses', 'heard', 'heard_from', 'came_from', 'page', 'country', 'device'];
    private const MAX_EXTRA = 200;
    private const CAME_FROM = '/^[a-z0-9-]{1,40}$/D';
    private const PAGE = '#^/[a-z0-9/_-]{0,80}$#D';

    private function __construct()
    {
    }

    /**
     * Who the person is and what brought them (WHIT-2166): the optional answers,
     * the source label, the page before the form, and the country the proxy
     * names. All of it is optional and typed by anyone, so a value that doesn't
     * fit is dropped and never stops a message. No address, no browser text.
     *
     * @param array<string, mixed> $body
     * @return array<string, string>
     */
    public static function extras(array $body, ?string $country): array
    {
        $line = static function (string $key) use ($body): string {
            $value = $body[$key] ?? null;

            // One line each: a line break could pretend to be another field.
            return is_string($value) && mb_check_encoding($value, 'UTF-8')
                ? mb_substr(trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $value)), 0, self::MAX_EXTRA)
                : '';
        };
        $raw = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';
        $country = strtoupper((string) $country);

        return array_filter([
            'business' => $line('business'),
            'team' => isset(self::TEAM[$raw('team')]) ? $raw('team') : '',
            'uses' => $line('uses'),
            'heard' => isset(self::HEARD[$raw('heard')]) ? $raw('heard') : '',
            'heard_from' => $line('heard_from'),
            'came_from' => preg_match(self::CAME_FROM, $raw('came_from')) === 1 ? $raw('came_from') : '',
            'page' => preg_match(self::PAGE, $raw('page')) === 1 ? $raw('page') : '',
            // XX and T1 are the proxy's words for "unknown" and "Tor".
            'country' => preg_match('/^[A-Z]{2}$/D', $country) === 1 && $country !== 'XX' ? $country : '',
            'device' => isset(self::DEVICE[$raw('device')]) ? $raw('device') : '',
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * Those extras as labelled lines, for the chat message and the alert email.
     *
     * @param array<string, mixed> $fields
     * @return list<array{0: string, 1: string}>
     */
    public static function extraRows(array $fields, bool $ar): array
    {
        $at = $ar ? 1 : 0;
        $text = static fn (string $key): string => is_string($fields[$key] ?? null) ? $fields[$key] : '';
        $heard = self::HEARD[$text('heard')][$at] ?? '';
        $country = $text('country');
        if ($country !== '' && class_exists(\Locale::class)) {
            $country = \Locale::getDisplayRegion('-' . $country, $ar ? 'ar' : 'en') ?: $country;
        }

        return array_values(array_filter([
            [$ar ? 'العمل' : 'Business', $text('business')],
            [$ar ? 'حجم الفريق' : 'Team', self::TEAM[$text('team')][$at] ?? ''],
            [$ar ? 'يستعمل اليوم' : 'Uses today', $text('uses')],
            [$ar ? 'كيف وجدنا' : 'Found us through', implode(': ', array_filter([$heard, $text('heard_from')], static fn (string $v): bool => $v !== ''))],
            [$ar ? 'جاء من' : 'Came from', $text('came_from')],
            [$ar ? 'الصفحة السابقة' : 'Page before the form', $text('page')],
            [$ar ? 'البلد' : 'Country', $country],
            [$ar ? 'الجهاز' : 'Device', self::DEVICE[$text('device')][$at] ?? ''],
        ], static fn (array $row): bool => $row[1] !== ''));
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
     * @return array{topic: string, name: string, company: string, contact: string, message: string, language: string, extras: array<string, string>}|null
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
            'language' => $text('language') === 'ar' ? 'ar' : 'en',
            'extras' => array_filter(array_combine(self::EXTRAS, array_map($text, self::EXTRAS)), static fn (string $v): bool => $v !== ''),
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
