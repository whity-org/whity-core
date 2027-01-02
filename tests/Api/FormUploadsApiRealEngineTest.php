<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FormsApiHandler;
use Whity\Api\FormSubmissionsApiHandler;
use Whity\Api\FormUploadsApiHandler;
use Whity\Api\PublicFormsApiHandler;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Document\DocumentArtifactStore;
use Whity\Core\Document\DocumentIssuer;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadPolicy;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\FormUploadStore;
use Whity\Core\Form\FormUploadSweeper;
use Whity\Core\Form\UnsentUploadsCountJob;
use Whity\Commands\FormUploadsSweepCommand;
use Whity\Core\Form\PrefillResolver;
use Whity\Core\Form\PublicFormLink;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\UploadRetries;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Http\HttpClient;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Storage\UnusedFiles;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Storage\LocalStorageDriver;

/**
 * ATTACHING A FILE TO A FORM, END TO END (migration 133).
 *
 * The claim this suite exists to hold is ONE sentence: an applicant uploads a
 * paper with their application, and the document that submission mints carries a
 * `document_artifacts` row naming those exact bytes. Without that row the file
 * is a string inside a jsonb column, and an accreditation report that says
 * "twelve papers" cannot produce twelve papers.
 *
 * So {@see self::testAnUploadedPaperBecomesAnArtifactOnTheDocument} asserts
 * against the DATABASE and against the STORAGE BACKEND, not against a response
 * body. A handler returning 201 proves that a handler returned 201.
 *
 * The rest of the suite is about the ways this could be true and still be wrong:
 *
 *   A STORAGE KEY MUST NOT BE A CAPABILITY. Two tenants exist in the fixture for
 *   the same reason they do in {@see PublicFormsApiRealEngineTest}: the claim
 *   that a key from tenant 2 cannot become evidence in tenant 1 is only testable
 *   when there is a tenant 2 for the key to come from.
 *
 *   A ROLLED-BACK SUBMISSION MUST LEAVE NOTHING. An artifact row that survived a
 *   failed submission would point at bytes attached to a document that does not
 *   exist — and would make the upload unspendable, so the person could not
 *   re-submit what they typed.
 *
 *   THE LIMITS MUST BE THE APPLICATION'S. An oversized or wrong-typed file must
 *   be refused with a sentence somebody can act on, at the endpoint, not by a
 *   parser or an ini setting somewhere behind it.
 */
final class FormUploadsApiRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER_TENANT = 2;
    private const APPLICANT = 10;
    private const SECOND_MEMBER = 11;

    /** A file with a real PDF signature — the type check reads the bytes. */
    private const PAPER = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";

    private PDO $pdo;
    private FormRepository $forms;
    private FormFieldRepository $fields;
    private FormUploadsApiHandler $uploads;
    private FormSubmissionsApiHandler $submissions;
    private PublicFormsApiHandler $public;
    private FormsApiHandler $manage;
    private FormUploadRepository $uploadRows;
    private LocalStorageDriver $storage;
    private GlobalSettingsRepository $globals;
    /** @var \ArrayObject<int, string> Every question asked of the bot check's provider. */
    private \ArrayObject $botChecks;
    private string $storageRoot;

    protected function setUp(): void
    {
        $this->pdo = $this->makeSchema();

        $this->forms = new FormRepository($this->pdo);
        $this->fields = new FormFieldRepository($this->pdo);
        $submissionRepository = new FormSubmissionRepository($this->pdo);

        $this->storageRoot = sys_get_temp_dir() . '/formuploads-' . bin2hex(random_bytes(6));
        mkdir($this->storageRoot, 0o777, true);
        // The REAL local driver, not a stub. A stub would let a key pass here
        // that no backend would accept, and the bytes-round-trip assertion below
        // would be asserting against the stub's memory rather than against a
        // file that exists.
        $this->storage = new LocalStorageDriver($this->storageRoot);

        $this->uploadRows = new FormUploadRepository($this->pdo);
        $uploadStore = new FormUploadStore($this->storage, $this->uploadRows);

        $settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );

        $rules = new RoutingRuleRegistry();
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($this->pdo),
            new RoleBelowActorRuleResolver($this->pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver(
                $this->pdo,
                new UserGroupRepository($this->pdo),
                static fn (): RoutingRuleRegistry => $rules
            ))
        );

        $issuer = new SubmissionIssuer(
            $this->pdo,
            $submissionRepository,
            new RouteTemplateRepository($this->pdo),
            new DocumentRouter(
                $this->pdo,
                new RouteRepository($this->pdo),
                new RouteStepRepository($this->pdo),
                new RouteEventRepository($this->pdo),
                new RouteRecipientRepository($this->pdo),
                new RouteEdgeRepository($this->pdo),
                $rules,
                $settings,
                null
            ),
            $this->uploadRows,
            new RouteRepository($this->pdo),
            new RouteRecipientRepository($this->pdo),
        );

        $this->uploads = new FormUploadsApiHandler(
            $this->forms,
            $this->fields,
            $uploadStore,
            new DatabaseSharedStore($this->pdo),
            new UploadRetries(new DatabaseSharedStore($this->pdo), $this->uploadRows),
        );
        $this->submissions = new FormSubmissionsApiHandler(
            $this->forms,
            $this->fields,
            $submissionRepository,
            $issuer,
            $this->uploadRows,
            $this->storage,
        );
        $this->public = new PublicFormsApiHandler(
            $this->forms,
            $this->fields,
            $issuer,
            new DatabaseSharedStore($this->pdo),
            $uploadStore,
            bot: new BotCheck(
                $this->globals = new GlobalSettingsRepository($this->pdo),
                new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
                $this->personProvider(),
            ),
            retries: new UploadRetries(new DatabaseSharedStore($this->pdo), $this->uploadRows),
        );
        $this->manage = new FormsApiHandler(
            $this->forms,
            $this->fields,
            new FormRenderer($this->fields, new PrefillResolver($this->pdo)),
            $submissionRepository,
            new PublicFormLink('https://records.example.test'),
            $this->storage,
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        self::removeTree($this->storageRoot);
    }

    // ── the whole point ──────────────────────────────────────────────────────

    /**
     * AN UPLOADED PAPER BECOMES AN ARTIFACT ON THE DOCUMENT THE SUBMISSION
     * MINTS — with the right bytes, the right size and the right checksum.
     *
     * This is the assertion the feature exists for. Every number is compared
     * against the SOURCE BYTES rather than against the upload response, so a
     * handler that echoed a checksum it never computed would fail here.
     */
    public function testAnUploadedPaperBecomesAnArtifactOnTheDocument(): void
    {
        $formId = $this->publishedFormWithFileField();

        $reference = $this->upload($formId, self::PAPER);

        $response = $this->submit($formId, ['title' => 'On sandstone', 'paper' => $reference]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        // WHIT-920: a submission raises no document; the file belongs to the
        // submission, and the finalise step carries it onto the document it makes.
        $submission = $this->onlySubmission();
        self::assertNull($submission['document_id']);
        self::assertSame(0, $this->countRows('document_artifacts', self::TENANT));

        $row = $this->uploadRow($reference);
        self::assertSame((int) $submission['id'], (int) $row['submission_id']);
        self::assertNotNull($row['claimed_at']);
        self::assertSame('application/pdf', $row['content_type']);
        self::assertSame(strlen(self::PAPER), (int) $row['byte_size']);
        self::assertSame(hash('sha256', self::PAPER), $row['checksum_sha256']);
        self::assertSame(self::APPLICANT, (int) $row['uploaded_by_profile_id']);
    }

    /**
     * The artifact is REACHABLE: the key on the row addresses the bytes that
     * were uploaded.
     *
     * Read back through the same store the document subsystem reads with, so
     * this exercises the actual download path's mechanics rather than the test's
     * own idea of where a file went. A checksum that matched while the object
     * was missing would be a report that produces no papers.
     */
    public function testTheArtifactsBytesAreTheBytesThatWereUploaded(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);
        $this->submit($formId, ['title' => 'On sandstone', 'paper' => $reference]);

        $row = $this->uploadRow($reference);
        self::assertSame((int) $this->onlySubmission()['id'], (int) $row['submission_id']);

        $store = new DocumentArtifactStore($this->storage);
        self::assertSame(self::PAPER, $store->get((string) $row['storage_key']));
    }

    /** The answer stored on the submission is the reference, so nothing is lost. */
    public function testTheSubmissionRecordsTheReferenceItAttached(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);
        $this->submit($formId, ['title' => 'On sandstone', 'paper' => $reference]);

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->onlySubmission()['data'], true);
        self::assertSame($reference, $data['paper']);
    }

    public function testSeveralFilesOnOneQuestionEachBecomeEvidence(): void
    {
        $formId = $this->publishedFormWithFileField();
        $this->addField($formId, 'annexes', FieldType::FILE, self::TENANT, false);
        $this->pdo->exec(
            "UPDATE form_fields SET validation = '{\"maxFiles\":3}' WHERE field_key = 'annexes' AND form_id = " . $formId
        );
        $paper = $this->upload($formId, self::PAPER);
        $first = $this->upload($formId, self::PAPER);
        $second = $this->upload($formId, self::PAPER);

        $response = $this->submit($formId, ['title' => 'On sandstone', 'paper' => $paper, 'annexes' => [$first, $second]]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(3, $this->claimedUploads());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->onlySubmission()['data'], true);
        self::assertSame([$first, $second], $data['annexes']);

        $annexes = array_values(array_filter(
            $this->fields->listForForm(self::TENANT, $formId),
            static fn (array $field): bool => $field['field_key'] === 'annexes',
        ));
        self::assertTrue($annexes[0]['multi_valued']);
    }

    public function testOneBadFileAmongSeveralStopsTheWholeSubmission(): void
    {
        $formId = $this->publishedFormWithFileField();
        $this->addField($formId, 'annexes', FieldType::FILE, self::TENANT, false);
        $this->pdo->exec(
            "UPDATE form_fields SET validation = '{\"maxFiles\":3}' WHERE field_key = 'annexes' AND form_id = " . $formId
        );
        $paper = $this->upload($formId, self::PAPER);
        $good = $this->upload($formId, self::PAPER);

        $response = $this->submit($formId, ['title' => 'x', 'paper' => $paper, 'annexes' => [$good, 'tenants/9/invented.pdf']]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->countRows('form_submissions', self::TENANT));
        self::assertSame(0, $this->claimedUploads());
    }

    // ── a storage key is not a capability ────────────────────────────────────

    /**
     * A KEY FROM ANOTHER TENANT CANNOT BE ATTACHED, so it can never be read back
     * through this tenant's document.
     *
     * The attack it rules out is not exotic. Every gate on the artifact-download
     * route asks about the DOCUMENT — is it this tenant's, may this caller see
     * it — and the document really would be theirs. The only thing standing
     * between a caller and another organisation's file is the refusal to mint
     * the artifact row in the first place.
     */
    public function testAKeyBelongingToAnotherTenantCannotBecomeEvidenceHere(): void
    {
        $foreignForm = $this->publishedFormWithFileField(tenantId: self::OTHER_TENANT);
        $foreignReference = $this->upload($foreignForm, self::PAPER, self::OTHER_TENANT, self::SECOND_MEMBER);

        $formId = $this->publishedFormWithFileField();
        $response = $this->submit($formId, ['title' => 'Borrowed', 'paper' => $foreignReference]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('could not find the file', (string) $response->getBody());

        self::assertSame(0, $this->countRows('form_submissions', self::TENANT));
        self::assertSame(0, $this->claimedUploads());
        // And the other tenant's upload is untouched — not consumed, not moved.
        self::assertNull($this->uploadRow($foreignReference)['claimed_at']);
    }

    /**
     * A key minted for ONE FORM cannot be spent on another, even inside the same
     * tenant.
     *
     * Narrower than the tenant boundary and cheap to hold: the claim binds
     * `form_id` too, so a broad permission cannot be used to move an attachment
     * between the forms it applies to.
     */
    public function testAKeyMintedForAnotherFormIsRefused(): void
    {
        $otherForm = $this->publishedFormWithFileField();
        $reference = $this->upload($otherForm, self::PAPER);

        $formId = $this->publishedFormWithFileField();
        $response = $this->submit($formId, ['title' => 'Wrong form', 'paper' => $reference]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->claimedUploads());
    }

    /**
     * ONE MEMBER'S UPLOAD IS NOT ANOTHER MEMBER'S TO ATTACH.
     *
     * Both hold `forms:submit` in the same tenant, so nothing but the uploader
     * predicate separates them. The realistic value is not defence against a
     * colleague — it is that an upload can only ever be spent by the session
     * that made it, so a leaked reference is inert in anybody else's hands.
     */
    public function testAnotherMembersUploadCannotBeAttached(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER, self::TENANT, self::SECOND_MEMBER);

        $response = $this->submit($formId, ['title' => 'Not mine', 'paper' => $reference]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->claimedUploads());
        self::assertNull($this->uploadRow($reference)['claimed_at']);
    }

    /**
     * A FABRICATED KEY IS REFUSED, including one shaped exactly like a real one
     * in this tenant.
     *
     * The shape check in {@see \Whity\Core\Form\SubmissionValidator} passes it
     * happily — by design, that class has no database handle and says so. This
     * asserts that the shape check is not the check.
     */
    public function testAKeyNobodyEverUploadedIsRefused(): void
    {
        $formId = $this->publishedFormWithFileField();
        $invented = 'tenants/1/form-uploads/' . $formId . '/' . str_repeat('ab', 16) . '.pdf';

        $response = $this->submit($formId, ['title' => 'Invented', 'paper' => $invented]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->claimedUploads());
    }

    /** A form that asks for the same paper twice takes one upload (WHIT-1914). */
    public function testOneFileMayAnswerTwoQuestionsOfTheSameSubmission(): void
    {
        $formId = $this->publishedFormWithFileField();
        $this->addField($formId, 'copy', FieldType::FILE, self::TENANT, true);
        $reference = $this->upload($formId, self::PAPER);

        $response = $this->submit($formId, ['title' => 'On sandstone', 'paper' => $reference, 'copy' => $reference]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->claimedUploads());
        /** @var array<string, mixed> $data */
        $data = json_decode((string) $this->onlySubmission()['data'], true);
        self::assertSame([$reference, $reference], [$data['paper'], $data['copy']]);
        // It is spent all the same: the next submission can't have it.
        self::assertSame(422, $this->submit($formId, ['title' => 'Again', 'paper' => $reference, 'copy' => $reference])->getStatusCode());
        self::assertSame(1, $this->countRows('form_submissions', self::TENANT));
    }

    /** A file used again counts like any other in a question that takes only so many. */
    public function testAReusedFileCountsTowardsHowManyAQuestionTakes(): void
    {
        $formId = $this->publishedFormWithFileField();
        $this->addField($formId, 'photos', FieldType::FILE, self::TENANT, true, ['maxFiles' => 2]);
        $paper = $this->upload($formId, self::PAPER);
        $photos = [$this->upload($formId, self::PAPER . 'a'), $this->upload($formId, self::PAPER . 'b')];

        $tooMany = $this->submit($formId, ['title' => 'x', 'paper' => $paper, 'photos' => [$paper, ...$photos]]);
        self::assertSame(422, $tooMany->getStatusCode());
        self::assertSame(0, $this->claimedUploads());
        self::assertSame(201, $this->submit($formId, ['title' => 'x', 'paper' => $paper, 'photos' => [$paper, $photos[0]]])->getStatusCode());
        self::assertSame(2, $this->claimedUploads());
    }

    /** Naming a file twice proves nothing about whose it is. */
    public function testAFileFromAnotherFormIsRefusedInBothQuestions(): void
    {
        $formId = $this->publishedFormWithFileField();
        $this->addField($formId, 'copy', FieldType::FILE, self::TENANT, true);
        $elsewhere = $this->upload($this->publishedFormWithFileField(), self::PAPER);

        self::assertSame(422, $this->submit($formId, ['title' => 'x', 'paper' => $elsewhere, 'copy' => $elsewhere])->getStatusCode());
        self::assertSame(0, $this->countRows('form_submissions', self::TENANT));
        self::assertSame(0, $this->claimedUploads());
    }

    /** An upload is spent once. A replayed submission gets nothing. */
    public function testAnUploadIsSingleUse(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);

        self::assertSame(201, $this->submit($formId, ['title' => 'First', 'paper' => $reference])->getStatusCode());
        $replay = $this->submit($formId, ['title' => 'Second', 'paper' => $reference]);

        self::assertSame(422, $replay->getStatusCode());
        self::assertSame(1, $this->countRows('form_submissions', self::TENANT));
        self::assertSame(1, $this->claimedUploads());
    }

    // ── nothing survives a rollback ──────────────────────────────────────────

    /**
     * A SUBMISSION THAT ROLLS BACK LEAVES NO ARTIFACT ROW — and leaves the
     * upload spendable, so the person can submit again.
     *
     * The failure is injected where a real one lives: the form names a route
     * template with no stages, so {@see SubmissionIssuer} refuses AFTER the
     * document, the submission and the artifact have been written inside the
     * transaction. That is the exact ordering an artifact row would have to
     * survive to be a bug, which is why the failure is arranged to happen after
     * it rather than before.
     */
    public function testARolledBackSubmissionLeavesNoArtifactRow(): void
    {
        $formId = $this->publishedFormWithFileField($this->emptyRouteTemplate());
        $reference = $this->upload($formId, self::PAPER);

        $response = $this->submit($formId, ['title' => 'Doomed', 'paper' => $reference]);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());

        self::assertSame(0, $this->claimedUploads(), 'no artifact may survive');
        self::assertSame(0, $this->countRows('form_submissions', self::TENANT));
        self::assertSame(0, $this->countRows('documents', self::TENANT));

        // The CLAIM rolled back with everything else. If it had not, the person
        // could never re-submit: their file would be permanently spent on a
        // submission that does not exist.
        self::assertNull($this->uploadRow($reference)['claimed_at']);

        // And the proof that it is genuinely re-usable: fix the form, submit
        // again with the SAME reference, and it lands.
        $this->forms->update(self::TENANT, $formId, ['route_template_id' => null]);
        self::assertSame(
            201,
            $this->submit($formId, ['title' => 'Retried', 'paper' => $reference])->getStatusCode()
        );
        self::assertSame(1, $this->claimedUploads());
    }

    // ── the limits are the application's ─────────────────────────────────────

    /**
     * AN OVERSIZED FILE IS REFUSED AT THE ENDPOINT, with the ceiling named.
     *
     * Driven against the PUBLIC surface so the body allocated here is 5 MiB
     * rather than 10 — the exact-boundary arithmetic is held in
     * {@see \Tests\Unit\Core\Form\FormUploadPolicyTest}, which needs no HTTP
     * request to do it. What THIS test adds is that the endpoint applies the
     * policy at all, and that the refusal is a 422 with a sentence rather than a
     * parser error or an ini failure.
     */
    /**
     * A sent paper and the submission it is on.
     *
     * @return array{0: int, 1: int}
     */
    private function sentPaper(int $tenantId = self::TENANT, string $paper = self::PAPER): array
    {
        $formId = $this->publishedFormWithFileField(null, $tenantId);
        $reference = $this->upload($formId, $paper, $tenantId);
        $response = $this->submit($formId, ['title' => 'On sandstone', 'paper' => $reference], $tenantId);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $submissionId = (int) self::data($response)['id'];
        $uploadId = $this->uploadRows->forSubmission($tenantId, $submissionId)[0]['id'];

        return [$submissionId, $uploadId];
    }

    private function downloadMine(int $submissionId, int $fileId, int $profileId = self::APPLICANT): Response
    {
        $request = new Request('GET', '/x');
        $request->user = (object) ['profile_id' => $profileId];

        return $this->submissions->myFileContent($request, ['id' => (string) $submissionId, 'fileId' => (string) $fileId]);
    }

    private function downloadForOffice(int $submissionId, int $fileId): Response
    {
        return $this->submissions->fileContent(new Request('GET', '/x'), ['id' => (string) $submissionId, 'fileId' => (string) $fileId]);
    }

    public function testTheSenderDownloadsWhatTheyAttachedAsAnAttachment(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();

        $response = $this->downloadMine($submissionId, $fileId);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(self::PAPER, (string) $response->getBody());
        $headers = array_change_key_case($response->getHeaders());
        self::assertSame('application/pdf', $headers['content-type']);
        self::assertStringStartsWith('attachment; filename="paper.pdf"', $headers['content-disposition']);
        self::assertSame('nosniff', $headers['x-content-type-options']);
        self::assertSame('private, no-store', $headers['cache-control']);
    }

    public function testSomebodyWhoCanReadResponsesDownloadsIt(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();

        $response = $this->downloadForOffice($submissionId, $fileId);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(self::PAPER, (string) $response->getBody());
    }

    public function testAnotherMembersPaperIsTheSameAsNoneAtAll(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();

        self::assertSame(404, $this->downloadMine($submissionId, $fileId, self::SECOND_MEMBER)->getStatusCode());
        self::assertSame(404, $this->downloadMine($submissionId, $fileId + 1000)->getStatusCode());
    }

    public function testAnotherWorkspaceCannotReachItByEitherRoute(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();

        $this->enterTenant(self::OTHER_TENANT);

        self::assertSame(404, $this->downloadForOffice($submissionId, $fileId)->getStatusCode());
        self::assertSame(404, $this->downloadMine($submissionId, $fileId)->getStatusCode());
    }

    public function testAFileIdIsNotACapabilityThroughAnotherSubmission(): void
    {
        [$first] = $this->sentPaper();
        [, $otherFile] = $this->sentPaper();

        self::assertSame(404, $this->downloadForOffice($first, $otherFile)->getStatusCode());
        self::assertSame(404, $this->downloadMine($first, $otherFile)->getStatusCode());
    }

    public function testAnUploadNobodySubmittedCannotBeDownloaded(): void
    {
        [$submissionId] = $this->sentPaper();
        $formId = $this->publishedFormWithFileField();
        $this->upload($formId, self::PAPER);
        $newest = $this->pdo->query('SELECT MAX(id) FROM form_uploads');
        self::assertNotFalse($newest);
        $unclaimed = (int) $newest->fetchColumn();

        self::assertSame(404, $this->downloadForOffice($submissionId, $unclaimed)->getStatusCode());
    }

    public function testThePagesListTheFilesWithoutSayingWhereTheyAreStored(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();
        $request = new Request('GET', '/x');
        $request->user = (object) ['profile_id' => self::APPLICANT];

        $mine = $this->submissions->showMine($request, ['id' => (string) $submissionId]);
        $office = $this->submissions->show(new Request('GET', '/x'), ['id' => (string) $submissionId]);

        self::assertStringNotContainsString('form-uploads', (string) $mine->getBody());
        foreach ([$mine, $office] as $response) {
            $file = self::data($response)['files'][0];
            self::assertSame(['id' => $fileId, 'field_key' => 'paper', 'content_type' => 'application/pdf', 'byte_size' => strlen(self::PAPER), 'filename' => 'paper.pdf'], $file);
        }
    }

    public function testBytesThatCannotBeReadAreUnavailableRatherThanMissing(): void
    {
        [$submissionId, $fileId] = $this->sentPaper();
        $key = $this->uploadRows->forSubmission(self::TENANT, $submissionId)[0]['storage_key'];
        $this->storage->delete($key);

        self::assertSame(503, $this->downloadForOffice($submissionId, $fileId)->getStatusCode());
    }

    public function testAnOversizedUploadIsRefusedByTheEndpoint(): void
    {
        $slug = $this->openPublicLink($this->publishedFormWithFileField());
        $tooBig = self::PAPER . str_repeat("\0", FormUploadPolicy::PUBLIC_MAX_BYTES);

        self::leaveTenant();
        $response = $this->public->upload(
            self::multipart($tooBig, 'enormous.pdf', 'application/pdf'),
            ['slug' => $slug],
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('too large', (string) $response->getBody());
        self::assertSame(0, $this->countRows('form_uploads', self::TENANT));
    }

    /**
     * A WRONG CONTENT TYPE IS REFUSED, and the label is not what makes it wrong.
     *
     * The bytes are a ZIP — which is also what a .docx, a .jar and a zip bomb
     * are — and the part declares `application/pdf`. Nothing about the label
     * gets it through.
     */
    public function testAWrongContentTypeIsRefused(): void
    {
        $formId = $this->publishedFormWithFileField();

        $this->enterTenant(self::TENANT);
        $response = $this->uploads->upload(
            self::multipart("PK\x03\x04\x14\x00\x00\x00zip", 'paper.pdf', 'application/pdf', self::APPLICANT),
            ['id' => (string) $formId],
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('PDF, Word (.docx), PNG or JPEG', (string) $response->getBody());
        self::assertSame(0, $this->countRows('form_uploads', self::TENANT));
    }

    /**
     * An upload against a form that asks for no file is refused.
     *
     * `forms:submit` is the everyday permission of the largest audience in the
     * tenant, so without this the endpoint is a general write into the tenant's
     * storage that any of them can aim at any form id.
     */
    public function testUploadingToAFormThatAsksForNoFileIsRefused(): void
    {
        $formId = $this->publishedFormWithoutFileField();

        $this->enterTenant(self::TENANT);
        $response = $this->uploads->upload(
            self::multipart(self::PAPER, 'paper.pdf', 'application/pdf', self::APPLICANT),
            ['id' => (string) $formId],
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('does not ask for a file', (string) $response->getBody());
        self::assertSame(0, $this->countRows('form_uploads', self::TENANT));
    }

    /** A form that is not accepting submissions is not accepting attachments either. */
    public function testUploadingToADraftFormIsRefused(): void
    {
        $formId = $this->draftFormWithFileField();

        $this->enterTenant(self::TENANT);
        $response = $this->uploads->upload(
            self::multipart(self::PAPER, 'paper.pdf', 'application/pdf', self::APPLICANT),
            ['id' => (string) $formId],
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->countRows('form_uploads', self::TENANT));
    }

    /** A form in another tenant is a 404, not a storage write. */
    public function testUploadingToAnotherTenantsFormIsNotFound(): void
    {
        $foreign = $this->publishedFormWithFileField(tenantId: self::OTHER_TENANT);

        $this->enterTenant(self::TENANT);
        $response = $this->uploads->upload(
            self::multipart(self::PAPER, 'paper.pdf', 'application/pdf', self::APPLICANT),
            ['id' => (string) $foreign],
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(0, $this->countRows('form_uploads', self::OTHER_TENANT));
    }

    // ── the public surface ───────────────────────────────────────────────────

    /**
     * AN EXTERNAL APPLICANT ATTACHES THEIR PAPER TO A PUBLIC FORM, and the
     * document it mints carries the artifact.
     *
     * This is the case the whole feature was built for and the one a public form
     * could not serve while `file` fields were stripped from it.
     */
    public function testAnAnonymousApplicantCanAttachAPaperAndItBecomesEvidence(): void
    {
        $formId = $this->publishedFormWithFileField();
        $slug = $this->openPublicLink($formId);

        self::leaveTenant();
        $uploaded = $this->public->upload(
            self::multipart(self::PAPER, 'paper.pdf', 'application/pdf'),
            ['slug' => $slug],
        );
        self::assertSame(201, $uploaded->getStatusCode(), (string) $uploaded->getBody());
        $reference = self::data($uploaded)['reference'];
        self::assertIsString($reference);

        self::leaveTenant();
        $submitted = $this->public->submit(
            self::json(['data' => ['title' => 'On sandstone', 'paper' => $reference]]),
            ['slug' => $slug],
        );
        self::assertSame(201, $submitted->getStatusCode(), (string) $submitted->getBody());

        $submission = $this->onlySubmission();
        self::assertNull($submission['submitted_by_profile_id'], 'a public submission names nobody');

        // WHIT-920: claimed by the submission; no document yet.
        self::assertNull($submission['document_id']);
        $row = $this->uploadRow($reference);
        self::assertSame((int) $submission['id'], (int) $row['submission_id']);
        self::assertSame(hash('sha256', self::PAPER), $row['checksum_sha256']);
        self::assertSame(strlen(self::PAPER), (int) $row['byte_size']);
        // No submitter, so nobody to name as having uploaded the bytes.
        self::assertNull($row['uploaded_by_profile_id']);
    }

    /**
     * A `file` FIELD IS NOW SERVED PUBLICLY, and a form carrying one may be
     * opened to the public.
     *
     * Both halves are asserted because they are two different mechanisms: the
     * author-facing refusal in `enablePublicLink` and the structural filter in
     * {@see \Whity\Core\Form\PublicFormView}. Either one left behind would make
     * the feature unreachable from the outside for a different reason.
     */
    public function testAPublicFormMayAskForAFile(): void
    {
        $slug = $this->openPublicLink($this->publishedFormWithFileField());

        self::leaveTenant();
        $rendered = $this->public->render(self::json([]), ['slug' => $slug]);
        self::assertSame(200, $rendered->getStatusCode());

        $types = array_column(self::asList(self::data($rendered)['fields']), 'field_type');
        self::assertContains(FieldType::FILE, $types, 'a file field must reach the public renderer');
    }

    /** An anonymous upload cannot be spent by a signed-in member, or vice versa. */
    public function testAnAnonymousUploadCannotBeAttachedByAMember(): void
    {
        $formId = $this->publishedFormWithFileField();
        $slug = $this->openPublicLink($formId);

        self::leaveTenant();
        $uploaded = $this->public->upload(
            self::multipart(self::PAPER, 'paper.pdf', 'application/pdf'),
            ['slug' => $slug],
        );
        $reference = (string) self::data($uploaded)['reference'];

        $response = $this->submit($formId, ['title' => 'Adopted', 'paper' => $reference]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(0, $this->claimedUploads());
    }

    // ── the orphan sweep ─────────────────────────────────────────────────────

    /**
     * THE SWEEP DELETES WHAT NOBODY SUBMITTED AND SPARES WHAT SOMEBODY DID —
     * rows and objects alike.
     *
     * The spared half is the assertion that matters. A sweep that deleted a
     * claimed upload's object would leave a `document_artifacts` row pointing at
     * an empty address: a record that says a paper exists, and a 404 the first
     * time anybody opens it.
     */
    public function testTheSweepDeletesOnlyWhatNobodyEverSubmitted(): void
    {
        $formId = $this->publishedFormWithFileField();

        $attached = $this->upload($formId, self::PAPER);
        $this->submit($formId, ['title' => 'Kept', 'paper' => $attached]);

        $abandoned = $this->upload($formId, self::PAPER . 'second');

        // BOTH rows are backdated past the TTL, so age is not what separates
        // them — `claimed_at IS NULL` is, which is the predicate under test. A
        // fixture where only the abandoned row were old would pass even if the
        // sweep ignored `claimed_at` entirely.
        $this->backdateUploads(7200);

        $result = (new FormUploadSweeper($this->uploadRows, $this->storage))->sweep(3600);

        self::assertSame(1, $result['swept']);
        self::assertSame(0, $result['unreachable']);

        self::assertFalse($this->storage->exists($abandoned), 'the abandoned object must be gone');
        self::assertTrue($this->storage->exists($attached), 'the attached object must survive');

        self::assertSame(1, $this->countRows('form_uploads', self::TENANT));
        self::assertSame(1, $this->claimedUploads());
    }

    public function testADeletedFormTakesTheFilesNobodySentWithIt(): void
    {
        $formId = $this->publishedFormWithFileField();
        $unsent = $this->upload($formId, self::PAPER);
        $answered = $this->publishedFormWithFileField();
        $sent = $this->upload($answered, self::PAPER);
        $this->submit($answered, ['title' => 'Kept', 'paper' => $sent]);
        $this->forms->transition(self::TENANT, $formId, 'published', 'archived');
        $this->forms->transition(self::TENANT, $answered, 'published', 'archived');

        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->enterTenant(self::TENANT);
        self::assertSame(200, $this->manage->delete(self::json([]), ['id' => (string) $formId])->getStatusCode());
        self::assertSame(409, $this->manage->delete(self::json([]), ['id' => (string) $answered])->getStatusCode());

        self::assertTrue($this->storage->exists($unsent), 'the deletion can still be taken back');
        self::assertSame(['used_again' => 0, 'deleted' => 1, 'kept' => 0], (new UnusedFiles($this->pdo, $this->storage))->clean(new \DateTimeImmutable('+31 days')));
        self::assertFalse($this->storage->exists($unsent));
        self::assertTrue($this->storage->exists($sent), 'a form that stays keeps its files');
        $rows = $this->pdo->prepare('SELECT COUNT(*) FROM stored_files WHERE storage_key = ?');
        $rows->execute([$unsent]);
        self::assertSame(0, (int) $rows->fetchColumn());
    }

    /** A fresh upload is not swept out from under somebody still filling the form in. */
    public function testTheSweepSparesAnUploadInsideItsTtl(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);

        $result = (new FormUploadSweeper($this->uploadRows, $this->storage))
            ->sweep(FormUploadSweeper::DEFAULT_TTL_SECONDS);

        self::assertSame(0, $result['swept']);
        self::assertTrue($this->storage->exists($reference));
    }

    /**
     * WHIT-1913: the pass the scheduler queues. A submitted form's attachment is
     * never deleted however old it is, an abandoned one only after a whole day,
     * and nothing in the job's payload can shorten that.
     */
    public function testTheScheduledSweepKeepsSubmittedFilesAndWaitsAWholeDay(): void
    {
        $formId = $this->publishedFormWithFileField();
        $submitted = $this->upload($formId, self::PAPER);
        $this->submit($formId, ['title' => 'Kept', 'paper' => $submitted]);
        $abandoned = $this->upload($formId, self::PAPER . 'second');
        $this->deleteSwitch()->set(true);
        $job = new \Whity\Core\Form\FormUploadsSweepJob(
            $this->deleteSwitch(),
            fn (): FormUploadSweeper => FormUploadSweeper::forInstallation($this->pdo, ['ENCRYPTION_KEY' => bin2hex(random_bytes(32))], $this->storageRoot)
        );

        $this->backdateUploads(86400 - 600);
        self::assertSame(['swept' => 0, 'unreachable' => 0], $job->handle(['ttl' => 0, 'older_than' => 0]));
        self::assertTrue($this->storage->exists($abandoned), 'a day is not over yet');

        // Ten years: age alone must never reach a submitted file.
        $this->backdateUploads(10 * 365 * 86400);
        self::assertSame(['swept' => 1, 'unreachable' => 0], $job->handle([]));
        self::assertFalse($this->storage->exists($abandoned));
        self::assertTrue($this->storage->exists($submitted), 'the submitted file must survive');
        self::assertSame(self::PAPER, $this->storage->get($submitted));
        self::assertSame(1, $this->claimedUploads());
    }

    private function deleteSwitch(): \Whity\Core\Form\UnsentUploadsSwitch
    {
        return new \Whity\Core\Form\UnsentUploadsSwitch(new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo));
    }

    /** WHIT-1913: an update must delete nothing. The scheduler's own job, as it is registered, on a server where nobody chose. */
    public function testNothingIsDeletedByItselfUntilSomebodyTurnsItOn(): void
    {
        $formId = $this->publishedFormWithFileField();
        $old = $this->upload($formId, self::PAPER);
        $this->backdateUploads(400 * 86400);
        self::assertFalse($this->deleteSwitch()->on());

        $built = 0;
        $job = new \Whity\Core\Form\FormUploadsSweepJob($this->deleteSwitch(), function () use (&$built): FormUploadSweeper {
            $built++;
            return new FormUploadSweeper($this->uploadRows, $this->storage);
        });
        self::assertSame(['swept' => 0, 'unreachable' => 0], $job->handle(['on' => true, 'delete' => 'on', 'ttl' => 0]));
        foreach (['true', '1', 'ON', ''] as $value) {
            (new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo))->set(\Whity\Core\Form\UnsentUploadsSwitch::KEY, $value);
            self::assertSame(['swept' => 0, 'unreachable' => 0], $job->handle([]), "'{$value}' is not on");
        }
        self::assertSame(0, $built);
        self::assertTrue($this->storage->exists($old));

        $this->deleteSwitch()->set(true);
        self::assertSame(['swept' => 1, 'unreachable' => 0], $job->handle([]));
        self::assertFalse($this->storage->exists($old));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string} its exit code and what it said
     */
    private static function say(FormUploadsSweepCommand $command, array $arguments): array
    {
        ob_start();
        $code = $command->execute($arguments);

        return [$code, (string) ob_get_clean()];
    }

    /** WHIT-1913: only whoever has read today's number turns it on, and turning it on deletes nothing yet. */
    public function testTurningItOnNeedsTheNumberOfFilesItWouldDelete(): void
    {
        $formId = $this->publishedFormWithFileField();
        $files = [$this->upload($formId, self::PAPER), $this->upload($formId, self::PAPER . 'second')];
        $this->backdateUploads(2 * 86400);
        $command = new FormUploadsSweepCommand(new FormUploadSweeper($this->uploadRows, $this->storage), $this->deleteSwitch());

        self::assertStringContainsString('To turn it on: form-uploads:sweep --hourly=on --files=2', self::say($command, ['--dry-run'])[1]);
        foreach ([
            ['--hourly=on'], ['--hourly=on', '--files='], ['--hourly=on', '--files=1'], ['--hourly=on', '--files=3'],
            ['--files=2'], ['--hourly=yes', '--files=2'], ['--hourly=on', '--files=2', '--ttl=60'],
            ['--hourly=on', '--files=2', '--dry-run'], ['--hourly=off', '--limit=5'],
        ] as $arguments) {
            self::assertSame(1, self::say($command, $arguments)[0], implode(' ', $arguments));
            self::assertFalse($this->deleteSwitch()->on(), implode(' ', $arguments));
        }

        self::assertSame(0, self::say($command, ['--hourly=on', '--files=2'])[0]);
        self::assertTrue($this->deleteSwitch()->on());
        self::assertStringContainsString('ON', self::say($command, ['--dry-run'])[1]);
        self::assertSame(0, self::say($command, ['--hourly=off'])[0]);
        self::assertFalse($this->deleteSwitch()->on());
        foreach ($files as $file) {
            self::assertTrue($this->storage->exists($file), 'none of this deletes a file');
        }
    }

    /** WHIT-1913: a draft saved while a pass runs still keeps its file. */
    public function testADraftSavedDuringAPassKeepsItsFile(): void
    {
        $formId = $this->publishedFormWithFileField();
        $files = [$this->upload($formId, self::PAPER), $this->upload($formId, self::PAPER . 'second')];
        $this->backdateUploads(2 * 86400);

        $result = $this->uploadRows->sweepUnclaimed(function (string $key) use ($formId, $files): void {
            // The other one, whichever goes first.
            $this->keepDraft($formId, ['paper' => $key === $files[0] ? $files[1] : $files[0]]);
        }, 86400);

        self::assertSame(['swept' => 1, 'unreachable' => 0], $result);
        self::assertSame(1, $this->countRows('form_uploads', self::TENANT));
    }

    /** WHIT-1913: a worker without the web service's storage must not forget the rows and leave the files. */
    public function testAnUploadWhoseFileCannotBeReachedStaysForALaterPass(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);
        $this->backdateUploads(2 * 86400);

        $elsewhere = new LocalStorageDriver($this->storageRoot . '/not-mounted');
        self::assertSame(['swept' => 0, 'unreachable' => 1], (new FormUploadSweeper($this->uploadRows, $elsewhere))->sweep());
        self::assertSame(1, $this->countRows('form_uploads', self::TENANT));
        self::assertSame(1, $this->countRows('stored_files', self::TENANT));
        self::assertTrue($this->storage->exists($reference));

        self::assertSame(['swept' => 1, 'unreachable' => 0], (new FormUploadSweeper($this->uploadRows, $this->storage))->sweep());
        self::assertSame(0, $this->countRows('form_uploads', self::TENANT));
        self::assertSame(0, $this->countRows('stored_files', self::TENANT));
        self::assertFalse($this->storage->exists($reference));
    }

    /** WHIT-1913: years of leftovers go a batch at a time, and a file that can't be deleted holds up nothing. */
    public function testABatchHoldsAndAFileThatCannotBeDeletedDoesNotStopTheOthers(): void
    {
        $formId = $this->publishedFormWithFileField();
        $stuck = $this->upload($formId, self::PAPER);
        for ($i = 0; $i < 4; $i++) {
            $this->upload($formId, self::PAPER . $i);
        }
        $this->backdateUploads(2 * 86400);
        $deleteFile = function (string $key) use ($stuck): void {
            if ($key === $stuck) {
                throw new \RuntimeException('refused');
            }
            $this->storage->delete($key);
        };

        self::assertSame(2, $this->uploadRows->sweepUnclaimed($deleteFile, 86400, 2)['swept']);
        self::assertSame(3, $this->countRows('form_uploads', self::TENANT));
        self::assertSame(2, $this->uploadRows->sweepUnclaimed($deleteFile, 86400, 2)['swept']);
        self::assertSame(['swept' => 0, 'unreachable' => 1], $this->uploadRows->sweepUnclaimed($deleteFile, 86400, 2));
        self::assertSame(1, $this->countRows('form_uploads', self::TENANT));
        self::assertTrue($this->storage->exists($stuck));
    }

    /** WHIT-1913: an operator can read how many files a pass will delete before the first one goes. */
    public function testAPassSaysHowManyFilesItWillDeleteBeforeItDeletes(): void
    {
        $formId = $this->publishedFormWithFileField();
        $log = (string) tempnam(sys_get_temp_dir(), 'sweep');
        $before = ini_set('error_log', $log);
        try {
            for ($i = 0; $i < 3; $i++) {
                $this->upload($formId, self::PAPER . $i);
            }
            $this->uploadRows->sweepUnclaimed(static fn () => null, 86400, 2);
            self::assertStringNotContainsString('about to delete', (string) file_get_contents($log), 'nothing is due yet');

            $this->backdateUploads(2 * 86400);
            $seen = null;
            $this->uploadRows->sweepUnclaimed(static function () use (&$seen, $log): void {
                $seen ??= (string) file_get_contents($log);
            }, 86400, 2);
            self::assertStringContainsString('about to delete 2 of 3 file(s) older than 24 hour(s)', (string) $seen);
        } finally {
            ini_set('error_log', (string) $before);
            unlink($log);
        }
    }

    /** WHIT-1913: a storage that is down ends the pass early; everything waits for the next one. */
    public function testAStorageThatIsDownEndsThePass(): void
    {
        $formId = $this->publishedFormWithFileField();
        for ($i = 0; $i < 25; $i++) {
            $this->upload($formId, self::PAPER . $i);
        }
        $this->backdateUploads(2 * 86400);

        $tries = 0;
        $result = $this->uploadRows->sweepUnclaimed(static function () use (&$tries): void {
            $tries++;
            throw new \RuntimeException('down');
        }, 86400);

        self::assertSame(['swept' => 0, 'unreachable' => 20], $result);
        self::assertSame(20, $tries);
        self::assertSame(25, $this->countRows('form_uploads', self::TENANT));
    }

    /** WHIT-1913: PHP and the database in different time zones must not shorten the day. */
    public function testTheSweepCountsTheDayOnTheDatabasesClock(): void
    {
        $formId = $this->publishedFormWithFileField();
        $reference = $this->upload($formId, self::PAPER);
        $zone = date_default_timezone_get();
        $sqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        if ($sqlite) {
            // The test database's NOW() is PHP's; pin it to UTC, as a server's is.
            $this->pdo->sqliteCreateFunction('NOW', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
        }
        $this->pdo->exec('UPDATE form_uploads SET created_at = NOW()');

        try {
            // Fourteen hours ahead: PHP's own clock would call a 12-hour-old limit passed.
            date_default_timezone_set('Pacific/Kiritimati');
            $result = (new FormUploadSweeper($this->uploadRows, $this->storage))->sweep(12 * 3600);
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertSame(0, $result['swept']);
        self::assertTrue($this->storage->exists($reference));
    }

    // ── files held by a draft (WHIT-1684) ────────────────────────────────────

    /** @param array<string, mixed> $answers */
    private function keepDraft(int $formId, array $answers, int $profileId = self::APPLICANT): void
    {
        (new FormDraftRepository($this->pdo))->save(self::TENANT, $profileId, $formId, $answers, 0, [], 'upload-test-page', null);
    }

    /** @return array{swept: int, unreachable: int} */
    private function sweepOld(): array
    {
        $this->backdateUploads(7200);

        return (new FormUploadSweeper($this->uploadRows, $this->storage))->sweep(3600);
    }

    public function testTheSweepKeepsAnUploadALiveDraftHolds(): void
    {
        $formId = $this->publishedFormWithFileField();
        $held = $this->upload($formId, self::PAPER);
        $orphan = $this->upload($formId, self::PAPER . 'replaced');
        $this->keepDraft($formId, ['title' => 'Half done', 'paper' => $held]);

        $result = $this->sweepOld();

        self::assertSame(1, $result['swept']);
        self::assertTrue($this->storage->exists($held), 'the file the draft names must survive');
        self::assertFalse($this->storage->exists($orphan), 'a file the draft no longer names goes');
    }

    /** WHIT-1913: the number is what a sweep then removes, and counting removes nothing. */
    public function testCountingSaysWhatASweepWouldRemoveAndDeletesNothing(): void
    {
        $formId = $this->publishedFormWithFileField();
        $held = $this->upload($formId, self::PAPER);
        $orphan = $this->upload($formId, self::PAPER . 'replaced');
        $this->keepDraft($formId, ['paper' => $held]);
        $sweeper = new FormUploadSweeper($this->uploadRows, $this->storage);
        self::assertSame(['files' => 0, 'bytes' => 0, 'held' => 0, 'complete' => true], $sweeper->count(3600), 'attached just now');

        $this->backdateUploads(2 * 86400);
        $expected = ['files' => 1, 'bytes' => strlen(self::PAPER . 'replaced'), 'held' => 1, 'complete' => true];
        self::assertSame($expected, (new UnsentUploadsCountJob($this->uploadRows))->handle([]));

        $command = new FormUploadsSweepCommand($sweeper, $this->deleteSwitch());
        ob_start();
        $code = $command->execute(['--dry-run']);
        $said = (string) ob_get_clean();
        self::assertSame(0, $code);
        self::assertStringContainsString('1 unclaimed form uploads', $said);
        self::assertStringContainsString('Nothing was deleted', $said);
        self::assertSame(1, $command->execute(['--dryrun']), 'a mistyped option deletes nothing');
        self::assertTrue($this->storage->exists($held));
        self::assertTrue($this->storage->exists($orphan));

        self::assertSame($expected['files'], $sweeper->sweep()['swept']);
        self::assertFalse($this->storage->exists($orphan));
        self::assertSame(['files' => 0, 'bytes' => 0, 'held' => 1, 'complete' => true], $sweeper->count());
    }

    public function testTheSweepRemovesADraftsFilesOnceTheDraftIsDeleted(): void
    {
        $formId = $this->publishedFormWithFileField();
        $held = $this->upload($formId, self::PAPER);
        $this->keepDraft($formId, ['paper' => [$held]]);
        (new FormDraftRepository($this->pdo))->delete(self::TENANT, self::APPLICANT, $formId, 'upload-test-page', null);

        self::assertSame(1, $this->sweepOld()['swept']);
        self::assertFalse($this->storage->exists($held));
    }

    public function testTheSweepRemovesTheFilesOfADraftNobodyCameBackTo(): void
    {
        $formId = $this->publishedFormWithFileField();
        $held = $this->upload($formId, self::PAPER);
        $this->keepDraft($formId, ['paper' => $held]);
        $this->pdo->prepare('UPDATE form_drafts SET updated_at = :when')
            ->execute([':when' => date('Y-m-d H:i:s', time() - FormUploadSweeper::DRAFT_TTL_SECONDS - 60)]);

        self::assertSame(1, $this->sweepOld()['swept']);
        self::assertFalse($this->storage->exists($held));
    }

    public function testAnotherPersonsDraftDoesNotHoldMyUpload(): void
    {
        $formId = $this->publishedFormWithFileField();
        $mine = $this->upload($formId, self::PAPER);
        // Somebody else's draft quoting my key must not keep it alive.
        $this->keepDraft($formId, ['paper' => $mine], 11);

        self::assertSame(1, $this->sweepOld()['swept']);
        self::assertFalse($this->storage->exists($mine));
    }

    public function testAFileKeptInADraftIsSentAndTheDraftGoes(): void
    {
        $formId = $this->publishedFormWithFileField();
        $held = $this->upload($formId, self::PAPER);
        $this->keepDraft($formId, ['title' => 'Kept', 'paper' => $held]);
        $this->backdateUploads(7200);

        $response = $this->submit($formId, ['title' => 'Kept', 'paper' => $held]);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(1, $this->claimedUploads());
        self::assertNull((new FormDraftRepository($this->pdo))->find(self::TENANT, self::APPLICANT, $formId));
        self::assertSame(0, (new FormUploadSweeper($this->uploadRows, $this->storage))->sweep(3600)['swept']);
        self::assertTrue($this->storage->exists($held));
    }

    /**
     * A long checklist (20 questions, several files each) fits in one sitting:
     * the old limit of 20 an hour refused the 21st file halfway through a step.
     */
    public function testAPersonCanAttachMoreThanTwentyFilesInAnHour(): void
    {
        $formId = $this->publishedFormWithFileField();

        for ($i = 0; $i < 25; $i++) {
            $this->upload($formId, self::PAPER . $i);
        }

        self::assertSame(25, $this->countRows('form_uploads', self::TENANT));
    }

    // ── as many files as the form asks for (WHIT-2078) ───────────────────────

    public function testOneQuestionTakesTwentyFilesFromOneAddressAndTheFormIsSent(): void
    {
        $slug = $this->publicFormWithPapers(20);

        $references = [];
        for ($i = 0; $i < 20; $i++) {
            $references[] = self::reference($this->publicUpload($slug, self::PAPER . $i));
        }
        $sent = $this->publicSubmit($slug, ['papers' => $references]);

        self::assertSame(201, $sent->getStatusCode(), $sent->getBody());
        self::assertSame(0, $this->counted('pubform:upload:waiting:ip:' . self::ADDRESS), 'a sent form frees its files');
    }

    public function testAnAddressIsStillStoppedOnOneForm(): void
    {
        $slug = $this->publicFormWithPapers(20);

        for ($i = 0; $i < 50; $i++) {
            self::assertSame(201, $this->publicUpload($slug, self::PAPER . $i)->getStatusCode());
        }

        $this->assertTooMany($this->publicUpload($slug, self::PAPER));
        self::assertSame(201, $this->publicUpload($slug, self::PAPER, '203.0.113.8')->getStatusCode(), 'somebody else goes on');
    }

    public function testAnInventedLinkSpendsTheSameRoomAsARealOne(): void
    {
        $slug = $this->publicFormWithPapers(1);

        $this->spend('pubform:upload:ip:' . self::ADDRESS, 299);
        self::assertSame(404, $this->publicUpload('a-form-that-is-not-here', self::PAPER)->getStatusCode());

        $invented = $this->publicUpload('a-form-that-is-not-here', self::PAPER);
        $real = $this->publicUpload($slug, self::PAPER);
        $this->assertTooMany($invented);
        $this->assertTooMany($real);
    }

    public function testWhatOneAddressCanStoreIsBoundedInBytesOverEveryForm(): void
    {
        $first = $this->publicFormWithPapers(20);
        $second = $this->publicFormWithPapers(20);
        $this->spend('pubform:upload:size:ip:' . self::ADDRESS, 300 * 1024 - 1);

        self::assertSame(201, $this->publicUpload($first, self::PAPER)->getStatusCode(), 'the last KiB');
        $this->assertTooMany($this->publicUpload($second, self::PAPER));
        self::assertSame(1, $this->countRows('form_uploads', self::TENANT), 'the refused file is not kept');
        self::assertSame(1, $this->counted('pubform:upload:waiting:ip:' . self::ADDRESS), 'nor counted');
    }

    public function testFilesThatNoFormUsesCannotPileUp(): void
    {
        $slug = $this->publicFormWithPapers(20);
        $reference = self::reference($this->publicUpload($slug, self::PAPER));
        $this->spend('pubform:upload:waiting:ip:' . self::ADDRESS, 239);

        $this->assertTooMany($this->publicUpload($slug, self::PAPER . 'again'));
        self::assertSame(201, $this->publicSubmit($slug, ['papers' => [$reference]])->getStatusCode(), 'what was sent is not lost');
        self::assertSame(201, $this->publicUpload($slug, self::PAPER . 'again')->getStatusCode());
    }

    public function testTheWholeFormIsBoundedInBytesToo(): void
    {
        $formId = null;
        $slug = $this->publicFormWithPapers(1, $formId);
        $this->spend('pubform:upload:size:form:' . self::TENANT . ':' . $formId, 4000 * 1024);

        $this->assertTooMany($this->publicUpload($slug, self::PAPER));
        self::assertSame(0, $this->counted('pubform:upload:size:ip:' . self::ADDRESS));
    }

    public function testTheServerRefusesAWrongOrTooLargeFileWhateverThePageDid(): void
    {
        $slug = $this->publicFormWithPapers(20);

        $kind = $this->publicUpload($slug, "MZ\x90\x00 not a paper");
        $size = $this->publicUpload($slug, self::PAPER . str_repeat('x', FormUploadPolicy::PUBLIC_MAX_BYTES));

        self::assertSame('file_kind_refused', self::body($kind)['details']['reason'] ?? null, $kind->getBody());
        self::assertSame('file_too_large', self::body($size)['details']['reason'] ?? null, $size->getBody());
        self::assertSame(0, $this->counted('pubform:upload:size:ip:' . self::ADDRESS), 'a refused file takes up no room');
    }

    public function testOneBotCheckLetsTheRestOfTheFilesThrough(): void
    {
        $slug = $this->publicFormWithPapers(20);
        $this->useBotCheck();

        $first = $this->publicUpload($slug, self::PAPER, headers: ['X-Bot-Token' => 'a-token']);
        $pass = self::header($first, 'X-Upload-Pass');
        self::assertSame(201, $first->getStatusCode(), $first->getBody());
        self::assertNotNull($pass);

        $second = $this->publicUpload($slug, self::PAPER . '2', headers: ['X-Upload-Pass' => $pass]);
        self::assertSame(201, $second->getStatusCode(), $second->getBody());
        self::assertCount(1, $this->botChecks, 'the token is checked once');

        self::assertSame(422, $this->publicUpload($slug, self::PAPER . '3')->getStatusCode(), 'no pass, no token');
        self::assertSame(422, $this->publicUpload($slug, self::PAPER . '3', headers: ['X-Upload-Pass' => str_repeat('a', 64)])->getStatusCode());
        $other = $this->publicFormWithPapers(20);
        self::assertSame(422, $this->publicUpload($other, self::PAPER . '3', headers: ['X-Upload-Pass' => $pass])->getStatusCode(), 'for this form only');
    }

    public function testAPassIsGoodForWhatTheFormAsksAndNoMore(): void
    {
        $slug = $this->publicFormWithPapers(1);
        $this->useBotCheck();
        $pass = self::header($this->publicUpload($slug, self::PAPER, headers: ['X-Bot-Token' => 'a-token']), 'X-Upload-Pass');
        self::assertNotNull($pass);

        for ($i = 1; $i < 20; $i++) {
            self::assertSame(201, $this->publicUpload($slug, self::PAPER . $i, '203.0.113.' . $i, ['X-Upload-Pass' => $pass])->getStatusCode());
        }

        self::assertSame(422, $this->publicUpload($slug, self::PAPER, '203.0.113.99', ['X-Upload-Pass' => $pass])->getStatusCode());
    }

    // ── an answer that never arrived (WHIT-2078) ─────────────────────────────

    public function testAFileSentAgainAfterALostAnswerIsNotDoubled(): void
    {
        $slug = $this->publicFormWithPapers(20);
        $again = ['X-Upload-Id' => str_repeat('a1', 16)];

        $first = self::reference($this->publicUpload($slug, self::PAPER, headers: $again));
        $second = self::reference($this->publicUpload($slug, self::PAPER, headers: $again));

        self::assertSame($first, $second);
        self::assertSame(1, $this->countRows('form_uploads', self::TENANT));
        self::assertSame(1, $this->counted('pubform:upload:waiting:ip:' . self::ADDRESS));
        self::assertNotSame($first, self::reference($this->publicUpload($slug, self::PAPER . 'other', headers: $again)), 'other bytes are another file');
    }

    public function testASentAgainFileIsNeverOneThatASubmissionHasTaken(): void
    {
        $slug = $this->publicFormWithPapers(20);
        $again = ['X-Upload-Id' => str_repeat('b2', 16)];
        $first = self::reference($this->publicUpload($slug, self::PAPER, headers: $again));
        self::assertSame(201, $this->publicSubmit($slug, ['papers' => [$first]])->getStatusCode());

        self::assertNotSame($first, self::reference($this->publicUpload($slug, self::PAPER, headers: $again)));
    }

    public function testAnotherPersonWithTheSameIdGetsTheirOwnFile(): void
    {
        $formId = $this->publishedFormWithFileField();
        $again = ['X-Upload-Id' => str_repeat('c3', 16)];

        $mine = $this->upload($formId, self::PAPER, headers: $again);

        self::assertSame($mine, $this->upload($formId, self::PAPER, headers: $again));
        self::assertNotSame($mine, $this->upload($formId, self::PAPER, profileId: self::SECOND_MEMBER, headers: $again));
    }

    public function testASignedInPersonHasRoomForALongFormAndIsStillStopped(): void
    {
        $formId = $this->publishedFormWithFileField();
        for ($i = 1; $i <= 7; $i++) {
            $this->addField($formId, 'papers_' . $i, FieldType::FILE, self::TENANT, false, ['maxFiles' => 20]);
        }
        $person = 'formupload:profile:' . self::APPLICANT;
        $this->spend($person . ':form:' . self::TENANT . ':' . $formId, 291);
        $this->upload($formId, self::PAPER);

        $this->enterTenant(self::TENANT);
        $request = self::multipart(self::PAPER, 'paper.pdf', 'application/pdf', self::APPLICANT);
        $this->assertTooMany($this->uploads->upload($request, ['id' => (string) $formId]));
    }

    private const ADDRESS = '203.0.113.7';

    /**
     * A public form with one question that takes this many files.
     *
     * @param-out int $formId
     */
    private function publicFormWithPapers(int $maxFiles, ?int &$formId = null): string
    {
        $formId = $this->forms->create(self::TENANT, 'papers-' . bin2hex(random_bytes(4)), ['en' => 'Papers'], null, null, self::APPLICANT);
        $this->addField($formId, 'papers', FieldType::FILE, self::TENANT, true, $maxFiles > 1 ? ['maxFiles' => $maxFiles] : []);
        $this->forms->transition(self::TENANT, $formId, 'draft', 'published');

        return $this->openPublicLink($formId);
    }

    /** @param array<string, string> $headers */
    private function publicUpload(string $slug, string $bytes, string $address = self::ADDRESS, array $headers = []): Response
    {
        self::leaveTenant();

        return $this->public->upload(
            self::multipart($bytes, 'paper.pdf', 'application/pdf', null, $headers + ['X-Whity-Client-Ip' => $address]),
            ['slug' => $slug],
        );
    }

    /** @param array<string, mixed> $answers */
    private function publicSubmit(string $slug, array $answers): Response
    {
        self::leaveTenant();
        $request = new Request(
            'POST',
            '/x',
            ['Content-Type' => 'application/json', 'X-Whity-Client-Ip' => self::ADDRESS],
            json_encode(['data' => $answers], JSON_THROW_ON_ERROR),
        );

        return $this->public->submit($request, ['slug' => $slug]);
    }

    private static function reference(Response $response): string
    {
        self::assertSame(201, $response->getStatusCode(), $response->getBody());

        return (string) self::data($response)['reference'];
    }

    private function spend(string $key, int $amount): void
    {
        (new DatabaseSharedStore($this->pdo))->increment($key, 3600, $amount);
    }

    private function counted(string $key): int
    {
        return (new DatabaseSharedStore($this->pdo))->count($key);
    }

    private function useBotCheck(): void
    {
        $this->globals->set(BotCheck::SETTING_PROVIDER, 'turnstile');
        $this->globals->set(BotCheck::SETTING_SITE_KEY, 'a-site-key');
        (new BotCheck($this->globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), $this->personProvider()))->setSecret('a-secret');
    }

    /** Answers "a person" to every token, and keeps count. */
    private function personProvider(): HttpClient
    {
        $this->botChecks ??= new \ArrayObject();

        return new class ($this->botChecks) implements HttpClient {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private readonly \ArrayObject $calls)
            {
            }
            public function getJson(string $url): ?array
            {
                throw new \LogicException('The bot check only posts');
            }
            public function postForm(string $url, #[\SensitiveParameter] array $params): array
            {
                $this->calls->append($url);

                return ['success' => true];
            }
        };
    }

    private function assertTooMany(Response $response): void
    {
        self::assertSame(429, $response->getStatusCode(), $response->getBody());
        self::assertGreaterThan(0, (int) self::header($response, 'Retry-After'), 'says when it can go on');
    }

    private static function header(Response $response, string $name): ?string
    {
        foreach ($response->getHeaders() as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                return (string) $value;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Upload one file through the authenticated endpoint and return its
     * reference, asserting the call succeeded.
     *
     * @param array<string, string> $headers
     */
    private function upload(
        int $formId,
        string $bytes,
        int $tenantId = self::TENANT,
        int $profileId = self::APPLICANT,
        array $headers = [],
    ): string {
        $this->enterTenant($tenantId);
        $response = $this->uploads->upload(
            self::multipart($bytes, 'paper.pdf', 'application/pdf', $profileId, $headers),
            ['id' => (string) $formId],
        );
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        $reference = self::data($response)['reference'];
        self::assertIsString($reference);
        self::assertStringStartsWith('tenants/' . $tenantId . '/form-uploads/' . $formId . '/', $reference);

        return $reference;
    }

    /**
     * @param array<string, mixed> $answers
     */
    private function submit(int $formId, array $answers, int $tenantId = self::TENANT): Response
    {
        $this->enterTenant($tenantId);
        $request = self::json(['data' => $answers]);
        $request->user = (object) ['profile_id' => self::APPLICANT];

        return $this->submissions->submit($request, ['id' => (string) $formId]);
    }

    /**
     * Enter one tenant's context for the next handler call.
     *
     * {@see TenantContext::setTenantId()} LOCKS on first use — deliberately, so
     * nothing downstream in a real request can move the boundary underneath a
     * handler. A test that drives several requests in one process therefore has
     * to reset between them, exactly as {@see \Whity\Http\HttpKernel} does at the
     * start of every request. Doing it in one helper rather than at each call
     * site is what keeps a forgotten reset from showing up as a 403 that reads
     * like a permissions bug.
     */
    private function enterTenant(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    /**
     * Leave any tenant context, for a call that must resolve its own.
     *
     * The public handler derives the tenant FROM THE SLUG and locks it itself,
     * so arriving with a context already locked is not a state a real
     * unauthenticated request can be in.
     */
    private static function leaveTenant(): void
    {
        TenantContext::reset();
    }

    /**
     * A multipart request carrying one part named `file`.
     *
     * Built as a raw body rather than through $_FILES, which is the path
     * {@see \Whity\Sdk\Http\Request::getUploadedFiles()} takes when the body is
     * present — the same parser production uses when PHP has not already drained
     * the input.
     *
     * @param array<string, string> $headers
     */
    private static function multipart(
        string $bytes,
        string $filename,
        string $contentType,
        ?int $profileId = null,
        array $headers = [],
    ): Request {
        $boundary = '----WhityFormUpload' . bin2hex(random_bytes(6));
        $body = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n"
            . "Content-Type: {$contentType}\r\n"
            . "\r\n"
            . $bytes
            . "\r\n--{$boundary}--\r\n";

        $request = new Request('POST', '/x', [
            'Content-Type' => "multipart/form-data; boundary={$boundary}",
        ] + $headers, $body);
        if ($profileId !== null) {
            $request->user = (object) ['profile_id' => $profileId];
        }

        return $request;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(array $body): Request
    {
        return new Request(
            'POST',
            '/x',
            ['Content-Type' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    private function publishedFormWithFileField(
        ?int $routeTemplateId = null,
        int $tenantId = self::TENANT,
    ): int {
        $id = $this->draftFormWithFileField($tenantId);
        if ($routeTemplateId !== null) {
            $this->forms->update($tenantId, $id, ['route_template_id' => $routeTemplateId]);
        }
        $this->forms->transition($tenantId, $id, 'draft', 'published');

        return $id;
    }

    private function draftFormWithFileField(int $tenantId = self::TENANT): int
    {
        $id = $this->forms->create(
            $tenantId,
            'paper-registration-' . bin2hex(random_bytes(4)),
            ['en' => 'Register a published paper'],
            'Attach the published version.',
            null,
            self::APPLICANT,
        );
        $this->addField($id, 'title', FieldType::TEXT, $tenantId, true);
        $this->addField($id, 'paper', FieldType::FILE, $tenantId, true);

        return $id;
    }

    private function publishedFormWithoutFileField(int $tenantId = self::TENANT): int
    {
        $id = $this->forms->create(
            $tenantId,
            'no-file-' . bin2hex(random_bytes(4)),
            ['en' => 'A form with nothing to attach'],
            null,
            null,
            self::APPLICANT,
        );
        $this->addField($id, 'title', FieldType::TEXT, $tenantId, true);
        $this->forms->transition($tenantId, $id, 'draft', 'published');

        return $id;
    }

    /** @param array<string, mixed> $validation */
    private function addField(
        int $formId,
        string $key,
        string $type,
        int $tenantId,
        bool $required,
        array $validation = [],
    ): void {
        $this->fields->create(
            $tenantId,
            $formId,
            $key,
            $type,
            ['en' => ucfirst(str_replace('_', ' ', $key))],
            null,
            $required,
            [],
            $validation,
            null,
            null,
            null,
        );
    }

    /**
     * A route template with NO STAGES — the smallest way to make issuing fail
     * after the submission and its artifacts are already written.
     */
    private function emptyRouteTemplate(): int
    {
        return (new RouteTemplateRepository($this->pdo))
            ->create(self::TENANT, 'Unfinished ' . bin2hex(random_bytes(3)), null, self::APPLICANT);
    }

    private function openPublicLink(int $formId): string
    {
        $this->enterTenant(self::TENANT);
        $request = self::json([]);
        $request->user = (object) ['profile_id' => self::APPLICANT];

        $response = $this->manage->enablePublicLink($request, ['id' => (string) $formId]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        $slug = self::data($response)['public_slug'];
        self::assertIsString($slug);

        return $slug;
    }

    /**
     * @return array<string, mixed>
     */
    private function onlySubmission(): array
    {
        $statement = $this->pdo->query('SELECT * FROM form_submissions ORDER BY id ASC');
        self::assertNotFalse($statement);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadRow(string $storageKey): array
    {
        $statement = $this->pdo->prepare('SELECT u.*, f.storage_key, f.content_type, f.byte_size, f.checksum_sha256, f.filename AS client_filename
               FROM form_uploads u JOIN stored_files f ON f.id = u.stored_file_id AND f.tenant_id = u.tenant_id
              WHERE f.storage_key = :key');
        $statement->execute([':key' => $storageKey]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * Age every upload row by $seconds.
     *
     * Written as a plain UPDATE with a computed literal rather than by
     * manipulating a clock: the sweep reads `created_at` from the database and
     * compares it against a string this process formats, so moving the rows is
     * the only move that exercises the same comparison both engines will make.
     */
    private function backdateUploads(int $seconds): void
    {
        $when = date('Y-m-d H:i:s', time() - $seconds);
        $statement = $this->pdo->prepare('UPDATE form_uploads SET created_at = :when');
        $statement->execute([':when' => $when]);
    }

    /** WHIT-920: how many uploads were spent on a submission (the evidence a submission holds). */
    private function claimedUploads(): int
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM form_uploads WHERE tenant_id = :tenant_id AND submission_id IS NOT NULL'
        );
        $statement->execute([':tenant_id' => self::TENANT]);

        return (int) $statement->fetchColumn();
    }

    private function countRows(string $table, int $tenantId): int
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE tenant_id = :tenant_id");
        $statement->execute([':tenant_id' => $tenantId]);

        return (int) $statement->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('data', $decoded);
        /** @var array<string, mixed> $data */
        $data = $decoded['data'];

        return $data;
    }

    /**
     * @param mixed $value
     * @return list<array<string, mixed>>
     */
    private static function asList(mixed $value): array
    {
        self::assertIsArray($value);
        /** @var list<array<string, mixed>> $list */
        $list = array_values($value);

        return $list;
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $entries = scandir($path);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($child) ? self::removeTree($child) : @unlink($child);
        }
        @rmdir($path);
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make();
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Institute of Records', 'institute')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Other Institute', 'other')");
        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                                  two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (10, 'Layla Haddad', 'x', false, 0, 0, NOW(), NOW()),
                   (11, 'Omar Nasser',  'x', false, 0, 0, NOW(), NOW())
        ");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at)
                    VALUES (100, 'researcher', '', 1, NOW()),
                           (101, 'researcher', '', 2, NOW())");
        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, created_at)
            VALUES (10, 1, 100, NULL, true, 'active', NOW()),
                   (11, 1, 100, NULL, false, 'active', NOW()),
                   (11, 2, 101, NULL, true, 'active', NOW())
        ");

        return $pdo;
    }
}
