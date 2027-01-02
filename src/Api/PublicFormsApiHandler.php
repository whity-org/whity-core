<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormUploadPolicy;
use Whity\Core\Form\FormUploadStore;
use Whity\Core\Form\AnswerSuggestions;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\GuidedRunReport;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Form\PublicFormView;
use Whity\Core\Form\PublicUploadAllowance;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\UploadedFilePart;
use Whity\Http\UploadedFilePartException;
use Whity\Sdk\I18n\ArabicMonths;
use Whity\Storage\StorageException;

/**
 * The UNAUTHENTICATED end of a public form (migration 132):
 *
 *   GET  /api/v1/public/forms/{slug}              — what am I being asked?
 *   POST /api/v1/public/forms/{slug}/uploads      — here is my attachment.
 *   POST /api/v1/public/forms/{slug}/submissions  — here is my answer.
 *   POST /api/v1/public/forms/{slug}/guided-test  — which version am I given (WHIT-1707)?
 *
 * The caller has no account, no session and no tenant. That is not a limitation
 * to work around — it is the entire feature, and every decision below follows
 * from it.
 *
 * 1. THE TENANT COMES FROM THE SLUG, NEVER FROM THE CALLER
 * ---------------------------------------------------------
 * There is no `TenantContext` on this path: the routes sit on
 * {@see \Whity\Http\Middleware\EnforceTenantIsolation}'s public list, so the
 * middleware returns before it resolves anything. The tenant therefore has to be
 * derived, and there is exactly one source that is not attacker-chosen.
 *
 * NOT the `X-Tenant-Id` header. NOT a `?tenant=` parameter. NOT the Host header.
 * All three are values the anonymous caller types, and reading a tenant off any
 * of them would let a stranger aim a submission at an organisation that never
 * published a link. {@see FormRepository::findByPublicSlug()} — the one read in
 * the subsystem with no tenant predicate — resolves the slug to exactly one row
 * (migration 132's global partial unique index) and that row's `tenant_id` is
 * bound by every read and write afterwards. {@see resolve()} is the ONLY place
 * either handler obtains a tenant, so there is no second path to keep correct.
 *
 * The resolved id is then locked into {@see TenantContext} before any work
 * happens, so anything downstream that consults the context — a hook, an audit
 * record, a job the routing engine enqueues — sees the tenant the SLUG named
 * rather than nothing. That is the same thing the MCP dispatcher does after
 * validating its own credential, and for the same reason.
 *
 * 2. ONE 404, FOR EVERY REASON A FORM IS NOT PUBLICLY SERVED
 * -----------------------------------------------------------
 * A malformed slug, an unknown slug, a form whose link was closed, and a form
 * that is not `published` all produce THE SAME 404 with the same sentence, from
 * {@see refuse()}. Nothing distinguishes them — not the status, not the body,
 * not the timing (the throttle is counted BEFORE the slug is examined, for the
 * reason {@see DocumentVerificationApiHandler::throttle()} spells out).
 *
 * So this endpoint cannot be asked which slugs name a real form, whether a
 * particular organisation uses public forms at all, or whether the link somebody
 * withdrew last week used to work. A caller who does not hold a live slug learns
 * one thing: nothing.
 *
 * 3. WHAT IS DISCLOSED WHEN THE ANSWER IS YES
 * --------------------------------------------
 * {@see PublicFormView} is the whole of it, as an allow-list. No id, no tenant
 * id, no `form_key`, no author, no route template, no submission count, no
 * status, no version, no prefill. See that class for the argument on each.
 *
 * 4. NO PREFILL CAN RESOLVE HERE, AND IT IS TRUE TWICE
 * -----------------------------------------------------
 * A prefill value IS, by definition, the submitter's own saved details resolved
 * against their profile ({@see \Whity\Core\Form\PrefillResolver}). An anonymous
 * caller has no profile, so there is nothing to resolve — and this handler does
 * not call {@see \Whity\Core\Form\FormRenderer} at all, so the resolver is never
 * reached. Belt and braces: even if it were, `forFields()` short-circuits on a
 * null profile id and issues no query, and `PublicFormView` emits no `prefill`
 * key regardless of what it is handed. Three independent reasons a stranger
 * cannot be shown somebody else's details.
 *
 * 5. THE SUBMISSION HAS NO SUBMITTER, AND THE COLUMN ALREADY SAID SO
 * --------------------------------------------------------------------
 * `form_submissions.submitted_by_profile_id` is nullable (migration 127) and
 * NULL is what a public submission stores. No sentinel profile, no "anonymous"
 * row in `profiles` — a sentinel would be a fake person that every membership
 * check, every permission resolution and every "who submitted this" read would
 * have to know to special-case, and the ones that did not would treat it as
 * real.
 *
 * NULL was already reachable before this change (a service principal has no
 * profile), so every reader tolerates it: `listForTenant()` and `find()` apply
 * the submitter predicate only when one is given, `normalizeRow()` maps null to
 * null, `GET /api/v1/me/form-submissions` returns an empty list for a caller
 * with no profile, and the OpenAPI component already declares the field
 * nullable. The document minted alongside it carries `created_by = NULL` too,
 * which {@see \Whity\Core\Document\DocumentVisibilityPolicy} handles correctly
 * by construction — its "is this mine" test compares against an `int` caller id,
 * which null can never equal, so an anonymous document is never accidentally
 * somebody's.
 *
 * 6. A PUBLIC SUBMISSION DOES ROUTE, AND HERE IS WHY THAT IS SAFE
 * ----------------------------------------------------------------
 * The authenticated path turns a submission into a document and, when the form
 * names a route template, circulates it. This path does the same, through the
 * same {@see SubmissionIssuer} — not a reduced copy of it.
 *
 * The thing that must never be possible is an unauthenticated caller INJECTING
 * WORK INTO AN ARBITRARY ROUTE TEMPLATE, and it is not possible here because THE
 * CALLER DOES NOT CHOOSE THE TEMPLATE AND CANNOT NAME ONE. `route_template_id`
 * lives on the FORM, is set only by `forms:manage`, is validated against the
 * tenant's own templates when set, and is never read from a request body — the
 * submit endpoint takes answers and nothing else. The slug names one form; the
 * form names at most one template; both were chosen by the organisation. An
 * anonymous caller's entire influence over routing is "did I submit this form or
 * not".
 *
 * Refusing to route would have been the more cautious-looking choice and it is
 * the wrong one: the case this feature exists for — an external applicant filing
 * a request that somebody inside must approve — is a submission that MUST reach
 * an approver. A public form that collected into a table nobody is notified
 * about is the "renders fine, does nothing" failure with extra steps.
 *
 * What the tenant is exposed to is VOLUME, and volume is bounded rather than
 * argued away: the per-IP throttle below, a per-form ceiling that holds even
 * across many addresses, the platform's own pre-auth per-IP limiter
 * ({@see \Whity\Core\RateLimit\RateLimitRule::ip()}), the opt-in itself, and the
 * submission window.
 *
 * 7. AN ANONYMOUS CALLER MAY NOW UPLOAD A FILE, AND HERE IS THE ARGUMENT
 * ----------------------------------------------------------------------
 * {@see PublicFormView} used to strip `file` fields alongside `profile_ref` and
 * `ou_ref`. The three were never the same case and are no longer treated as
 * one. A person picker on a public form is a READ of the tenant's data — a
 * directory, with a membership oracle behind it. A file input reads nothing: it
 * offers no list, resolves no id against this organisation, and returns one
 * opaque reference to the caller's own bytes. There is no question about the
 * tenant it can be asked.
 *
 * `file` was stripped for a narrower and then-true reason: every upload route
 * was gated, so an anonymous caller could not produce a reference and the field
 * would have rendered above a submit button that refused them. That premise died
 * with {@see self::upload()}, and the exclusion dies with it — otherwise the
 * exact case the feature exists for (an external applicant attaching their
 * published paper to an application) is the one case it cannot serve.
 *
 * WHAT THE TENANT IS ACTUALLY EXPOSED TO IS BYTES, and bytes are bounded rather
 * than argued away — the same posture point 6 takes about volume:
 *
 *   - ceilings on the BYTES one address may store an hour and a day, and on its
 *     files that no sent form has used yet ({@see PublicUploadAllowance});
 *   - a per-address number of files that follows what the form asks for, so an
 *     honest applicant isn't stopped halfway through a question;
 *   - per-FORM hourly ceilings that hold across many addresses, so a
 *     distributed flood is bounded too;
 *   - a size ceiling of {@see FormUploadPolicy::PUBLIC_MAX_BYTES} — HALF the
 *     authenticated one;
 *   - a three-entry content-type allow-list checked against the LEADING BYTES,
 *     never the client's label;
 *   - the 256-bit slug, the opt-in that minted it, and the submission window,
 *     all of which must be live before the route does any work at all;
 *   - {@see \Whity\Core\Form\FormUploadSweeper}, which deletes anything nobody
 *     ever submitted, so an abandoned upload is a day of storage rather than a
 *     permanent one.
 *
 * AND THE REFUSAL SHAPE IS THE SAME 404. The upload route resolves the slug
 * through {@see self::resolve()} and collapses to {@see refuse()} exactly as the
 * other two do, so it cannot be asked which slugs exist either.
 *
 * 8. CSRF AND THE POST
 * ---------------------
 * {@see \Whity\Http\Middleware\CsrfGuard} requires its custom header only for
 * requests carrying an AMBIENT credential (an auth cookie) or targeting the auth
 * POSTs. An anonymous submit has no cookie and is not an auth route, so the
 * guard does not apply — and nothing here is weakened to make that true. A
 * signed-in browser that happens to post to this route is still ambient and
 * still checked, exactly as it is everywhere else.
 */
final class PublicFormsApiHandler
{
    /** WHIT-1707: set only while a form tests the guided way, so a visitor keeps their version. */
    private const VISITOR_COOKIE = 'whity_form_visitor';

    /** WHIT-2078: an answer's header after the bot check passed, sent with the next uploads. */
    private const UPLOAD_PASS_HEADER = 'X-Upload-Pass';

    /** Ninety days. */
    private const VISITOR_COOKIE_SECONDS = 7_776_000;

    /*
     * The limits live in RateLimits (publicForm*). Why they are sized as they are:
     *
     * Per address, they are defence in depth behind the slug's 256-bit entropy,
     * so they are not sized against guessing: they bound the work one address
     * can commission. Render is loose (a person reloads, leaves, comes back on a
     * phone); submit is tight because the honest use is once. Uploads cost metered
     * storage, so they are bounded in bytes as well as in number (WHIT-2078).
     *
     * Per form, across every address, they bound what a distributed flood can
     * do to the organisation that opened the form: each submission costs a
     * `documents` row, a route and an inbox entry. Keyed on the tenant
     * and form id, never the slug, so the credential that is the link is never
     * copied into the shared store.
     */

    public function __construct(
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly SubmissionIssuer $issuer,
        private readonly SharedStoreInterface $store,
        private readonly FormUploadStore $uploads,
        // WHIT-932: whether the workspace's plan removes "Built on Whity".
        // Null: the page shows it, as it always has.
        private readonly ?BrandingService $branding = null,
        // READINESS TM-20: the instance's bot check, the one booking and chat
        // use. Null (tests, a host that wires none): the trap field only.
        private readonly ?BotCheck $bot = null,
        // WHIT-1443 (AP.20): a booking's intake link. Null: no intake forms.
        private readonly ?\Whity\Core\Calendar\IntakeForms $intake = null,
        // WHIT-1546: the workspace's sign-up rules, so a form that asks people
        // to sign in can say which email addresses its workspace accepts
        // before they make an account. Null: the page names none.
        private readonly ?\Whity\Core\Signup\WorkspaceSignupSettings $signup = null,
        // WHIT-1617: whether a sign-in form asks for an email and a code.
        private readonly ?\Whity\Core\Settings\SettingsService $globalSettings = null,
        // WHIT-1707: who was given which version while a form tests the guided way.
        private readonly ?\Whity\Core\Form\GuidedRuns $guidedRuns = null,
        // WHIT-2180: whose form it is, by name. Null: the page names nobody.
        private readonly ?\Whity\Core\Branding\TenantHostRepository $workspaces = null,
        // WHIT-2078: an upload whose answer was lost, sent again. Null: every one is new.
        private readonly ?\Whity\Core\Form\UploadRetries $retries = null,
    ) {
    }

    /**
     * What the form's workspace is called on its public pages (WHIT-2180), so
     * the page can say who reads a problem reported on it. The page may stand on
     * an address the whole installation shares, whose own name is not it. Null
     * when it can't be read: the form still opens.
     */
    private function workspaceName(int $tenantId): ?string
    {
        try {
            $name = trim((string) $this->workspaces?->findNameById($tenantId));

            return $name === '' || $this->branding === null ? null : $this->branding->nameForPublicPage($tenantId, $name);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[PublicFormsApiHandler] the workspace name failed', $e);

            return null;
        }
    }

    /**
     * The booking an `intake` token stands for, when it is one for this
     * form: the customer's own link, from their booking email.
     *
     * @param array<string, mixed> $form
     * @return array{tenant_id: int, booking_id: int, contact_id: ?int, name: string, email: string, phone: string}|null
     */
    private function intakeFor(mixed $token, array $form): ?array
    {
        if ($this->intake === null || !is_string($token) || $token === '') {
            return null;
        }

        return $this->intake->resolve($token, (int) $form['tenant_id'], (int) $form['id']);
    }

    /**
     * WHIT-1546: the email domains a person signing in from this form must
     * use to join its workspace. Empty when the form needs no sign-in, when
     * the workspace takes no sign-ups, or when it takes every address. The
     * join page already shows the same list, so nothing new is disclosed;
     * domains accepted but not shown are left out here too (WHIT-1611).
     *
     * @param array<string, mixed> $form
     * @return list<string>
     */
    private function signUpDomains(array $form): array
    {
        if ($this->signup === null || ($form['public_requires_sign_in'] ?? false) !== true) {
            return [];
        }
        $settings = $this->signup->get((int) $form['tenant_id']);

        return $settings['mode'] === \Whity\Core\Signup\WorkspaceSignupSettings::MODE_OFF ? [] : $settings['allowed_domains'];
    }

    /**
     * WHIT-1616: whose join page a newcomer makes their account on. Null when
     * the form needs no sign-in or its workspace takes no sign-ups.
     *
     * @param array<string, mixed> $form
     */
    private function joinSlug(array $form): ?string
    {
        if ($this->signup === null || ($form['public_requires_sign_in'] ?? false) !== true) {
            return null;
        }

        return $this->signup->openJoinSlug((int) $form['tenant_id']);
    }

    /**
     * `GET /api/v1/public/forms/{slug}` — the form, as a stranger may see it.
     *
     * A form outside its submission window still RENDERS, with
     * `accepts_submissions: false` and the window dates beside it. That is a
     * deliberate departure from the blanket 404 above and it applies to the
     * WINDOW ONLY: somebody holding a genuine link that opens on the 1st, or a
     * poster printed in March being read in November, must be told which it is
     * rather than shown a page that says the link is wrong. The same argument
     * {@see FormsApiHandler::render()} makes about an archived form.
     *
     * It is safe to distinguish precisely because the caller had to hold a live
     * 256-bit slug to reach this branch at all: the states that could be probed
     * WITHOUT one are the states collapsed into {@see refuse()}.
     *
     * @param array<string, string> $params
     */
    public function render(Request $request, array $params): Response
    {
        $throttled = $this->throttle($request, 'render', RateLimits::publicFormRenderPerAddress());
        if ($throttled instanceof Response) {
            return $throttled;
        }

        try {
            $form = $this->resolve($params);
            if ($form === null) {
                return self::refuse();
            }

            // The ANSWERABLE fields only, and the same filter the submit path
            // applies — see PublicFormView::answerableFields(). A field a
            // stranger is not shown must not be a field their submission is
            // validated against.
            $fields = PublicFormView::answerableFields(
                $this->fields->listForForm((int) $form['tenant_id'], (int) $form['id'])
            );

            // WHIT-1443 (AP.20): from the customer's own booking link, what they
            // gave when they booked, for the page to fill in. Nothing else.
            $query = [];
            parse_str((string) (parse_url($request->getPath(), PHP_URL_QUERY) ?? ''), $query);
            $intake = $this->intakeFor($_GET['intake'] ?? $query['intake'] ?? null, $form);

            return Response::json(['data' => PublicFormView::form($form, $fields) + ($intake === null ? [] : [
                'intake' => ['name' => $intake['name'], 'email' => $intake['email'], 'phone' => $intake['phone']],
            ]) + [
                'built_on_whity' => $this->branding?->showsBuiltOnWhity((int) $form['tenant_id']) ?? true,
                // WHIT-1837: كانون الأول or ديسمبر, by the workspace's country.
                'arabic_months' => $this->branding?->arabicMonths((int) $form['tenant_id']) ?? ArabicMonths::GREGORIAN,
                // WHIT-2180: who reads a problem reported on this page.
                'workspace_name' => $this->workspaceName((int) $form['tenant_id']),
                // WHIT-1688 (beta): the guided way is offered; WHIT-1707: or being tested.
                ...($guided = GuidedMode::forPage($this->globalSettings, $form)),
                // WHIT-1710: nobody is signed in, so nothing here is about the visitor.
                'suggestions' => ($guided['guided_mode'] ? AnswerSuggestions::forPage($fields, static fn (): ?string => null, static fn (): array => []) : [])
                    ?: new \stdClass(),
                'allowed_domains' => $this->signUpDomains($form),
                'join_slug' => $this->joinSlug($form),
                'email_code' => ($form['public_requires_sign_in'] ?? false) === true
                    && \Whity\Auth\EmailSignInCodes::allowed($this->globalSettings)
                    // WHIT-2347: a code is refused until the bot check is set up.
                    && ($this->bot === null || $this->bot->isReady()),
                // The page shows the check above the send button only when
                // the submit will ask for its token.
                'bot_check' => $this->bot !== null && $this->bot->isRequired() && $this->bot->isReady()
                    ? ['provider' => $this->bot->provider(), 'site_key' => $this->bot->siteKey()]
                    : null,
            // The form is everybody's; what a booking's link fills in is one customer's.
            ]])->withHeaders(['Cache-Control' => $intake === null ? 'public, no-cache' : 'private, no-store']);
        } catch (\Throwable $e) {
            // The generic sentence, never the exception's. A public endpoint that
            // echoed a driver message would leak schema to the audience that
            // should learn least from it, and ExceptionLeakageTest refuses it
            // structurally.
            error_log('[PublicFormsApiHandler] render failed: ' . $e->getMessage());

            return Response::error('This form is temporarily unavailable', 503);
        }
    }

    /**
     * `POST /api/v1/public/forms/{slug}/uploads` — attach a file to a public
     * form, with no account.
     *
     * MULTIPART, one part named `file`, and nothing else in the body is read —
     * the same rule the submit states, and it matters more here because there is
     * no session to constrain what a body could otherwise claim. The tenant and
     * the form come from the SLUG, as they do on every route in this class.
     *
     * The ORDER of the gates is deliberate and mirrors {@see self::submit()}:
     * the per-IP throttle is counted BEFORE the slug is examined, so the
     * boundary carries no information about whether a slug was real; then the
     * 404-collapse; then the form's own state; then the trap and the bot check;
     * then the ceilings that depend on the form, which can only be counted once it
     * is known and cost nothing because reaching them required a live slug; and
     * only then are any bytes read.
     *
     * WHY THE FORM MUST ASK FOR A FILE. Without that check this is a write into
     * a tenant's storage that anybody holding ANY of that tenant's public slugs
     * can aim at ANY of its public forms. With it, the surface is exactly the
     * forms whose author asked for an attachment.
     *
     * @param array<string, string> $params
     */
    public function upload(Request $request, array $params): Response
    {
        $pass = null;
        $answer = $this->takeUpload($request, $params, $pass);

        return $pass === null ? $answer : $answer->withHeaders([self::UPLOAD_PASS_HEADER => $pass]);
    }

    /**
     * @param array<string, string> $params
     * @param string|null $newPass Set once this request's own bot-check token has passed,
     *        also when the file is then refused: the token is spent either way.
     */
    private function takeUpload(Request $request, array $params, ?string &$newPass): Response
    {
        $throttled = $this->throttle($request, 'upload', RateLimits::publicFormUploadPerAddress());
        if ($throttled instanceof Response) {
            return $throttled;
        }

        try {
            $form = $this->resolve($params);
            if ($form === null) {
                return self::refuse();
            }
            if (($form['public_requires_sign_in'] ?? false) === true) {
                return self::signInRequired();
            }

            $tenantId = (int) $form['tenant_id'];
            $formId = (int) $form['id'];

            $fields = PublicFormView::answerableFields($this->fields->listForForm($tenantId, $formId));

            if (!PublicFormLink::acceptsPublicSubmissions($form) || $fields === []) {
                // The same sentence the submit gives for the same state. An
                // upload accepted against a form that will refuse the submission
                // would spend the tenant's storage on bytes nobody can ever
                // attach to anything.
                return Response::error('This form is not accepting submissions right now', 422);
            }

            $filesAsked = FormFieldRepository::filesAsked($fields);
            if ($filesAsked === 0) {
                return Response::error('This form does not ask for a file', 422);
            }

            // #2682: run honeypot/CAPTCHA check before consuming the per-form upload ceiling.
            $botPayload = [
                'website' => is_string($_POST['website'] ?? null) ? $_POST['website'] : '',
                'bot_token' => $request->getHeader('X-Bot-Token')
                    ?? (is_string($_POST['bot_token'] ?? null) ? $_POST['bot_token'] : ''),
            ];
            // WHIT-2078: a bot-check token works once, and one question can ask for
            // twenty files. The first upload that passes gets a pass for the rest.
            $passes = RateLimits::publicFormUploadPerAddressAndForm($filesAsked);
            $hasPass = $this->uploadPass($request, $passes, $tenantId, $formId);
            $notAPerson = $this->botRefusal($request, $botPayload, $hasPass);
            if ($notAPerson instanceof Response) {
                return $notAPerson;
            }
            if (!$hasPass && $this->bot !== null && $this->bot->isRequired()) {
                $newPass = $this->newUploadPass($passes, $tenantId, $formId);
            }

            $allowance = $this->allowance($request, $tenantId, $formId, $filesAsked);
            $ceiling = $allowance->tryOne();
            if ($ceiling instanceof Response) {
                return $ceiling;
            }

            $part = UploadedFilePart::read($request, 'file');

            // The PUBLIC ceiling — half the authenticated one. See
            // FormUploadPolicy for why the two differ.
            $contentType = FormUploadPolicy::assertAcceptable(
                $part['bytes'],
                $part['media_type'],
                FormUploadPolicy::PUBLIC_MAX_BYTES,
            );

            $stored = $this->retries?->earlier($request, $tenantId, $formId, null, $part['bytes']);
            if ($stored === null) {
                $size = strlen($part['bytes']);
                $full = $allowance->keep($size);
                if ($full instanceof Response) {
                    return $full;
                }
                try {
                    $stored = $this->uploads->put(
                        $tenantId,
                        $formId,
                        $part['bytes'],
                        $contentType,
                        $part['filename'],
                        // NO UPLOADER, for the reason point 5 gives about the submitter:
                        // null rather than a sentinel profile. The claim at submit time
                        // compares null to null, so an anonymous upload can only be
                        // spent by an anonymous submission — a signed-in member cannot
                        // adopt one, and vice versa.
                        null,
                    );
                } catch (\Throwable $e) {
                    $allowance->giveBack($size);
                    throw $e;
                }
                $this->retries?->remember($request, $tenantId, $formId, null, $stored['id']);
            }

            return Response::json([
                'data' => [
                    'reference'       => $stored['storage_key'],
                    'filename'        => $stored['filename'],
                    'content_type'    => $stored['content_type'],
                    'byte_size'       => $stored['byte_size'],
                    'checksum_sha256' => $stored['checksum_sha256'],
                ],
            ], 201);
        } catch (UploadedFilePartException $e) {
            error_log('[PublicFormsApiHandler] upload part rejected: ' . $e->getMessage());

            return Response::error($e->clientMessage, $e->status);
        } catch (FormRejectedException $e) {
            return Response::error($e->clientMessage, 422, $e->details());
        } catch (StorageException $e) {
            error_log('[PublicFormsApiHandler] upload storage write failed: ' . $e->getMessage());

            return Response::error('The file could not be stored. Please try again.', 503);
        } catch (\Throwable $e) {
            error_log('[PublicFormsApiHandler] upload failed: ' . $e->getMessage());

            return Response::error('The file could not be uploaded. Please try again.', 503);
        }
    }

    /**
     * `POST /api/v1/public/forms/{slug}/submissions` — record an answer from
     * somebody with no account.
     *
     * The body is `{"data": {...}}` and nothing else that shapes the
     * submission is read; `website` (the trap) and `bot_token` only decide
     * whether it is taken at all ({@see self::botRefusal()}). Not
     * `submitted_by_profile_id`, not `form_version`, not `tenant_id`, not
     * `route_template_id` — the same rule {@see FormSubmissionsApiHandler::submit()}
     * states for authenticated callers, and it matters more here: a body that
     * could set any of those would let an anonymous stranger sign a declaration
     * in somebody's name or aim it at a flow the organisation did not choose.
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        $throttled = $this->throttle($request, 'submit', RateLimits::publicFormSubmitPerAddress());
        if ($throttled instanceof Response) {
            return $throttled;
        }

        try {
            $form = $this->resolve($params);
            if ($form === null) {
                return self::refuse();
            }

            // WHIT-920: this form is sent only by people who sign in, under
            // their own name, through the signed-in form page.
            if (($form['public_requires_sign_in'] ?? false) === true) {
                return self::signInRequired();
            }

            $tenantId = (int) $form['tenant_id'];
            $formId = (int) $form['id'];

            // The SAME filter the render applied, computed once and used for
            // both the gate below and the validation. Passing the full field list
            // to the issuer would validate the caller against questions they were
            // never shown, and would put a `profile_ref` answer back on the path
            // to SubmissionIssuer's existence check — the membership oracle
            // PublicFormView exists to remove.
            $fields = PublicFormView::answerableFields($this->fields->listForForm($tenantId, $formId));

            if (!PublicFormLink::acceptsPublicSubmissions($form) || $fields === []) {
                // The form is real and the caller holds its live link — they got
                // past resolve() — so this refusal says WHICH state it is in
                // rather than collapsing to the 404. Somebody who arrives the day
                // after a deadline needs to know they missed it; telling them
                // "not found" would send them looking for a broken link that is
                // not broken.
                //
                // `$fields === []` is the same third condition
                // {@see PublicFormView::form()} applies to `accepts_submissions`,
                // and it is here so the WRITE cannot disagree with the READ. A
                // form that has ended up asking a stranger nothing must refuse
                // rather than record an empty submission and report success —
                // and the sentence is the same one, because "why" is the
                // organisation's business, not this caller's.
                return Response::error('This form is not accepting submissions right now', 422);
            }

            // Before the per-form ceiling, so a flood that can't pass the
            // check can't use up the form's hour for the people who can (TM-20).
            $body = JsonBody::parsed($request);
            $notAPerson = $this->botRefusal($request, $body);
            if ($notAPerson instanceof Response) {
                return $notAPerson;
            }

            $ceiling = $this->throttleForm($tenantId, $formId);
            if ($ceiling instanceof Response) {
                return $ceiling;
            }

            $data = $body['data'] ?? [];
            if (!is_array($data)) {
                return Response::error('data must be an object of answers keyed by field key', 422);
            }

            /** @var array<string, mixed> $answers */
            $answers = [];
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $answers[$key] = $value;
                }
            }

            $result = $this->issuer->submit(
                $tenantId,
                // NO SUBMITTER. See the class docblock, point 5 — null rather
                // than a sentinel profile, and every reader of the column already
                // tolerates it.
                null,
                $form,
                $fields,
                $answers,
            );

            $submission = $result['submission'];
            // WHIT-1443 (AP.20): sent from a booking's link, it belongs to that booking and customer.
            $intake = $this->intakeFor($body['intake'] ?? null, $form);
            if ($intake !== null && is_numeric($submission['id'] ?? null)) {
                $this->intake?->attach($tenantId, (int) $submission['id'], $intake['booking_id'], $intake['contact_id']);
            }

            $this->guidedSubmitted($request, $form);
            $this->filesSent($request, $tenantId, $formId, $fields, $submission);

            return Response::json([
                // NOT the submission row. It carries `id`, `tenant_id`,
                // `form_id`, `document_id` and `form_version` — internal
                // identifiers that would hand an anonymous caller a set of
                // integers to try elsewhere, and a document id is the one that
                // would hurt. What a submitter needs is confirmation and
                // something to quote if they have to ask about it later; the
                // timestamp is that, and it is a fact about their own act.
                'data' => [
                    'received' => true,
                    'submitted_at' => $submission['submitted_at'] ?? null,
                    // Theirs to quote. It names this form's own sequence and nothing
                    // about the tenant beyond the wording the office chose to print.
                    'reference' => $submission['reference'] ?? null,
                ],
                'meta' => [
                    // Whether it actually started circulating. A form with no
                    // route template records the answers and stops there, which
                    // is a legitimate configuration — and a client that could not
                    // tell would tell the submitter their request is on its way
                    // when nothing is moving.
                    'routed' => $result['routed'],
                    // Answer keys that matched no field they were shown. Reported
                    // rather than swallowed, for the reason the authenticated path
                    // reports it — and here it also names the fields this surface
                    // deliberately does not serve, which is the honest way to say
                    // "that question was not asked of you".
                    'ignored_keys' => $result['ignored'],
                ],
            ], 201);
        } catch (FormRejectedException $e) {
            // ->clientMessage, never ->getMessage() (WC-186). These messages name
            // the person's OWN field label — "Contact number is required" — which
            // is written for whoever is looking at the form. They disclose only
            // labels the caller was already shown.
            return Response::error($e->clientMessage, 422, $e->details());
        } catch (\Throwable $e) {
            error_log('[PublicFormsApiHandler] submit failed: ' . $e->getMessage());

            return Response::error('Your submission could not be recorded. Please try again.', 503);
        }
    }

    /**
     * `POST /api/v1/public/forms/{slug}/guided-test` — which version this visitor
     * fills in while the form tests the guided way, and how far they have got
     * (WHIT-1707, {@see GuidedRunReport}).
     *
     * A visitor has no account, so a random first-party cookie keeps their version on
     * this device. Only its hash, salted with the form, is stored: it names nobody and
     * says nothing about any other form. Null when there is no test, or when too many
     * new people arrived at once; the page then draws the normal form.
     *
     * @param array<string, string> $params
     */
    public function guidedTest(Request $request, array $params): Response
    {
        $throttled = $this->throttle($request, 'guided', RateLimits::publicFormGuidedPerAddress());
        if ($throttled instanceof Response) {
            return $throttled;
        }

        try {
            $form = $this->resolve($params);
            if ($form === null) {
                return self::refuse();
            }
            if (($form['public_requires_sign_in'] ?? false) === true) {
                return self::signInRequired();
            }
            if (
                $this->guidedRuns === null
                || !PublicFormLink::acceptsPublicSubmissions($form)
                || GuidedMode::modeFor($this->globalSettings, $form) !== GuidedMode::TEST
            ) {
                return Response::json(['data' => ['version' => null]]);
            }

            $report = GuidedRunReport::from(JsonBody::parsed($request));
            if (is_string($report)) {
                return Response::error($report, 422);
            }

            $tenantId = (int) $form['tenant_id'];
            $formId = (int) $form['id'];
            $token = self::visitorToken($request);
            $run = $token === null ? null : $this->guidedRuns->find($tenantId, $formId, null, self::visitorHash($formId, $token));
            if ($run === null) {
                $ceiling = RateLimits::publicFormGuidedPerForm()->take($this->store, 'pubform:guided:form:' . $tenantId . ':' . $formId);
                if ($ceiling instanceof Response) {
                    return Response::json(['data' => ['version' => null]]);
                }
                $token ??= bin2hex(random_bytes(16));
                $run = $this->guidedRuns->open($form, null, self::visitorHash($formId, $token), null);
            }
            $sections = \Whity\Core\Form\FormRenderer::sectionsOf($this->fields->listForForm($tenantId, $formId));

            return Response::json(['data' => ['version' => $report->apply($this->guidedRuns, $run, $sections)]])->withHeaders([
                'Set-Cookie' => \Whity\Auth\CookieManager::buildCookieHeader(
                    self::VISITOR_COOKIE,
                    (string) $token,
                    self::VISITOR_COOKIE_SECONDS,
                    '/api/v1/public/forms',
                ),
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicFormsApiHandler] guided test failed', $e);

            return Response::error('This form is temporarily unavailable', 503);
        }
    }

    /**
     * Close a visitor's measurement once their form is in. It can only fail quietly:
     * the form has been sent.
     *
     * @param array<string, mixed> $form
     */
    private function guidedSubmitted(Request $request, array $form): void
    {
        $token = self::visitorToken($request);
        if ($token === null || $this->guidedRuns === null) {
            return;
        }
        try {
            $this->guidedRuns->submitted((int) $form['tenant_id'], (int) $form['id'], null, self::visitorHash((int) $form['id'], $token));
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicFormsApiHandler] guided test close failed', $e);
        }
    }

    private static function visitorToken(Request $request): ?string
    {
        $cookies = (string) ($request->getHeader('Cookie') ?? '');

        return preg_match('/(?:^|;\s*)' . self::VISITOR_COOKIE . '=([a-f0-9]{32})(?:;|$)/', $cookies, $m) === 1 ? $m[1] : null;
    }

    private static function visitorHash(int $formId, string $token): string
    {
        return hash('sha256', $formId . ':' . $token);
    }

    /** What this address may still upload to this form (WHIT-2078). */
    private function allowance(Request $request, int $tenantId, int $formId, int $filesAsked): PublicUploadAllowance
    {
        $ip = ClientIp::fromRequest($request);

        return new PublicUploadAllowance($this->store, $ip === null ? null : ClientIp::countingKey($ip), $tenantId, $formId, $filesAsked);
    }

    /**
     * The files a sent form took with it wait no longer: each once, however many
     * questions name it. Read from the stored answers, where every file was claimed.
     * It can only fail quietly: the form has been sent.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $submission
     */
    private function filesSent(Request $request, int $tenantId, int $formId, array $fields, array $submission): void
    {
        $answers = is_array($submission['data'] ?? null) ? $submission['data'] : [];
        $files = [];
        foreach ($fields as $field) {
            if ((string) ($field['field_type'] ?? '') !== FieldType::FILE) {
                continue;
            }
            foreach ((array) ($answers[(string) $field['field_key']] ?? []) as $reference) {
                if (is_string($reference) && $reference !== '') {
                    $files[$reference] = true;
                }
            }
        }
        try {
            $this->allowance($request, $tenantId, $formId, 0)->sent(count($files));
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicFormsApiHandler] counting sent files failed', $e);
        }
    }

    /**
     * Whether this upload carries a pass of ours for this form with uses
     * left: as many as one address may upload there. Counted here, so it can't be
     * used without end.
     */
    private function uploadPass(Request $request, RateLimitRule $uses, int $tenantId, int $formId): bool
    {
        $pass = (string) ($request->getHeader(self::UPLOAD_PASS_HEADER) ?? '');
        if (preg_match('/^[a-f0-9]{64}$/D', $pass) !== 1) {
            return false;
        }
        $key = self::uploadPassKey($pass, $tenantId, $formId);

        return $this->store->count($key) > 0 && $uses->take($this->store, $key) === null;
    }

    private function newUploadPass(RateLimitRule $uses, int $tenantId, int $formId): string
    {
        $pass = bin2hex(random_bytes(32));
        $uses->record($this->store, self::uploadPassKey($pass, $tenantId, $formId));

        return $pass;
    }

    private static function uploadPassKey(string $pass, int $tenantId, int $formId): string
    {
        return 'pubform:upload:pass:' . hash('sha256', $tenantId . ':' . $formId . ':' . $pass);
    }

    /**
     * Slug → form, or null for every reason there is no publicly-served form
     * behind it.
     *
     * THE ONLY PLACE EITHER HANDLER OBTAINS A TENANT. One function, so a second
     * path cannot be written that resolves it from somewhere else, and so the
     * shape check, the lookup and the public gate are applied in one order that
     * cannot vary between the two endpoints.
     *
     * The tenant is locked into {@see TenantContext} on success — see the class
     * docblock, point 1. It is safe to lock here because the public-route
     * exemption means the middleware never resolved (and therefore never locked)
     * anything, and {@see \Whity\Http\HttpKernel} resets the context at the start
     * of every request.
     *
     * @param array<string, string> $params
     * @return array<string, mixed>|null
     */
    private function resolve(array $params): ?array
    {
        $slug = PublicFormLink::address($params['slug'] ?? '');
        if ($slug === null) {
            return null;
        }

        $form = $this->forms->findByPublicSlug($slug);
        if ($form === null || !PublicFormLink::servesPublicly($form)) {
            return null;
        }

        TenantContext::setTenantId((int) $form['tenant_id']);

        return $form;
    }

    /**
     * THE one refusal, for every way there is nothing here.
     *
     * Written as a single function so the several ways to say "no" cannot drift
     * into several slightly different bodies — which is how an oracle appears in
     * code that was written not to be one. The sentence names no organisation, no
     * form and no reason.
     */
    /** WHIT-920: the visitor must sign in and use the signed-in form page. */
    private static function signInRequired(): Response
    {
        return Response::error('Sign in to send this form', 401, ['reason' => 'sign_in_required']);
    }

    /**
     * Whether this submission comes from a person (READINESS TM-20).
     *
     * People never see the `website` field, so anything in it is a bot. When
     * the instance has a bot check set up, the submission must also carry a
     * token the provider confirms; a provider chosen but not fully set up
     * refuses rather than skips (#2203). With no provider chosen at all the
     * form keeps working on the trap alone, as forms always have: refusing
     * there would close every form on an instance that never set one up.
     *
     * @param array<string, mixed> $body
     */
    private function botRefusal(Request $request, array $body, bool $alreadyPassed = false): ?Response
    {
        $trap = $body['website'] ?? '';
        if (!is_string($trap) || $trap !== '') {
            return Response::error('We could not take this form. Please try again.', 422);
        }
        if ($alreadyPassed || $this->bot === null || !$this->bot->isRequired()) {
            return null;
        }
        if (!$this->bot->isReady()) {
            return Response::error('This form is temporarily unavailable', 503);
        }
        $verdict = $this->bot->verify(is_string($body['bot_token'] ?? null) ? $body['bot_token'] : '', ClientIp::fromRequest($request));
        if ($verdict === BotCheck::UNREACHABLE) {
            return Response::error('This form is temporarily unavailable', 503);
        }
        if ($verdict !== BotCheck::PASSED) {
            return Response::error("We couldn't confirm you are a person. Try again.", 422, ['bot_token' => 'failed']);
        }

        return null;
    }

    private static function refuse(): Response
    {
        return Response::error('This form link is not valid, or is no longer open', 404);
    }

    /**
     * Per-IP ceiling, counted BEFORE the slug is examined.
     *
     * Counted first so the boundary carries no information about whether a slug
     * was real: a limiter that fired later for genuine links than for invented
     * ones would put back, in timing, exactly the distinction {@see refuse()}
     * removes from the body. Same construction as
     * {@see InvitationAcceptHandler::throttle()} and
     * {@see DocumentVerificationApiHandler::throttle()}.
     *
     * A request with no derivable client IP is NOT bucketed together here. The
     * platform's own pre-auth limiter ({@see \Whity\Core\RateLimit\RateLimitRule::ip()})
     * already fails closed on that case with a shared `unknown` bucket, and
     * duplicating the decision in two places is how the two come to disagree.
     */
    private function throttle(Request $request, string $namespace, RateLimitRule $rule): ?Response
    {
        $ip = ClientIp::fromRequest($request);
        if ($ip === null) {
            return null;
        }

        return $rule->take($this->store, 'pubform:' . $namespace . ':ip:' . ClientIp::countingKey($ip));
    }

    /**
     * Per-FORM ceiling, counted after the form is known — which is the only time
     * it CAN be counted, and costs nothing, because reaching it requires a live
     * slug.
     */
    private function throttleForm(int $tenantId, int $formId): ?Response
    {
        return RateLimits::publicFormSubmitPerForm()->take($this->store, 'pubform:submit:form:' . $tenantId . ':' . $formId);
    }
}
