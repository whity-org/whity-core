<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormStatus;
use Whity\Core\Form\FormUploadPolicy;
use Whity\Core\Form\FormUploadStore;
use Whity\Core\Form\PublicFormView;
use Whity\Core\Form\SubmissionIssuer;

/**
 * Applying to a platform (WHIT-1519, design section 45 §4.2): the questions of
 * the platform's own form, then those plugins ask, sent together by a person
 * who is signed in to the workspace that wants to sell.
 *
 * The form is the OWNER's and so are its answers. It is read through
 * {@see PublicFormView}, as a stranger would, so a question that offers the
 * owner's people or units is not asked here.
 */
final class PlatformSignup
{
    /** @param \Closure(int): list<PlatformPart> $plugins those on in a workspace */
    public function __construct(
        private readonly Platforms $platforms,
        private readonly PlatformMembership $membership,
        private readonly VendorLifecycle $lifecycle,
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly SubmissionIssuer $issuer,
        private readonly FormUploadStore $uploads,
        private readonly \Closure $plugins,
    ) {
    }

    /**
     * What a person at this platform's sign-up sees: what is asked, and whether
     * their workspace can apply.
     *
     * @return array{can_apply: bool, why_not: array{code: string, message: string}|null, form: array<string, mixed>|null, questions: list<array<string, mixed>>}
     */
    public function view(int $ownerTenantId, int $tenantId): array
    {
        $platform = $this->live($ownerTenantId);
        $why = null;
        $form = null;
        try {
            $this->membership->mayApply($ownerTenantId, $tenantId);
            $form = $this->form($platform);
        } catch (PlatformRejectedException $e) {
            $code = $e->status === 404 ? 'not_open' : $e->extra['code'] ?? 'not_open';
            $why = ['code' => is_string($code) ? $code : 'not_open', 'message' => $e->clientMessage];
        }

        $questions = $why === null ? $this->questions($ownerTenantId) : [];

        return [
            'can_apply' => $why === null,
            'why_not' => $why,
            // This page isn't the form's own public link, so whether that is open says nothing here.
            'form' => $form === null ? null : array_intersect_key(
                PublicFormView::form($form['form'], $form['fields']),
                array_flip(['name', 'description', 'description_i18n', 'title', 'fields', 'sections'])
            ),
            'questions' => array_map(PlatformPart::present(...), array_keys($questions), $questions),
        ];
    }

    /**
     * Send the answers and apply. Everything that can be refused whatever was
     * answered is refused before the answers are kept. Two people of one workspace
     * applying at the same moment can still leave the second one's answers behind,
     * with no application to them.
     *
     * @param array<string, mixed> $body `data`: answers to the form; `answers`: to plugins' questions
     */
    public function apply(int $ownerTenantId, int $tenantId, int $profileId, array $body): void
    {
        $platform = $this->live($ownerTenantId);
        $this->membership->mayApply($ownerTenantId, $tenantId);
        $answers = PlatformPart::answers($this->questions($ownerTenantId), $body['answers'] ?? null, 'answers');
        PlatformMembership::encodedAnswers($answers);
        $form = $this->form($platform);
        $submission = null;
        if ($form !== null) {
            $data = $body['data'] ?? [];
            if (!is_array($data)) {
                throw PlatformRejectedException::field('data', 'data is an object of answers by field');
            }
            /** @var array<string, mixed> $given */
            $given = array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY);
            try {
                $sent = InWorkspace::run($ownerTenantId, fn (): array => $this->issuer->submit($ownerTenantId, $profileId, $form['form'], $form['fields'], $given));
            } catch (FormRejectedException $e) {
                throw new PlatformRejectedException($e->clientMessage, 422, $e->details());
            }
            $submission = (int) $sent['submission']['id'];
        }
        $this->lifecycle->apply($ownerTenantId, $tenantId, $profileId, $answers, $submission);
    }

    /** How many files the platform's own form takes, 0 when it asks for none. */
    public function filesAsked(int $ownerTenantId): int
    {
        return \Whity\Core\Form\FormFieldRepository::filesAsked($this->form($this->live($ownerTenantId))['fields'] ?? []);
    }

    /**
     * Keep a file for a question of the form that asks for one.
     *
     * @param array{bytes: string, media_type: ?string, filename: ?string} $file
     * @return array{reference: string, filename: ?string, content_type: string, byte_size: int}
     */
    public function upload(int $ownerTenantId, int $tenantId, int $profileId, array $file): array
    {
        $platform = $this->live($ownerTenantId);
        $this->membership->mayApply($ownerTenantId, $tenantId);
        $form = $this->form($platform);
        if ($form === null || !in_array(FieldType::FILE, array_column($form['fields'], 'field_type'), true)) {
            throw new PlatformRejectedException('This platform does not ask for a file', extra: ['code' => 'no_file']);
        }
        try {
            $type = FormUploadPolicy::assertAcceptable($file['bytes'], $file['media_type'], FormUploadPolicy::PUBLIC_MAX_BYTES);
        } catch (FormRejectedException $e) {
            throw new PlatformRejectedException($e->clientMessage, 422, $e->details());
        }
        $kept = $this->uploads->put($ownerTenantId, (int) $form['form']['id'], $file['bytes'], $type, $file['filename'], $profileId);

        return ['reference' => $kept['storage_key'], 'filename' => $kept['filename'], 'content_type' => $kept['content_type'], 'byte_size' => $kept['byte_size']];
    }

    /** @return array{id: int, owner_tenant_id: int, signup_form_id: ?int} */
    private function live(int $ownerTenantId): array
    {
        return $this->platforms->live($ownerTenantId) ?? throw PlatformRejectedException::notFound('Platform');
    }

    /** @return array<string, \Whity\Sdk\Platform\PlatformField> */
    private function questions(int $ownerTenantId): array
    {
        return array_merge(...array_map(static fn (PlatformPart $p): array => $p->questions, ($this->plugins)($ownerTenantId)));
    }

    /**
     * The platform's own form, null when it has none. One that was closed since
     * means nobody can apply: the owner asked for those answers.
     *
     * @param array{id: int, owner_tenant_id: int, signup_form_id: ?int} $platform
     * @return array{form: array<string, mixed>, fields: list<array<string, mixed>>}|null
     */
    private function form(array $platform): ?array
    {
        if ($platform['signup_form_id'] === null) {
            return null;
        }
        $form = $this->forms->find($platform['owner_tenant_id'], $platform['signup_form_id']);
        if ($form === null || !FormStatus::acceptsSubmissions((string) $form['status'])) {
            throw PlatformRejectedException::conflict('not_open', 'This platform is not taking applications right now.');
        }

        return ['form' => $form, 'fields' => PublicFormView::answerableFields($this->fields->listForForm($platform['owner_tenant_id'], $platform['signup_form_id']))];
    }
}
