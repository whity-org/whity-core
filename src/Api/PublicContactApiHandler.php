<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Messaging\MessagingException;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\WebChat\WebChatChannel;
use Whity\Core\Messaging\WebsiteRequestEmails;
use Whity\Core\Messaging\WebsiteRequests;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldCheck;
use Whity\Http\Validation\FieldValidator;
use Whity\Http\Middleware\RequestBodyValidator;
use Whity\Http\WebsiteCors;
use Whity\Sdk\Messaging\InboundMessage;

/**
 * `POST /api/public/contact`: the contact form on whity.dev (section 29,
 * "Contact form contract (v1)").
 *
 * WHERE IT GOES. Into the Messages inbox of the workspace the operator names in
 * `website.contact_workspace`, through {@see MessagingService::ingest()}, so the
 * team answers it like any other message. Nothing is set up: the form answers
 * 503 and the page offers hello@whity.dev instead.
 *
 * NOTHING ABOUT THE SENDER IS TRUSTED. Anyone can type anyone's address, so the
 * message is filed as a website message, never on the email channel: it is not
 * linked to a customer with that address, it never joins that customer's email
 * thread, and an answer in the inbox is refused, with the address the visitor
 * gave beside it, marked as not checked ({@see WebsiteRequests}).
 *
 * WHO HEARS. Once it is filed, two emails are queued (WHIT-2115): the request to
 * the operator's `website.contact_email`, and, when `website.contact_confirm` is
 * on, a fixed confirmation to the visitor: at most one a day to one address and
 * {@see self::CONFIRMS_PER_HOUR} an hour in all, so the form can't be used to
 * fill somebody's mailbox. {@see WebsiteRequestEmails} sends and retries them.
 *
 * ABUSE. Counted per address before anything is read: 5 an hour, IPv6 counted
 * per /64 (one connection holds a whole /64), and one shared bucket of 30 an
 * hour for requests whose address the proxy did not pass on
 * (TRUSTED_PROXY_HOPS), so a missing address never turns the limit off. Then
 * 200 filed messages an hour for the whole form, charged only for messages
 * that are actually filed, so junk cannot use up everyone's allowance. A hidden
 * `website` field people never fill drops the message quietly with the same
 * answer as a real one; and length caps.
 *
 * WHO AND WHY. The form may add who the person is, what they use today and what
 * brought them: `came_from` is a source label such as `post-05` (WHIT-1901) or
 * `ai-chatgpt`, and the country is the proxy's `CF-IPCountry` (WHIT-2166). All
 * optional and unchecked: {@see WebsiteRequests::extras()} keeps what fits and
 * drops the rest, so none of it ever stops a message.
 *
 * SENT AGAIN. `request_id` is a random id the page makes for one press of Send
 * (WHIT-2072). The page may then send the same request again when no answer
 * came, and it is stored once: a repeat answers 201 like the first. A repeat gives
 * its place in the limits back {@see self::FREE_REPEATS} times a day, so one id
 * can't be sent without end. A request that could not be stored gives it back too.
 *
 * WHAT COMES BACK. 201 with no copy of the message (the contract says never
 * send it back), or, for the scripts-off form, a redirect to the contact page
 * with `?sent=1` (or `?sent=0` when it could not be saved).
 */
final class PublicContactApiHandler
{
    public const TOPICS = ['question', 'demo', 'partners', 'other'];
    private const TOPIC_LABEL = [
        'question' => 'A question',
        'demo' => 'A call',
        'partners' => 'Partnering',
        'other' => 'Something else',
    ];

    public const CONFIRMS_PER_HOUR = 60;
    public const FREE_REPEATS = 10;
    private const MAX_NAME = 120;
    private const MAX_COMPANY = 200;
    private const MAX_CONTACT = 200;
    private const MAX_MESSAGE = 5000;
    private const REQUEST_ID = '/^[A-Za-z0-9-]{16,64}$/D';

    public function __construct(
        private readonly MessagingService $messaging,
        private readonly TenantHostRepository $tenants,
        private readonly GlobalSettingsRepository $settings,
        private readonly SharedStoreInterface $store,
        /** @var \Closure(string, array<string, mixed>, array<string, mixed>): ?int */
        private readonly \Closure $enqueue,
    ) {
    }

    /** @param array<string, string> $params */
    public function send(Request $request, array $params = []): Response
    {
        $form = RequestBodyValidator::isWebsiteContactForm($request);
        $body = JsonBody::parsed($request);
        $lang = ($body['lang'] ?? '') === 'ar' ? 'ar' : 'en';

        $requestId = $body['request_id'] ?? null;
        $externalId = is_string($requestId) && preg_match(self::REQUEST_ID, $requestId) === 1 ? 'website-form:' . $requestId : null;

        $address = ClientIp::limitKey($request);
        $limited = $address === null
            ? $this->limit('contact:ip:', 'unknown', RateLimits::publicContactPerUnknownAddress())
            : $this->limit('contact:ip:', $address, RateLimits::publicContactPerAddress());
        if ($limited !== null) {
            if ($this->alreadyFiled($externalId)) {
                return $form ? $this->back($lang, true) : self::saved();
            }

            return $form ? $this->back($lang, false) : $limited;
        }

        // The trap: answer exactly like a saved message and write nothing.
        if (trim((string) ($body['website'] ?? '')) !== '') {
            return $form ? $this->back($lang, true) : self::saved();
        }

        if (is_string($body['contact'] ?? null)) {
            $body['contact'] = self::westernDigits($body['contact']);
        }
        $checked = self::check($body);
        if (!$checked->ok()) {
            return $form
                ? $this->back($lang, false)
                : $checked->refusal('Please check the form.');
        }
        $fields = self::fields($body, $checked);
        $extras = WebsiteRequests::extras($body, $request->getHeader('CF-IPCountry'));

        $tenantId = $this->inbox();
        if ($tenantId === null) {
            $this->giveBack('contact:ip:', $address ?? 'unknown');

            return $form
                ? $this->back($lang, false)
                : Response::error('Messages can\'t be received here right now.', 503);
        }
        if (($limited = $this->limit('contact:all:', 'form', RateLimits::publicContactPerForm())) !== null) {
            return $form ? $this->back($lang, false) : $limited;
        }

        $text = implode("\n", array_filter([
            'From the website contact form (' . self::TOPIC_LABEL[$fields['topic']] . ')',
            'Name: ' . $fields['name'],
            $fields['company'] !== '' ? 'Company: ' . $fields['company'] : null,
            'Reply to (as typed, not checked): ' . $fields['contact'],
            'Language: ' . ($lang === 'ar' ? 'Arabic' : 'English'),
            ...array_map(static fn (array $row): string => $row[0] . ': ' . $row[1], WebsiteRequests::extraRows($extras, false)),
        ])) . "\n\n" . $fields['message'];

        try {
            $saved = $this->messaging->ingest(
                $tenantId,
                WebChatChannel::KEY,
                new InboundMessage(
                    from: WebsiteRequests::address($fields['contact']),
                    fromName: $fields['name'],
                    body: $text,
                    subject: 'Website: ' . self::TOPIC_LABEL[$fields['topic']],
                    externalId: $externalId,
                ),
                meta: [WebsiteRequests::META => $fields + $extras + ['language' => $lang]],
            );
        } catch (MessagingException $e) {
            error_log('[PublicContact] not filed: ' . $e->getMessage());
            $saved = null;
        } catch (\Throwable $e) {
            error_log('[PublicContact] failed: ' . $e->getMessage());
            $saved = null;
        }
        if ($saved === null) {
            $repeat = $this->alreadyFiled($externalId);
            if (!$repeat || $this->store->increment('contact:repeat:' . hash('sha256', (string) $externalId), 86400) <= self::FREE_REPEATS) {
                $this->giveBack('contact:ip:', $address ?? 'unknown');
                $this->giveBack('contact:all:', 'form');
            }
            if ($repeat) {
                return $form ? $this->back($lang, true) : self::saved();
            }

            return $form
                ? $this->back($lang, false)
                : Response::error('The message could not be saved. Please try again.', 500);
        }
        $this->tell($tenantId, (int) ($saved['id'] ?? 0), $fields['contact']);

        return $form ? $this->back($lang, true) : self::saved();
    }

    /** Queues the emails about a filed request. The request is saved whatever happens here. */
    private function tell(int $tenantId, int $messageId, string $contact): void
    {
        $kinds = [];
        if (trim((string) ($this->settings->get(SettingsRegistry::WEBSITE_CONTACT_EMAIL) ?? '')) !== '') {
            $kinds[] = WebsiteRequestEmails::ALERT;
        }
        if ($this->settings->get(SettingsRegistry::WEBSITE_CONTACT_CONFIRM) === 'true' && WebsiteRequests::isEmail($contact)
            && $this->store->increment('contact:confirm:' . hash('sha256', strtolower($contact)), 86400) === 1
            && $this->store->increment('contact:confirm-all', 3600) <= self::CONFIRMS_PER_HOUR) {
            $kinds[] = WebsiteRequestEmails::CONFIRM;
        }
        foreach ($kinds as $kind) {
            try {
                ($this->enqueue)(
                    WebsiteRequestEmails::JOB,
                    ['tenant_id' => $tenantId, 'message_id' => $messageId, 'kind' => $kind, 'attempt' => 1],
                    ['tenant_id' => $tenantId, 'idempotency_key' => WebsiteRequestEmails::key($kind, $messageId, 1)],
                );
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[PublicContact] an email about a request could not be queued', $e);
            }
        }
    }

    /** A phone number typed with Arabic or Persian digits is the same number. */
    private static function westernDigits(string $contact): string
    {
        return strtr($contact, array_combine(
            mb_str_split('٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹'),
            [...range('0', '9'), ...range('0', '9')],
        ));
    }

    /**
     * The form's fields through the shared validator (#2174). `details.fields`
     * keeps the English sentences the website has always shown; the Arabic and
     * the codes come alongside.
     *
     * @param array<string, mixed> $body
     */
    private static function check(array $body): FieldCheck
    {
        return FieldValidator::check($body, [
            'name' => Field::text()->required()->max(self::MAX_NAME)
                ->say('required', 'Please write your name.', 'يرجى كتابة اسمك.')
                ->say('too_long', 'Your name is too long.', 'اسمك طويل جدًا.'),
            'company' => Field::text()->max(self::MAX_COMPANY)
                ->say('too_long', 'The company name is too long.', 'اسم الشركة طويل جدًا.'),
            'contact' => Field::emailOrPhone('/^\+?[0-9 ()\-]{6,24}$/')->required()->max(self::MAX_CONTACT)
                ->say('required', 'Please write an email address or a phone number.', 'يرجى كتابة عنوان بريد إلكتروني أو رقم هاتف.'),
            'message' => Field::text()->required()->max(self::MAX_MESSAGE)
                ->say('required', 'Please write your message.', 'يرجى كتابة رسالتك.')
                ->say(
                    'too_long',
                    'Your message is too long. Please keep it under ' . self::MAX_MESSAGE . ' characters.',
                    'رسالتك طويلة جدًا. يرجى إبقاءها أقل من ' . self::MAX_MESSAGE . ' حرف.'
                ),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{topic: string, name: string, company: string, contact: string, message: string}
     */
    private static function fields(array $body, FieldCheck $checked): array
    {
        return [
            'topic' => is_string($body['topic'] ?? null) && in_array($body['topic'], self::TOPICS, true) ? $body['topic'] : 'other',
            'name' => $checked->value('name'),
            'company' => $checked->value('company'),
            'contact' => $checked->value('contact'),
            'message' => $checked->value('message'),
        ];
    }

    /** The operator's inbox workspace, or null when none is named or it is gone. */
    private function inbox(): ?int
    {
        $slug = trim((string) ($this->settings->get(SettingsRegistry::WEBSITE_CONTACT_WORKSPACE) ?? ''));
        if ($slug === '') {
            return null;
        }
        try {
            return $this->tenants->findIdBySlug($slug);
        } catch (\Throwable $e) {
            error_log('[PublicContact] inbox lookup failed: ' . $e->getMessage());

            return null;
        }
    }

    /** Whether this press of Send is in the inbox already. */
    private function alreadyFiled(?string $externalId): bool
    {
        $tenantId = $externalId !== null ? $this->inbox() : null;
        if ($externalId === null || $tenantId === null) {
            return false;
        }
        try {
            return $this->messaging->messages()->hasExternalIdInTenant($tenantId, $externalId);
        } catch (\Throwable) {
            return false;
        }
    }

    private function giveBack(string $prefix, string $subject): void
    {
        $this->store->decrement($prefix . hash('sha256', $subject));
    }

    private static function saved(): Response
    {
        return Response::json(['data' => ['received' => true]], 201);
    }

    /** Back to the contact page, for the form posted with scripts off. */
    private function back(string $lang, bool $sent): Response
    {
        $page = WebsiteCors::siteOrigin() . ($lang === 'ar' ? '/ar' : '') . '/contact.html?sent=' . ($sent ? '1' : '0');

        return new Response(303, '', ['Location' => $page]);
    }

    private function limit(string $prefix, string $subject, RateLimitRule $rule): ?Response
    {
        $key = $prefix . hash('sha256', $subject);
        $limited = $rule->hit($this->store, $key);
        if ($limited !== null) {
            // A refused message gives its place back.
            $this->store->decrement($key);
        }

        return $limited;
    }
}
