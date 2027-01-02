<?php

declare(strict_types=1);

namespace Whity\Api;

use DateTimeImmutable;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\BookingVisitor;
use Whity\Core\Calendar\CalendarFeed;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\Deposits;
use Whity\Core\Calendar\Ics;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\ManageLinks;
use Whity\Core\Calendar\ServiceChoices;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;

/**
 * The public booking page, the customer's manage link and the staff ICS feed
 * (WHIT-942, ADR 0017 section 6). Unauthenticated.
 *
 *   GET  /api/v1/public/booking/{workspace}                 services, staff, settings
 *   GET  /api/v1/public/booking/{workspace}/slots           free times
 *   GET  /api/v1/public/booking/{workspace}/me              the visitor's own name and email
 *   POST /api/v1/public/booking/{workspace}/bookings        book
 *   GET  /api/v1/public/bookings/{token}                    the customer's booking
 *   GET  /api/v1/public/bookings/{token}/slots              free times to move to
 *   POST /api/v1/public/bookings/{token}/move               move it
 *   POST /api/v1/public/bookings/{token}/cancel             cancel it
 *   GET  /api/v1/public/bookings/{token}/ics                the booking as .ics
 *   GET  /api/v1/public/calendar/feeds/{token}.ics          a person's feed
 *
 * WHICH WORKSPACE
 * Only from the path: the workspace slug (checked against the Host, as the
 * customer sign-up is), or a token that names its own booking or person. An
 * unknown workspace, one whose booking page is off, and a Host naming another
 * workspace all get the same 404.
 *
 * ABUSE
 * Per-IP limits are counted before anything is looked up. Then: a per-
 * workspace daily ceiling, a hidden field people never fill, a minimum time
 * on the page, at most three open future bookings for one email in a
 * workspace, and the instance's bot check when one is set up. Over a limit
 * is 429 with Retry-After.
 */
final class PublicBookingApiHandler
{
    /** Open future bookings one email address, or one phone number, may hold here. */
    private const OPEN_PER_CUSTOMER_MAX = 3;
    private const MIN_FILL_MS = 3000;
    /** AP.17: how long a key the page sent for one press of Book is remembered. */
    private const IDEMPOTENCY_SECONDS = 600;
    private const MAX_RANGE_DAYS = 14;
    private const SYSTEM_TENANT_ID = 0;
    private const NOT_FOUND = 'This booking page is not available';
    private const LINK_INVALID = 'This link is invalid or has expired';

    public function __construct(
        private readonly BookingService $booking,
        private readonly CalendarRepository $calendar,
        private readonly ServiceRepository $services,
        private readonly BookingRepository $bookingRows,
        private readonly ManageLinks $links,
        private readonly CalendarFeed $feed,
        private readonly TenantHostRepository $tenants,
        private readonly HostResolver $hosts,
        private readonly BotCheck $bot,
        private readonly SharedStoreInterface $store,
        // WHIT-1014: the workspace's own brand on its public pages. Null: none sent.
        private readonly ?BrandingService $branding = null,
        // WHIT-1179: the signed-in visitor's own account. Null: never prefilled.
        private readonly ?BookingVisitor $visitor = null,
        // WHIT-1535: prices as the workspace shows them to customers. Null: as stored.
        private readonly ?\Whity\Core\Calendar\CustomerPrices $prices = null,
    ) {
    }

    // ── the page ────────────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function page(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:info:', RateLimits::publicBookingInfoPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params) ?? throw CalendarRejectedException::notFound('Booking page');
            $tenantId = $workspace['id'];
            $settings = $this->booking->settingsFor($tenantId);
            $staff = $this->calendar->listBookable($tenantId);
            $bookable = array_map(static fn (array $s): int => $s['profile_id'], $staff);
            $services = [];
            // WHIT-1445 (AP.26): a deposit needs a payment provider; without one the booking is a request.
            $depositsConnected = $this->booking->depositsConnected($tenantId);
            // WHIT-1535: prices as the workspace shows them, worked out afresh for this request.
            $prices = $this->prices?->fresh();
            foreach ($this->services->list($tenantId, true, true) as $service) {
                $offered = array_values(array_intersect($service['staff_profile_ids'], $bookable));
                if ($offered === []) {
                    continue;
                }
                $services[] = [
                    'id' => $service['id'],
                    'name' => $service['name'],
                    'description' => $service['description'],
                    'duration_minutes' => $service['duration_minutes'],
                    'price_minor' => $service['price_minor'],
                    ...self::shown($prices, $tenantId, (int) $service['id'], $service['price_minor']),
                    'currency' => $service['currency'],
                    'staff_profile_ids' => $offered,
                    // WHIT-1440 (AP.19): each person's own length and price, so the
                    // page shows theirs, or a range ("30–45 min") for anyone.
                    'staff' => array_map(static function (int $profileId) use ($service, $tenantId, $prices): array {
                        $own = ServiceRepository::forPerson($service, $profileId);

                        return [
                            'profile_id' => $profileId,
                            'duration_minutes' => (int) $own['duration_minutes'],
                            'price_minor' => $own['price_minor'],
                            ...self::shown($prices, $tenantId, (int) $service['id'], $own['price_minor']),
                            // WHIT-1445 (AP.26): the deposit with this person, from their price.
                            'deposit_minor' => Deposits::amountFor(Deposits::clean($service['deposit'] ?? null), $own['price_minor']),
                        ];
                    }, $offered),
                    'deposit' => $service['deposit'] ?? null,
                    // Design 3.3: the page says "Send request" instead of "Book it".
                    'sends_request' => $service['needs_approval'] || !$settings->instantBooking
                        || (!$depositsConnected && ($service['deposit']['kind'] ?? Deposits::NONE) !== Deposits::NONE),
                ];
            }

            return Response::json(['data' => [
                // WHIT-2356: `language` is the one the page opens in for who never chose one (§9.1).
                'workspace' => ['name' => $workspace['name'], 'slug' => $workspace['slug'], 'language' => $this->booking->languageFor($tenantId)],
                // WHIT-1014: on a shared host the page's own branding is the
                // instance's, so the workspace's brand comes with the page.
                'brand' => $this->brandFor($tenantId, $workspace['name']),
                // WHIT-1173: `multi_service_booking` lets the customer add more services.
                // WHIT-1445 (AP.25): `late_cancel_hours` for the policy sentence before Book.
                'settings' => array_intersect_key($settings->toApi(), array_flip(['time_zone', 'min_notice_minutes', 'max_advance_days', 'week_start', 'weekend_days', 'multi_service_booking', 'late_cancel_hours'])),
                'services' => $services,
                // WHIT-1440 (AP.16): each person's branch zone; null is the workspace's (`settings.time_zone`).
                'staff' => array_map(static fn (array $s): array => ['profile_id' => $s['profile_id'], 'display_name' => $s['display_name'], 'time_zone' => $s['time_zone']], $staff),
                // WHIT-1286 (#2203): only a check that is fully set up; never an empty site key.
                'bot_check' => $this->bot->isRequired() && $this->bot->isReady()
                    ? ['provider' => $this->bot->provider(), 'site_key' => $this->bot->siteKey()]
                    : null,
                // WHIT-1298 (#2203): false when booking is refused until an admin
                // sets up the bot check, so the page says so up front.
                'bot_check_ready' => $this->bot->isReady(),
            ]])->withHeaders(['Cache-Control' => 'public, no-cache']);
        });
    }

    /** @param array<string, string> $params */
    public function slots(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:slots:', RateLimits::publicBookingSlotsPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params) ?? throw CalendarRejectedException::notFound('Booking page');
            $q = self::query($request);
            $many = ServiceChoices::fromQuery($q);
            if ($many !== null && count($many) > 1) {
                // WHIT-1173: times when all of them fit back to back, each
                // with who would do which (only people the page offers).
                [$from, $to] = self::range($q);

                return Response::json(['data' => $this->booking->availabilityForMany($workspace['id'], $many, ServiceChoices::samePerson($q['same_person'] ?? null), $from, $to, true)]);
            }
            $serviceId = $many[0]['service_id'] ?? self::intOrNull($q['service_id'] ?? null) ?? throw new CalendarRejectedException('service_id is required', 422);
            $profileId = $many[0]['profile_id'] ?? self::intOrNull($q['profile_id'] ?? null);
            [$from, $to] = self::range($q);
            $slots = $this->booking->availability($workspace['id'], $serviceId, $profileId, $from, $to, true);
            $bookable = array_map(static fn (array $s): int => $s['profile_id'], $this->calendar->listBookable($workspace['id']));

            return Response::json(['data' => array_values(array_filter(array_map(static function (array $slot) use ($bookable): ?array {
                $who = array_values(array_intersect($slot['profile_ids'], $bookable));

                return $who === [] ? null : ['starts_at' => $slot['starts_at'], 'ends_at' => $slot['ends_at'], 'profile_ids' => $who];
            }, $slots)))]);
        });
    }

    /**
     * The signed-in visitor's own name and email, so the page can fill its
     * details for them (WHIT-1179). `data` is null when nobody is signed in.
     * Only the person's own account is read (see {@see BookingVisitor}); the
     * workspace learns nothing until they book. Never cached: the answer is
     * the person's, so it is `private, no-store` and varies by session.
     *
     * @param array<string, string> $params
     */
    public function visitor(Request $request, array $params): Response
    {
        $answer = $this->guard($request, 'cal:me:', RateLimits::publicBookingInfoPerAddress(), function () use ($request, $params): Response {
            $this->workspace($request, $params) ?? throw CalendarRejectedException::notFound('Booking page');
            $me = null;
            if ($this->visitor !== null) {
                try {
                    $me = $this->visitor->current($request);
                } catch (\Throwable $e) {
                    error_log('[PublicBookingApiHandler] visitor: ' . $e->getMessage());
                }
            }

            return Response::json(['data' => $me]);
        });

        return $answer->withHeaders(['Cache-Control' => 'private, no-store', 'Vary' => 'Cookie, Authorization']);
    }

    /** @param array<string, string> $params */
    public function book(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:book:', RateLimits::publicBookingBookPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params) ?? throw CalendarRejectedException::notFound('Booking page');
            $tenantId = $workspace['id'];
            $body = JsonBody::parsed($request);

            // People never see the `website` field, and need more than a
            // moment to choose a time and type their details.
            $elapsed = $body['elapsed_ms'] ?? null;
            if (($body['website'] ?? '') !== '' || !is_int($elapsed) || $elapsed < self::MIN_FILL_MS) {
                return Response::error('We could not take this booking. Please try again.', 422);
            }

            // Checked here, counted only once a booking is made.
            $limited = RateLimits::publicBookingPerWorkspaceDay()->blocked($this->store, 'cal:ws-day:' . $tenantId);
            if ($limited !== null) {
                return $limited;
            }

            // #2174: the shared field validator. The booking page reads
            // `details.field` to mark the field, so that key stays; every
            // field's problem follows it in English and Arabic.
            $checked = FieldValidator::check($body, [
                'name' => Field::text()->required()->max(200),
                // WHIT-2356: a phone number is enough; the email is then asked for only when it was typed.
                'email' => self::typed($body, 'phone') ? Field::email()->max(320) : Field::email()->required()->max(320),
                'phone' => Field::phone('/^\+?[0-9 ()-]{6,40}$/'),
                'note' => Field::text()->truncate(1000),
            ]);
            $sentence = [
                'name' => 'Your name is required',
                'email' => 'Your email address does not look right',
                'phone' => 'Your phone number does not look right',
            ];
            if (($first = $checked->first()) !== null) {
                return $checked->refusal($sentence[$first] ?? 'Please check the form.', ['field' => $first]);
            }
            $name = $checked->value('name');
            $email = (string) $checked->value('email');
            $phone = (string) $checked->value('phone');
            $note = $checked->value('note');
            // WHIT-1173: `services` books several back to back, when the workspace allows it.
            $many = ServiceChoices::fromBody($body);
            $serviceId = $many[0]['service_id'] ?? (is_int($body['service_id'] ?? null) ? $body['service_id'] : throw new CalendarRejectedException('Choose a service', 422, ['code' => 'no_service']));
            $start = Interval::fromApi($body['starts_at'] ?? null) ?? throw new CalendarRejectedException('Choose a time', 422, ['code' => 'no_start']);
            $profileId = is_int($body['profile_id'] ?? null) ? $body['profile_id'] : null;

            // #2203: a bot check that isn't set up refuses, never skips: a provider
            // half set up (WHIT-1286), or none with "allow without" off (WHIT-1298).
            if (!$this->bot->isReady()) {
                return Response::error('Booking is unavailable right now. Try again later.', 503);
            }
            if ($this->bot->isRequired()) {
                $verdict = $this->bot->verify(is_string($body['bot_token'] ?? null) ? $body['bot_token'] : '', ClientIp::fromRequest($request));
                if ($verdict === BotCheck::UNREACHABLE) {
                    return Response::error('Booking is unavailable right now. Try again later.', 503);
                }
                if ($verdict !== BotCheck::PASSED) {
                    return Response::error('We couldn\'t confirm you are a person. Try again.', 422, ['bot_token' => 'failed']);
                }
            }

            foreach (['email' => $this->bookingRows->openForEmail($tenantId, $email, $this->booking->now()), 'phone' => $this->bookingRows->openForPhone($tenantId, $phone, $this->booking->now())] as $field => $open) {
                if ($open >= self::OPEN_PER_CUSTOMER_MAX) {
                    return Response::error('You already have several bookings coming up here. Cancel one first, or contact the business.', 422, ['field' => $field, 'code' => 'too_many_open_bookings']);
                }
            }

            // AP.17: the page sends one key per Book press, so a request sent
            // twice (a retry on a slow network) books once. Claimed here, and
            // given back when the booking fails, so the customer can try again.
            $claim = null;
            $key = $body['idempotency_key'] ?? null;
            if (is_string($key) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) === 1) {
                $claim = 'cal:idem:' . $tenantId . ':' . hash('sha256', $key);
                if ($this->store->increment($claim, self::IDEMPOTENCY_SECONDS) > 1) {
                    return Response::error('We already have this booking. Check your email for the details.', 409, ['code' => 'already_sent']);
                }
            }

            try {
                $booking = $this->booking->book($tenantId, [
                    'items' => $many ?? [],
                    'same_person' => ServiceChoices::samePerson($body['same_person'] ?? null),
                    'service_id' => $serviceId,
                    'profile_id' => $profileId,
                    'starts_at' => $start,
                    'customer_profile_id' => null,
                    'customer_name' => $name,
                    'customer_email' => $email,
                    'customer_phone' => $phone,
                    'customer_note' => $note,
                    'source' => BookingRepository::SOURCE_PUBLIC,
                    'created_by_profile_id' => null,
                    'enforce_hours' => true,
                    'public' => true,
                ]);
            } catch (\Throwable $e) {
                if ($claim !== null) {
                    $this->store->delete($claim);
                }
                throw $e;
            }
            RateLimits::publicBookingPerWorkspaceDay()->record($this->store, 'cal:ws-day:' . $tenantId);

            // With a payment step (SDK 1.98) the booking is held and the page
            // sends the customer to `payment.url`; they come back to the manage page.
            return Response::json(['data' => self::forCustomer($booking, $this->prices?->fresh(), $tenantId) + [
                'manage_token' => $booking['manage_token'] ?? null,
                'payment' => $booking['payment'] ?? null,
                // WHIT-1443 (AP.20): the forms to fill before the visit.
                'intake_forms' => array_map(static fn (array $f): array => ['name' => $f['name'], 'url' => $f['url']], $booking['intake_forms'] ?? []),
                // WHIT-1440 (AP.16): the zone of the person's branch, or the workspace's.
                'time_zone' => $booking['time_zone'] ?? $this->booking->settingsFor($tenantId)->zone->getName(),
            ]], 201);
        });
    }

    // ── the customer's link ─────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function showBooking(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId): Response {
            $booking = $this->booking->bookingOrFail($tenantId, $bookingId);
            $settings = $this->booking->settingsFor($tenantId);

            $name = $this->tenants->findNameById($tenantId) ?? '';

            return Response::json(['data' => self::forCustomer($booking, $this->prices?->fresh(), $tenantId) + [
                // WHIT-1445 (AP.25, §9.2): free to cancel or move until when, and whether it can still move online.
                'policy' => $this->policyFor($tenantId, $booking),
                'workspace' => ['name' => $name, 'language' => $this->booking->languageFor($tenantId)],
                'brand' => $this->brandFor($tenantId, $name),
                // WHIT-1440 (AP.16): the zone of the person's branch, or the workspace's.
                'time_zone' => $booking['time_zone'] ?? $settings->zone->getName(),
            ]]);
        });
    }

    /** @param array<string, string> $params */
    public function manageSlots(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId) use ($request): Response {
            $booking = $this->booking->bookingOrFail($tenantId, $bookingId);
            [$from, $to] = self::range(self::query($request));
            if (count($booking['items']) > 1) {
                // WHIT-1173: every service moves together, each with its own person.
                $items = [];
                foreach ($booking['items'] as $i) {
                    $items[] = ['service_id' => (int) $i['service_id'], 'profile_id' => (int) $i['profile_id']];
                }
                $slots = $this->booking->availabilityForMany($tenantId, $items, false, $from, $to, true, $bookingId, false);

                return Response::json(['data' => array_map(static fn (array $s): array => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $slots)]);
            }
            $slots = $this->booking->availability($tenantId, (int) $booking['service_id'], (int) $booking['profile_id'], $from, $to, true, $bookingId);

            return Response::json(['data' => array_map(static fn (array $s): array => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $slots)]);
        });
    }

    /** @param array<string, string> $params */
    public function move(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId) use ($request): Response {
            $start = Interval::fromApi(JsonBody::parsed($request)['starts_at'] ?? null) ?? throw new CalendarRejectedException('Choose a time', 422, ['code' => 'no_start']);
            // WHIT-1445 (§9.2): once online inside the window.
            $booking = $this->booking->moveByCustomer($tenantId, $bookingId, $start);

            return Response::json(['data' => self::forCustomer($booking, $this->prices?->fresh(), $tenantId) + ['policy' => $this->policyFor($tenantId, $booking), 'manage_token' => $booking['manage_token'] ?? null]]);
        });
    }

    /**
     * The customer takes the time staff suggested for their request
     * (design 3.3). Their link changes: the answer carries the new one.
     *
     * @param array<string, string> $params
     */
    public function acceptSuggestion(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId) use ($request): Response {
            $booking = $this->booking->acceptSuggestion($tenantId, $bookingId, Interval::shown(JsonBody::parsed($request)['starts_at'] ?? null));

            return Response::json(['data' => self::forCustomer($booking, $this->prices?->fresh(), $tenantId) + ['manage_token' => $booking['manage_token'] ?? null]]);
        });
    }

    /**
     * The customer says they are coming (WHIT-1417, AP.15). The reminder links
     * here through the page, which asks for the press; opening a link never
     * answers for them.
     *
     * @param array<string, string> $params
     */
    public function coming(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId): Response {
            return Response::json(['data' => self::forCustomer($this->booking->confirmByCustomer($tenantId, $bookingId), $this->prices?->fresh(), $tenantId)]);
        });
    }

    /** @param array<string, string> $params */
    public function cancel(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId) use ($request): Response {
            $reason = JsonBody::parsed($request)['reason'] ?? '';
            $booking = $this->booking->cancel($tenantId, $bookingId, 'customer', is_string($reason) ? trim($reason) : '');

            return Response::json(['data' => self::forCustomer($booking, $this->prices?->fresh(), $tenantId)]);
        });
    }

    /** @param array<string, string> $params */
    public function ics(Request $request, array $params): Response
    {
        return $this->withLink($request, $params, function (int $tenantId, int $bookingId): Response {
            $booking = $this->booking->bookingOrFail($tenantId, $bookingId);
            $service = is_array($booking['service'] ?? null) ? LocalizedText::resolve($booking['service']['name']) : '';
            $workspace = $this->tenants->findNameById($tenantId) ?? '';
            $body = Ics::calendar([[
                'uid' => \Whity\Core\Calendar\EmailBookingMessenger::uid($tenantId, $bookingId),
                'start' => Interval::fromApi($booking['starts_at']) ?? $this->booking->now(),
                'end' => Interval::fromApi($booking['ends_at']) ?? $this->booking->now(),
                'summary' => trim($service . ($workspace !== '' ? ' · ' . $workspace : '')),
                'description' => (string) $booking['staff_name'],
                // E2: the same revision as the emails' files, so opening this
                // one never rolls a calendar back to an older time.
                'sequence' => (int) ($booking['ics_sequence'] ?? 0),
            ]]);

            return new Response(200, $body, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="booking.ics"',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    // ── the staff feed ──────────────────────────────────────────────────

    /** @param array<string, string> $params */
    public function feed(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:feed:', RateLimits::publicBookingFeedPerAddress(), function () use ($params): Response {
            $token = preg_replace('/\.ics$/', '', (string) ($params['token'] ?? '')) ?? '';
            $owner = $this->feed->find($token) ?? throw CalendarRejectedException::notFound('Calendar');
            [$tenantId, $profileId] = $owner;
            self::enter($tenantId);
            $name = trim($this->calendar->displayName($profileId) . ' · ' . ($this->tenants->findNameById($tenantId) ?? ''), ' ·');
            $body = $this->feed->render($tenantId, $profileId, $this->booking->settingsFor($tenantId), $this->booking->now(), $name);

            return new Response(200, $body, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Cache-Control' => 'private, max-age=300',
            ]);
        });
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * What the customer may see of their booking: no internal ids beyond the
     * booking's own, no staff notes, no audit fields.
     *
     * @param array<string, mixed> $booking
     * @return array<string, mixed>
     */
    public static function forCustomer(array $booking, ?\Whity\Core\Calendar\CustomerPrices $prices = null, int $tenantId = 0): array
    {
        $service = is_array($booking['service'] ?? null) ? $booking['service'] : [];
        $items = is_array($booking['items'] ?? null) ? array_values($booking['items']) : [];
        $serviceId = isset($booking['service_id']) ? (int) $booking['service_id'] : (isset($service['id']) ? (int) $service['id'] : null);
        // WHIT-1535: as the workspace shows prices to customers; without it, as stored.
        $show = static fn (?int $id, mixed $price): array => $prices !== null
            ? $prices->show($tenantId, $id, $price === null ? null : (int) $price)
            : ['price_shown_minor' => $price === null ? null : (int) $price, 'price_tax' => null];
        $total = $prices !== null
            ? $prices->showTotal($tenantId, $serviceId, $booking['price_minor'] === null ? null : (int) $booking['price_minor'], array_map(
                static fn (array $i): array => ['service_id' => (int) $i['service_id'], 'price_minor' => $i['price_minor'] === null ? null : (int) $i['price_minor']],
                $items,
            ))
            : $show($serviceId, $booking['price_minor']);

        return [
            'id' => $booking['id'],
            'status' => $booking['status'],
            'suggested' => ($booking['suggested_at'] ?? null) !== null,
            'coming' => ($booking['confirmed_by_customer_at'] ?? null) !== null,
            'starts_at' => $booking['starts_at'],
            'ends_at' => $booking['ends_at'],
            'service' => [
                'id' => $service['id'] ?? null,
                'name' => $service['name'] ?? [],
                'duration_minutes' => $service['duration_minutes'] ?? null,
            ],
            'staff_name' => $booking['staff_name'] ?? '',
            'price_minor' => $booking['price_minor'],
            ...$total,
            'currency' => $booking['currency'],
            'customer' => ['name' => $booking['customer']['name'] ?? '', 'email' => $booking['customer']['email'] ?? ''],
            // WHIT-1173: each service of a booking of several, in order; empty for one.
            'services' => count($items) > 1 ? array_map(static fn (array $i): array => [
                'name' => $i['service_name'],
                'staff_name' => $i['staff_name'],
                'starts_at' => $i['starts_at'],
                'ends_at' => $i['ends_at'],
                'duration_minutes' => $i['duration_minutes'],
                'price_minor' => $i['price_minor'],
                ...$show((int) $i['service_id'], $i['price_minor']),
            ], $items) : [],
            // WHIT-1445 (AP.26): the deposit and what happened to it; never who refunded it.
            'deposit' => is_array($booking['deposit'] ?? null) ? [
                'amount_minor' => $booking['deposit']['amount_minor'],
                'currency' => $booking['deposit']['currency'],
                'state' => $booking['deposit']['state'],
                'held' => ($booking['deposit']['held'] ?? false) === true,
            ] : null,
        ];
    }

    /**
     * WHIT-1445 (AP.25, §9.2): the cancellation policy as the manage page says
     * it: free to cancel or move until `free_until`; after it a cancel is late
     * and the deposit is kept, and a move is allowed once online.
     *
     * @param array<string, mixed> $booking
     * @return array{free_until: ?string, late_cancel_hours: int, can_move_online: bool}
     */
    private function policyFor(int $tenantId, array $booking): array
    {
        $freeUntil = $this->booking->freeUntil($tenantId, $booking);
        $late = $freeUntil !== null && $this->booking->now() >= $freeUntil;

        return [
            'free_until' => $freeUntil !== null ? Interval::toApi($freeUntil) : null,
            'late_cancel_hours' => $this->booking->settingsFor($tenantId)->lateCancelHours,
            'can_move_online' => !$late || ($booking['late_moved_at'] ?? null) === null,
        ];
    }

    /**
     * WHIT-1445 (AP.24): the sites that may show this workspace's booking
     * page in their own pages, as the `frame-ancestors` of
     * `/book/{workspace}/embed`. Asked by the web app for every embed page;
     * a workspace that is unknown or whose page is off is `'none'`.
     *
     * @param array<string, string> $params
     */
    public function embedPolicy(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:embed:', RateLimits::publicBookingEmbedPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params);
            $ancestors = $workspace !== null
                ? \Whity\Core\Calendar\EmbedOrigins::frameAncestors(implode(',', $this->booking->settingsFor($workspace['id'])->embedOrigins))
                : "'none'";

            return Response::json(['data' => ['frame_ancestors' => $ancestors]])->withHeaders(['Cache-Control' => 'public, no-cache']);
        });
    }

    /**
     * "No time that suits you? Join the waitlist" (WHIT-1442, AP.23): the
     * same checks as booking (the hidden field, time taken, the bot check and
     * the rate limits, a day's ceiling for the workspace included), then an
     * entry the customer is told about when a time frees up.
     *
     * @param array<string, string> $params
     */
    public function joinWaitlist(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:book:', RateLimits::publicBookingBookPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params) ?? throw CalendarRejectedException::notFound('Booking page');
            $tenantId = $workspace['id'];
            $body = JsonBody::parsed($request);
            $elapsed = $body['elapsed_ms'] ?? null;
            if (($body['website'] ?? '') !== '' || !is_int($elapsed) || $elapsed < self::MIN_FILL_MS) {
                return Response::error('We could not add you. Please try again.', 422);
            }
            // Checked here, counted only once somebody joined, as for bookings.
            $limited = RateLimits::publicWaitlistPerWorkspaceDay()->blocked($this->store, 'cal:wait-day:' . $tenantId);
            if ($limited !== null) {
                return $limited;
            }
            $checked = FieldValidator::check($body, [
                'name' => Field::text()->required()->max(200),
                'email' => Field::email()->required()->max(320),
                'phone' => Field::phone('/^\+?[0-9 ()-]{6,40}$/'),
                'note' => Field::text()->truncate(500),
            ]);
            $sentence = ['name' => 'Your name is required', 'email' => 'Your email address does not look right', 'phone' => 'Your phone number does not look right'];
            if (($first = $checked->first()) !== null) {
                return $checked->refusal($sentence[$first] ?? 'Please check the form.', ['field' => $first]);
            }
            if (!$this->bot->isReady()) {
                return Response::error('The waitlist is unavailable right now. Try again later.', 503);
            }
            if ($this->bot->isRequired()) {
                $verdict = $this->bot->verify(is_string($body['bot_token'] ?? null) ? $body['bot_token'] : '', ClientIp::fromRequest($request));
                if ($verdict === BotCheck::UNREACHABLE) {
                    return Response::error('The waitlist is unavailable right now. Try again later.', 503);
                }
                if ($verdict !== BotCheck::PASSED) {
                    return Response::error('We couldn\'t confirm you are a person. Try again.', 422, ['bot_token' => 'failed']);
                }
            }
            self::enter($tenantId);
            $entry = $this->booking->waitlist()->add($tenantId, [
                'service_id' => $body['service_id'] ?? null,
                'profile_id' => $body['profile_id'] ?? null,
                'name' => $checked->value('name'),
                'email' => $checked->value('email'),
                'phone' => $checked->value('phone'),
                'note' => $checked->value('note'),
                'date_from' => $body['date_from'] ?? null,
                'date_to' => $body['date_to'] ?? null,
                'times' => $body['times'] ?? null,
                'language' => $body['language'] ?? null,
            ], null, 'public');
            RateLimits::publicWaitlistPerWorkspaceDay()->record($this->store, 'cal:wait-day:' . $tenantId);

            return Response::json(['data' => [
                'id' => $entry['id'],
                'date_from' => $entry['date_from'],
                'date_to' => $entry['date_to'],
                'times' => $entry['times'],
            ]], 201);
        });
    }

    /**
     * The page of one offered time (WHIT-1442, AP.23), from the link in the
     * offer. Whether it can still be taken, and the workspace's brand.
     *
     * @param array<string, string> $params
     */
    public function showOffer(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:manage:', RateLimits::publicBookingManagePerAddress(), function () use ($params): Response {
            $offer = $this->booking->waitlist()->offerFor((string) ($params['token'] ?? '')) ?? throw CalendarRejectedException::notFound('Offer');
            $tenantId = (int) $offer['tenant_id'];
            unset($offer['tenant_id']);
            $name = $this->tenants->findNameById($tenantId) ?? '';

            return Response::json(['data' => $offer + [
                'workspace' => ['name' => $name, 'language' => $this->booking->languageFor($tenantId)],
                'brand' => $this->brandFor($tenantId, $name),
                'workspace_time_zone' => $this->booking->settingsFor($tenantId)->zone->getName(),
            ]]);
        });
    }

    /**
     * Take the offered time (WHIT-1442, AP.23). The first booking the
     * database accepts wins; anyone after gets `taken_first` and stays on the
     * waitlist. A booked offer returns the booking with its manage link.
     *
     * @param array<string, string> $params
     */
    public function acceptOffer(Request $request, array $params): Response
    {
        return $this->guard($request, 'cal:manage:', RateLimits::publicBookingManagePerAddress(), function () use ($params): Response {
            $token = (string) ($params['token'] ?? '');
            $offer = $this->booking->waitlist()->offerFor($token) ?? throw CalendarRejectedException::notFound('Offer');
            self::enter((int) $offer['tenant_id']);
            $result = $this->booking->waitlist()->accept($token);
            if ($result['outcome'] !== 'booked' || $result['booking'] === null) {
                $message = match ($result['outcome']) {
                    'taken_first' => 'Someone took this time first. You\'re still on the waitlist.',
                    'expired' => 'This time can no longer be booked. You\'re still on the waitlist.',
                    default => 'This offer has closed.',
                };

                return Response::error($message, 409, ['code' => $result['outcome']]);
            }

            return Response::json(['data' => self::forCustomer($result['booking'], $this->prices?->fresh(), (int) $offer['tenant_id']) + [
                'manage_token' => $result['booking']['manage_token'] ?? null,
            ]], 201);
        });
    }

    /**
     * @param array<string, string> $params
     * @param callable(int, int): Response $work
     */
    private function withLink(Request $request, array $params, callable $work): Response
    {
        return $this->guard($request, 'cal:manage:', RateLimits::publicBookingManagePerAddress(), function () use ($params, $work): Response {
            $found = $this->links->find((string) ($params['token'] ?? ''), $this->booking->now());
            if ($found === null) {
                return Response::error(self::LINK_INVALID, 404);
            }
            self::enter($found[0]);

            return $work($found[0], $found[1]);
        });
    }

    /** @param callable(): Response $work */
    private function guard(Request $request, string $prefix, RateLimitRule $rule, callable $work): Response
    {
        try {
            // An address that isn't known shares one count: a limit is never skipped.
            $limited = $rule->take($this->store, $prefix . (ClientIp::limitKey($request) ?? RateLimitRule::IP_UNKNOWN));
            if ($limited !== null) {
                return $limited;
            }

            return $work();
        } catch (CalendarRejectedException $e) {
            // Every "not here" answer is the same, so the page reveals nothing.
            return $e->status === 404 && str_contains($prefix, 'manage')
                ? Response::error(self::LINK_INVALID, 404)
                : ($e->status === 404 ? Response::error(self::NOT_FOUND, 404) : Response::error($e->clientMessage, $e->status, $e->extra));
        } catch (\Throwable $e) {
            error_log('[PublicBookingApiHandler] failed: ' . $e->getMessage());

            return Response::error('Something went wrong. Please try again.', 500);
        }
    }

    /** @param array<string, mixed> $body */
    private static function typed(array $body, string $field): bool
    {
        return is_string($body[$field] ?? null) && trim($body[$field]) !== '';
    }

    /**
     * WHIT-1535: a price as the workspace shows it to customers.
     *
     * @return array{price_shown_minor: int|null, price_tax: string|null}
     */
    private static function shown(?\Whity\Core\Calendar\CustomerPrices $prices, int $tenantId, int $serviceId, mixed $priceMinor): array
    {
        $price = $priceMinor === null ? null : (int) $priceMinor;

        return $prices?->show($tenantId, $serviceId, $price) ?? ['price_shown_minor' => $price, 'price_tax' => null];
    }

    /**
     * The workspace's public brand (WHIT-1014), or null without a branding
     * service or when it cannot be read: the page then keeps the host's.
     *
     * @return array<string, mixed>|null
     */
    private function brandFor(int $tenantId, string $workspaceName): ?array
    {
        if ($this->branding === null) {
            return null;
        }
        try {
            return $this->branding->forPublicPage($tenantId, $workspaceName);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The workspace a booking page is for, only when its page is on.
     *
     * @param array<string, string> $params
     * @return array{id: int, name: string, slug: string}|null
     */
    private function workspace(Request $request, array $params): ?array
    {
        $slug = strtolower(trim((string) ($params['workspace'] ?? '')));
        if ($slug === '' || strlen($slug) > 255 || preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) !== 1) {
            return null;
        }
        $tenantId = $this->tenants->findIdBySlug($slug);
        if ($tenantId === null || $tenantId === self::SYSTEM_TENANT_ID) {
            return null;
        }
        $host = \Whity\Core\Http\RequestHost::fromRequest($request);
        $hostTenant = $this->hosts->resolveTenantIdByHost($host);
        if ($hostTenant !== null && $hostTenant !== $tenantId) {
            return null;
        }
        if (!$this->booking->settingsFor($tenantId)->bookingPageEnabled) {
            return null;
        }
        self::enter($tenantId);

        return ['id' => $tenantId, 'name' => $this->tenants->findNameById($tenantId) ?? $slug, 'slug' => $slug];
    }

    /**
     * Lock the request to the workspace the path or token named. A request
     * already locked to the same workspace is fine; one locked to another
     * throws, which is the point of the lock.
     */
    private static function enter(int $tenantId): void
    {
        if (TenantContext::getTenantId() !== $tenantId) {
            TenantContext::setTenantId($tenantId);
        }
    }

    /** @return array<string, string> */
    public static function query(Request $request): array
    {
        $query = [];
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v) && !isset($query[$k])) {
                $query[$k] = $v;
            }
        }

        return $query;
    }

    private static function intOrNull(?string $raw): ?int
    {
        return $raw !== null && preg_match('/^\d{1,9}$/', $raw) === 1 ? (int) $raw : null;
    }

    /**
     * @param array<string, string> $q
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    public static function range(array $q): array
    {
        $from = Interval::fromApi($q['from'] ?? null);
        $to = Interval::fromApi($q['to'] ?? null);
        if ($from === null || $to === null || $to <= $from || $to->getTimestamp() - $from->getTimestamp() > self::MAX_RANGE_DAYS * 86400) {
            throw new CalendarRejectedException('from and to are required, with an offset, at most ' . self::MAX_RANGE_DAYS . ' days apart', 422);
        }

        return [$from, $to];
    }
}
