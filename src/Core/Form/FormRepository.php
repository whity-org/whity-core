<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\i18n\LocalizedText;
use PDO;
use PDOException;
use Whity\Core\Db\DbBool;
use Whity\Core\Storage\StoredFiles;
use Whity\Storage\MimeTypes;
use Whity\Storage\StorageKey;

/**
 * Data-access layer for `forms` (migration 127). All SQL touching the table
 * lives here so API handlers never issue raw queries (project convention).
 *
 * TENANT-OWNED (see {@see \Whity\Core\Tenant\TenantOwnedTables}): every
 * SELECT/UPDATE/DELETE binds an explicit `tenant_id` predicate, so a form
 * written under one tenant can never be read or mutated under another. A form id
 * from another tenant is reported as ABSENT rather than forbidden — form ids are
 * enumerable integers, and "403" on one and "404" on another is an enumeration
 * oracle for which ids exist elsewhere in the install.
 *
 * WITH EXACTLY ONE EXCEPTION, AND IT IS THE FEATURE (migration 132)
 * -----------------------------------------------------------------
 * {@see findByPublicSlug()} binds NO tenant predicate, because it is reached
 * from the anonymous public endpoints where there is no tenant context by
 * construction — the caller has no account, so there is nothing to resolve one
 * from. It is the read that DERIVES the tenant, and it derives it from a 256-bit
 * slug that names exactly one row (migration 132's global partial unique index)
 * rather than from any header or host the caller supplies. It carries an
 * explicit guard annotation, the reasoning is in its own docblock, and
 * `forms` records the exception in {@see \Whity\Core\Tenant\TenantOwnedTables} —
 * the same shape
 * {@see \Whity\Core\Document\Qr\DocumentQrTokenRepository::findByToken()} and
 * `InvitationService::findLiveByToken()` already have.
 *
 * Everything AFTER that lookup binds the tenant it returned.
 *
 * NO DELETE. See {@see FormStatus} for the argument: a form is what somebody's
 * The one exception is {@see deleteUnanswered()}: a form nobody ever answered has no
 * record to protect, and it can't leave a submission without its explanation.
 * submission was an answer to, and destroying it makes every submission against
 * it unreadable. `archive()` is the operation that gets asked for and it costs
 * nothing.
 *
 * Stateless apart from the injected handle — worker-safe.
 */
final class FormRepository
{
    /**
     * Written once and shared by every read, so a column added to the table
     * cannot reach one caller and not another.
     */
    private const COLUMNS = 'id, tenant_id, form_key, name, title, description, submit_label, sections, banner, reference_format, reference_assign, status, version,
                             route_template_id,
                             (SELECT t.name FROM document_route_templates t
                               WHERE t.id = forms.route_template_id AND t.tenant_id = forms.tenant_id) AS route_template_name,
                             created_by_profile_id, created_at, updated_at,
                             open_to_members, members_opened_at, members_opened_by_profile_id,
                             public_enabled, public_slug, public_alias, public_opens_at, public_closes_at,
                             public_enabled_at, public_enabled_by_profile_id, public_requires_sign_in,
                             final_template_id, final_document_to_applicant, document_left_out,
                             guided_fill, guided_share, sent_back_email, approved_email, draft_reminders_since, usual_answer_days,
                             ' . self::WINDOW_OPEN_SQL . ' AS public_window_open';

    /**
     * Whether the form is inside its public submission window RIGHT NOW,
     * computed in SQL against the DATABASE'S clock.
     *
     * In the query rather than in PHP, deliberately. `public_opens_at` and
     * `public_closes_at` are written from `NOW()` like every other timestamp in
     * this schema, and comparing them against a PHP `new DateTimeImmutable()`
     * would introduce a SECOND clock plus a timezone question — so a window
     * would open at a different instant depending on which process asked, and
     * nothing on the row would say why. One clock, the one that wrote the
     * columns.
     *
     * A NULL boundary means "no boundary on this side" (migration 132), which is
     * why each half is `IS NULL OR …` rather than a comparison against a
     * sentinel date. Both null therefore yields TRUE: a form with no window is
     * always inside it.
     *
     * The parentheses are load-bearing — `AND` binds tighter than `OR`, and
     * without them this reads as an entirely different predicate that is true
     * whenever the form has no opening date.
     */
    private const WINDOW_OPEN_SQL = '((public_opens_at IS NULL OR public_opens_at <= NOW())
                                      AND (public_closes_at IS NULL OR public_closes_at > NOW()))';

    /**
     * The widest a `form_key` may be, matching `VARCHAR(128)` in migration 127.
     *
     * The API refuses longer, so the column and the validator agree instead of
     * one truncating what the other accepted — migration 120 records the same
     * reasoning for its own width.
     */
    public const KEY_MAX = 128;

    /**
     * What a `form_key` may contain: lowercase letters, digits, hyphen,
     * underscore, starting with a letter.
     *
     * Tighter than the column, on purpose. The key appears in URLs and in
     * client-side routing, so a key with a slash, a space or a percent in it is a
     * key that works in the database and breaks somewhere downstream — and the
     * place to find that out is the request that creates it.
     */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_-]*$/';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The tenant's forms, newest first, optionally narrowed to one status.
     *
     * Newest first rather than by key: a catalogue is browsed by "what changed
     * lately", and a key ordering would bury a form somebody created a minute ago
     * under two years of alphabet. `id DESC` rather than `created_at DESC`
     * because two forms created in the same clock tick would otherwise tie, and a
     * tie makes the page boundary of a paginated list non-deterministic.
     *
     * @return list<array<string, mixed>>
     */
    public function listForTenant(int $tenantId, ?string $status = null, int $limit = 100, int $offset = 0): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM forms WHERE tenant_id = :tenant_id';
        $params = [':tenant_id' => $tenantId];

        if ($status !== null) {
            $sql .= ' AND status = :status';
            $params[':status'] = $status;
        }

        $sql .= ' ORDER BY id DESC LIMIT :limit OFFSET :offset';

        $stmt = $this->db->prepare($sql);
        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value);
        }
        // Bound as integers explicitly: PDO would otherwise quote them and
        // PostgreSQL refuses a quoted LIMIT.
        $stmt->bindValue(':limit', max(1, min($limit, 500)), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([self::class, 'normalizeRow'], $rows);
    }

    /**
     * One form, tenant-scoped. Null when absent — including when the id belongs
     * to a DIFFERENT tenant, which the tenant predicate makes indistinguishable
     * from "does not exist".
     *
     * @return array<string, mixed>|null
     */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM forms WHERE tenant_id = :tenant_id AND id = :id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::normalizeRow($row);
    }

    /**
     * The workspace a form belongs to, for an operator at the server's command line
     * who names a form by its id alone. Never for a request: see the class docblock.
     */
    public function tenantOf(int $id): ?int
    {
        // @tenant-guard-ignore: operator CLI only (forms:guided) — there is no session to bind a workspace from, and this read is what resolves it. Everything after binds the tenant it returns.
        $stmt = $this->db->prepare('SELECT tenant_id FROM forms WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $tenantId = $stmt->fetchColumn();

        return $tenantId === false ? null : (int) $tenantId;
    }

    /**
     * The banner as stored, with an uploaded image's file name, which the read
     * model swaps for its URL. Null when the form has none or doesn't exist.
     *
     * @return array<string, mixed>|null
     */
    public function storedBanner(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT banner FROM forms WHERE tenant_id = :tenant_id AND id = :id LIMIT 1');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);
        $stored = $stmt->fetchColumn();

        return FormBanner::fromStorage($stored === false ? null : $stored);
    }

    /**
     * One form by its stable key.
     *
     * @return array<string, mixed>|null
     */
    public function findByKey(int $tenantId, string $formKey): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM forms WHERE tenant_id = :tenant_id AND form_key = :form_key LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_key' => $formKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::normalizeRow($row);
    }

    /**
     * THE ANONYMOUS LOOKUP (migration 132): the one form a public slug names, or
     * null.
     *
     * THIS IS THE ONLY READ IN THE SUBSYSTEM WITH NO TENANT PREDICATE, and that
     * is the feature rather than a gap. The caller has no account, so there is no
     * session, no JWT and no tenant to bind — and the tenant must come from
     * SOMEWHERE. Every alternative source is a value the anonymous caller
     * chooses: an `X-Tenant-Id` header, a `?tenant=` parameter, the Host header.
     * Reading the tenant off any of them would let a stranger point a public form
     * at somebody else's organisation by editing a request.
     *
     * So the tenant is DERIVED FROM THE SLUG, and the slug can name exactly one
     * row because migration 132 declares a GLOBAL partial unique index on it. The
     * row it returns carries `tenant_id`, and every read and write the public
     * handlers make afterwards binds THAT value — never anything from the
     * request. See {@see \Whity\Api\PublicFormsApiHandler}.
     *
     * IT RETURNS THE ROW WHATEVER ITS STATE — draft, archived, public link
     * disabled, window closed. Filtering here would push the disclosure decision
     * into the data layer, where the tenant's status and the caller's entitlement
     * to know it are both out of scope, and it would make "unknown slug" and
     * "known slug, closed form" indistinguishable to the HANDLER as well as to
     * the caller — so the handler could no longer choose to distinguish them
     * where that is the right answer (an expired window says when it reopens; a
     * disabled link says nothing at all). {@see PublicFormLink} makes that
     * decision, once, where the whole row is in scope. Same split
     * {@see \Whity\Core\Document\Qr\DocumentQrTokenRepository::findByToken()}
     * makes with {@see \Whity\Core\Document\Qr\VerificationPresenter}.
     *
     * The slug is compared with `=` on an indexed column, so a wrong slug costs
     * one index probe and nothing else. `$slug` may be the form's short address
     * instead (WHIT-1618); the two can't be confused, see {@see PublicFormLink}.
     *
     * @return array<string, mixed>|null
     */
    public function findByPublicSlug(string $slug): ?array
    {
        // The annotation is ONE comment, on the line directly above the
        // statement, because that is where the scanner looks — a multi-line `//`
        // block is a separate token per line and only the line carrying the tag
        // counts. The full argument is in this method's docblock.
        //
        // @tenant-guard-ignore: the anonymous public-form lookup — this read is what RESOLVES the tenant, from a 256-bit slug under a global unique index (migration 132), on a path where the caller has no account and there is nothing else to resolve one from. Every subsequent read and write in PublicFormsApiHandler binds the tenant_id it returns. Mirrors DocumentQrTokenRepository::findByToken(); recorded against `forms` in TenantOwnedTables.
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . ' FROM forms WHERE ' . (PublicFormLink::looksLikeSlug($slug) ? 'public_slug' : 'public_alias') . ' = :public_slug LIMIT 1'
        );
        $stmt->execute([':public_slug' => $slug]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::normalizeRow($row);
    }

    /**
     * Delete a form, only if it has never been answered and isn't live.
     *
     * Both conditions are in the one statement, so a submission arriving between a
     * check and the delete can't be taken with it by the cascade.
     *
     * The files people attached and never sent, and its picture, go within 30 days
     * ({@see StoredFiles::deleteWith()}).
     *
     * @return bool Whether a row went.
     */
    public function deleteUnanswered(int $tenantId, int $id): bool
    {
        return StoredFiles::deleteWith($this->db, $tenantId, StoredFiles::FORM_UPLOAD, $id, function () use ($tenantId, $id): bool {
            $banner = $this->storedBanner($tenantId, $id);
            if (!$this->deleteUnansweredRow($tenantId, $id)) {
                return false;
            }
            if (($banner['kind'] ?? null) === FormBanner::KIND_IMAGE) {
                $name = (string) $banner['name'];
                StoredFiles::setAside($this->db, $tenantId, [StoredFiles::remember($this->db, $tenantId, StoredFiles::FORM_BANNER, [
                    'storage_key' => StorageKey::build($tenantId, 'branding', $name),
                    'content_type' => MimeTypes::forExtension(pathinfo($name, PATHINFO_EXTENSION)),
                    // Its size was never counted for the workspace, so nothing is taken off when it goes.
                    'byte_size' => 0,
                ], $name, null)]);
            }

            return true;
        });
    }

    private function deleteUnansweredRow(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM forms
              WHERE tenant_id = :tenant_id AND id = :id AND status <> :published
                AND NOT EXISTS (
                    SELECT 1 FROM form_submissions fs
                     WHERE fs.tenant_id = :tenant_id_2 AND fs.form_id = :id_2
                )'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':id' => $id,
            ':published' => FormStatus::PUBLISHED,
            ':tenant_id_2' => $tenantId,
            ':id_2' => $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * The published forms an author opened to this workspace's members, most
     * recently changed first.
     *
     * @return list<array<string, mixed>>
     */
    public function listOpenToMembers(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::COLUMNS . '
               FROM forms
              WHERE tenant_id = :tenant_id AND status = :status AND open_to_members = TRUE
              ORDER BY updated_at DESC, id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':status' => FormStatus::PUBLISHED]);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([self::class, 'normalizeRow'], $rows);
    }

    /**
     * Open a form to this workspace's members, or close it again.
     *
     * Opening a form that is already open keeps who first opened it and when, and
     * closing clears both, so the columns always describe the current opening.
     */
    public function setOpenToMembers(int $tenantId, int $id, bool $open, ?int $byProfileId): void
    {
        $stmt = $open
            ? $this->db->prepare(
                'UPDATE forms
                    SET open_to_members = TRUE,
                        members_opened_at = NOW(),
                        members_opened_by_profile_id = :opened_by,
                        updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND id = :id AND open_to_members = FALSE'
            )
            : $this->db->prepare(
                'UPDATE forms
                    SET open_to_members = FALSE,
                        members_opened_at = NULL,
                        members_opened_by_profile_id = NULL,
                        updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND id = :id AND open_to_members = TRUE'
            );

        $params = [':tenant_id' => $tenantId, ':id' => $id];
        if ($open) {
            $params[':opened_by'] = $byProfileId;
        }
        $stmt->execute($params);
    }

    /**
     * Open a form to the public, minting a fresh slug.
     *
     * ALWAYS A NEW SLUG, even on a form that was open a minute ago and closed:
     * see {@see PublicFormLink} for why re-opening must not resurrect a
     * withdrawn address.
     *
     * The WHERE clause re-binds `public_enabled = FALSE` so two concurrent
     * enables cannot both mint. The second one writes nothing, its `rowCount()`
     * is 0, and the caller is told the form moved under it — which is true, and
     * better than two slugs existing where the loser's is unreachable but live.
     *
     * `tenant_id` is bound as well as `id`: a form id from another tenant
     * updates nothing, so a caller cannot open somebody else's form to the
     * internet by guessing an integer.
     *
     * @throws FormRejectedException When the form is no longer closed, or when
     *         the minted slug collided (which is not a state that occurs — see
     *         below — and is refused rather than retried anyway).
     */
    public function enablePublicLink(
        int $tenantId,
        int $id,
        string $slug,
        ?string $opensAt,
        ?string $closesAt,
        ?int $enabledByProfileId,
    ): void {
        try {
            $stmt = $this->db->prepare(
                'UPDATE forms
                    SET public_enabled = TRUE,
                        public_slug = :public_slug,
                        public_opens_at = :opens_at,
                        public_closes_at = :closes_at,
                        public_enabled_at = NOW(),
                        public_enabled_by_profile_id = :enabled_by,
                        updated_at = NOW()
                  WHERE tenant_id = :tenant_id AND id = :id AND public_enabled = FALSE'
            );
            $stmt->execute([
                ':public_slug' => $slug,
                ':opens_at' => $opensAt,
                ':closes_at' => $closesAt,
                ':enabled_by' => $enabledByProfileId,
                ':tenant_id' => $tenantId,
                ':id' => $id,
            ]);
        } catch (PDOException $e) {
            // The unique index is the authority on collision, not a preceding
            // SELECT — the same posture create() takes about `form_key`. At 256
            // bits a collision is not an event anybody will observe; the branch
            // exists so that if the slug source were ever weakened, the failure
            // is a refusal rather than two forms sharing an address.
            throw new FormRejectedException(
                'Could not open a public link for this form — please try again',
                'forms public_slug update failed: ' . $e->getMessage(),
                $e
            );
        }

        if ($stmt->rowCount() === 0) {
            throw new FormRejectedException(
                'This form already has a public link — close it first if you want a new address'
            );
        }
    }

    /**
     * Give a form its short address, or take it away with null (WHIT-1618).
     *
     * @return bool False when another form has it.
     */
    public function setPublicAlias(int $tenantId, int $id, ?string $alias): bool
    {
        try {
            $stmt = $this->db->prepare(
                'UPDATE forms SET public_alias = :alias, updated_at = NOW() WHERE tenant_id = :tenant_id AND id = :id'
            );
            $stmt->execute([':alias' => $alias, ':tenant_id' => $tenantId, ':id' => $id]);
        } catch (PDOException $e) {
            // 23505 on PostgreSQL, 23000 on SQLite: the unique index decides.
            if (in_array((string) $e->getCode(), ['23505', '23000'], true)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * Close a form's public link.
     *
     * The slug is set to NULL rather than kept beside `public_enabled = FALSE`,
     * and that is the point of the operation: a retained slug is a live row in a
     * unique index and a value that a future bug could serve again. Nulling it
     * makes the old address unresolvable by construction —
     * {@see findByPublicSlug()} matches on the column, and there is nothing left
     * to match.
     *
     * `public_enabled_at` / `public_enabled_by_profile_id` are cleared with it so
     * the pair always describes the CURRENT opening; migration 132 records why.
     * The window dates are cleared too — they belonged to the link that just
     * ended, and leaving them would silently apply March's deadline to a link
     * opened in November.
     *
     * IDEMPOTENT: closing a link that is already closed writes nothing and is not
     * an error. A client that lost a response must be able to retry, and "the
     * door you asked me to shut is shut" is a success.
     *
     * @return bool Whether a row actually changed.
     */
    public function disablePublicLink(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE forms
                SET public_enabled = FALSE,
                    public_slug = NULL,
                    public_opens_at = NULL,
                    public_closes_at = NULL,
                    public_enabled_at = NULL,
                    public_enabled_by_profile_id = NULL,
                    updated_at = NOW()
              WHERE tenant_id = :tenant_id AND id = :id AND public_slug IS NOT NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Create a form. Always `draft` — a form is never born live, because a form
     * with no fields yet that accepted submissions would collect empty ones.
     *
     * @param array<string, string> $name A `{ar?, en?}` label.
     *
     * @throws FormRejectedException When the tenant already holds the key.
     */
    public function create(
        int $tenantId,
        string $formKey,
        array $name,
        ?string $description,
        ?int $routeTemplateId,
        ?int $createdByProfileId,
    ): int {
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO forms
                     (tenant_id, form_key, name, description, status, version,
                      route_template_id, created_by_profile_id, created_at, updated_at)
                 VALUES
                     (:tenant_id, :form_key, :name, :description, :status, 1,
                      :route_template_id, :created_by, NOW(), NOW())'
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':form_key' => $formKey,
                ':name' => LocalizedText::encode($name),
                ':description' => $description,
                ':status' => FormStatus::DRAFT,
                ':route_template_id' => $routeTemplateId,
                ':created_by' => $createdByProfileId,
            ]);
        } catch (PDOException $e) {
            // The UNIQUE (tenant_id, form_key) index is the authority on
            // collision, not a preceding SELECT: two concurrent creates both pass
            // a check-then-insert and one of them still has to be told no.
            throw new FormRejectedException(
                'A form with that key already exists in this tenant',
                'forms insert failed: ' . $e->getMessage(),
                $e
            );
        }

        return (int) $this->db->lastInsertId();
    }

    /**
     * Update the mutable fields of a form.
     *
     * `form_key` is absent on purpose and the API refuses a body carrying one.
     * Code and links bind to the key, so editing it in place would silently
     * repoint every reference at a form that no longer exists — the same
     * immutability {@see \Whity\Api\OuTypesApiHandler} enforces on a type key,
     * and refused with a 422 rather than ignored, so a caller who meant it finds
     * out.
     *
     * Returns false when the form does not exist in this tenant.
     *
     * @param array<string, mixed> $changes Any of: name, title, description, route_template_id, guided_fill, guided_share,
     *                                     submit_label, sections, reference_format, reference_assign, banner.
     */
    public function update(int $tenantId, int $id, array $changes): bool
    {
        $sets = ['updated_at = NOW()'];
        $params = [':tenant_id' => $tenantId, ':id' => $id];

        if (array_key_exists('name', $changes)) {
            /** @var array<string, string> $name */
            $name = $changes['name'];
            $sets[] = 'name = :name';
            $params[':name'] = LocalizedText::encode($name);
        }
        if (array_key_exists('title', $changes)) {
            $sets[] = 'title = :title';
            $params[':title'] = $changes['title'];
        }
        if (array_key_exists('banner', $changes)) {
            $banner = $changes['banner'];
            $json = $banner === null ? false : json_encode($banner, JSON_UNESCAPED_SLASHES);
            $sets[] = 'banner = :banner';
            $params[':banner'] = $json === false ? null : $json;
        }
        if (array_key_exists('description', $changes)) {
            $sets[] = 'description = :description';
            $params[':description'] = $changes['description'];
        }
        if (array_key_exists('route_template_id', $changes)) {
            $sets[] = 'route_template_id = :route_template_id';
            $params[':route_template_id'] = $changes['route_template_id'];
        }
        if (array_key_exists('public_requires_sign_in', $changes)) {
            // A literal, not a bound PHP bool: PDO binds `false` as '' on PostgreSQL.
            $sets[] = 'public_requires_sign_in = ' . ($changes['public_requires_sign_in'] === true ? 'TRUE' : 'FALSE');
        }
        // WHIT-921: the form's "Final document template", and whether the person
        // who sent it can open the final document.
        if (array_key_exists('final_template_id', $changes)) {
            $sets[] = 'final_template_id = :final_template_id';
            $params[':final_template_id'] = $changes['final_template_id'];
        }
        if (array_key_exists('document_left_out', $changes)) {
            $sets[] = 'document_left_out = :document_left_out';
            $params[':document_left_out'] = json_encode($changes['document_left_out'], JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('final_document_to_applicant', $changes)) {
            $sets[] = 'final_document_to_applicant = ' . ($changes['final_document_to_applicant'] === true ? 'TRUE' : 'FALSE');
        }
        // WHIT-1713: what the form writes to the person who sent it.
        if (array_key_exists('sent_back_email', $changes)) {
            $sets[] = 'sent_back_email = ' . ($changes['sent_back_email'] === true ? 'TRUE' : 'FALSE');
        }
        if (array_key_exists('approved_email', $changes)) {
            $sets[] = 'approved_email = :approved_email';
            $params[':approved_email'] = $changes['approved_email'];
        }
        // WHIT-1970: how many working days an answer usually takes; null says nothing.
        if (array_key_exists('usual_answer_days', $changes)) {
            $sets[] = 'usual_answer_days = :usual_answer_days';
            $params[':usual_answer_days'] = $changes['usual_answer_days'];
        }
        // WHIT-1707: the guided way on this form, and the share that starts in it during a test.
        foreach (['guided_fill', 'guided_share'] as $column) {
            if (array_key_exists($column, $changes)) {
                $sets[] = $column . ' = :' . $column;
                $params[':' . $column] = $changes[$column];
            }
        }
        if (array_key_exists('reference_format', $changes)) {
            $sets[] = 'reference_format = :reference_format';
            $params[':reference_format'] = $changes['reference_format'];
        }
        // WHIT-1017: `submit` or `approval`, checked by the caller and the column's CHECK.
        if (array_key_exists('reference_assign', $changes)) {
            $sets[] = 'reference_assign = :reference_assign';
            $params[':reference_assign'] = $changes['reference_assign'];
        }
        if (array_key_exists('submit_label', $changes)) {
            $sets[] = 'submit_label = :submit_label';
            $params[':submit_label'] = $changes['submit_label'];
        }
        if (array_key_exists('sections', $changes)) {
            /** @var list<array<string, mixed>> $sections */
            $sections = $changes['sections'];
            $json = json_encode($sections, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $sets[] = 'sections = :sections';
            $params[':sections'] = $json === false ? '[]' : $json;
        }

        $stmt = $this->db->prepare(
            'UPDATE forms SET ' . implode(', ', $sets) . ' WHERE tenant_id = :tenant_id AND id = :id'
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /**
     * Move a form to a new lifecycle state, bumping `version` when it becomes
     * live.
     *
     * The transition is checked against {@see FormStatus} by the caller; this
     * method re-binds the CURRENT status in the WHERE clause anyway, so two
     * concurrent requests cannot both see `draft`, both decide the transition is
     * legal, and both write. The second one's `rowCount()` is 0 and it is told
     * the form moved under it — which is true, and better than a lost update.
     *
     * The version bump lives in the same statement as the status change for the
     * same reason: a form that became published without its version moving, or
     * moved its version without publishing, is a row nothing can explain.
     *
     * @throws FormRejectedException When the form is no longer in `$from`.
     */
    public function transition(int $tenantId, int $id, string $from, string $to): void
    {
        // Publishing is what mints a new version — see FormStatus for exactly
        // what that stamp does and does not promise.
        $versionSql = $to === FormStatus::PUBLISHED ? 'version = version + 1, ' : '';

        $stmt = $this->db->prepare(
            'UPDATE forms
                SET status = :to, ' . $versionSql . 'updated_at = NOW()
              WHERE tenant_id = :tenant_id AND id = :id AND status = :from'
        );
        $stmt->execute([
            ':to' => $to,
            ':from' => $from,
            ':tenant_id' => $tenantId,
            ':id' => $id,
        ]);

        if ($stmt->rowCount() === 0) {
            throw new FormRejectedException(
                'The form is no longer in the state this change assumed — reload and try again'
            );
        }
    }

    /**
     * Whether the named route template exists in this tenant.
     *
     * Asked before a form is pointed at one, so a typo'd id is a 422 at
     * authoring time rather than a form that quietly never circulates. The read
     * binds `tenant_id`, so a template id from another tenant is absent — a form
     * cannot be wired to another organisation's flow by guessing an integer.
     */
    public function routeTemplateExists(int $tenantId, int $routeTemplateId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_templates
              WHERE tenant_id = :tenant_id AND id = :id LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $routeTemplateId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private static function preferredOrNull(mixed $stored): ?string
    {
        if ($stored === null) {
            return null;
        }
        $text = LocalizedText::resolve(LocalizedText::decode((string) $stored, languages: LocalizedText::BILINGUAL));
        if ($text !== '') {
            return $text;
        }

        // An Arabic-only row reads as `preferred()` too, so reaching here means
        // the column held nothing usable.
        return null;
    }

    /** @return list<string> */
    private static function decodeLeftOut(mixed $stored): array
    {
        $keys = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($keys) ? array_values(array_filter($keys, 'is_string')) : [];
    }

    /**
     * @return list<array{key: string, title: array<string, string>, description: array<string, string>}>
     */
    private static function decodeSections(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        $sections = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !is_string($entry['key'] ?? null)) {
                continue;
            }
            $sections[] = [
                'key' => $entry['key'],
                'title' => self::labelFrom($entry['title'] ?? null),
                'description' => self::labelFrom($entry['description'] ?? null),
            ];
        }

        return $sections;
    }

    /**
     * @return array<string, string>
     */
    private static function labelFrom(mixed $value): array
    {
        $encoded = is_array($value) ? json_encode($value) : false;

        return LocalizedText::decode($encoded === false ? null : $encoded, languages: LocalizedText::BILINGUAL);
    }

    /**
     * Shape a raw row for every consumer.
     *
     * `name` is decoded here rather than by each caller so a client never has to
     * know that the column holds JSON in a TEXT column — that is a storage
     * decision (see migration 127) and it stops at this boundary.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        $status = (string) $row['status'];

        return [
            'id' => (int) $row['id'],
            'tenant_id' => (int) $row['tenant_id'],
            'form_key' => (string) $row['form_key'],
            'name' => LocalizedText::decode(isset($row['name']) ? (string) $row['name'] : null, languages: LocalizedText::BILINGUAL),
            // What the person filling it in reads as its heading (migration 223);
            // null means the name.
            'title' => isset($row['title']) ? (LocalizedText::decode((string) $row['title'], languages: LocalizedText::BILINGUAL) ?: null) : null,
            'banner' => FormBanner::present(FormBanner::fromStorage($row['banner'] ?? null), (int) $row['tenant_id']),
            // The string stays the one existing clients read, and the map is the
            // whole text: see {@see LocalizedText::resolve()}.
            'description' => self::preferredOrNull($row['description'] ?? null),
            'description_i18n' => LocalizedText::decode(
                isset($row['description']) ? (string) $row['description'] : null,
                languages: LocalizedText::BILINGUAL,
            ) ?: new \stdClass(),
            'submit_label' => isset($row['submit_label']) ? LocalizedText::decode((string) $row['submit_label'], languages: LocalizedText::BILINGUAL) : null,
            'reference_format' => isset($row['reference_format']) ? (string) $row['reference_format'] : null,
            // WHIT-1017: when the reference is given: on submit, or when the route finishes approved.
            'reference_assign' => ($row['reference_assign'] ?? null) === FormReferenceAssign::APPROVAL
                ? FormReferenceAssign::APPROVAL
                : FormReferenceAssign::SUBMIT,
            'sections' => self::decodeSections($row['sections'] ?? null),
            'status' => $status,
            'version' => (int) $row['version'],
            'route_template_id' => $row['route_template_id'] === null ? null : (int) $row['route_template_id'],
            // WHIT-921: the template a route's final document is made with, when
            // the finalise stage names none; and whether the applicant gets it.
            'final_template_id' => ($row['final_template_id'] ?? null) === null ? null : (int) $row['final_template_id'],
            'final_document_to_applicant' => DbBool::of($row['final_document_to_applicant'] ?? true),
            // WHIT-1713: an email with the note when it is sent back, and the
            // workspace's own words for the approval email.
            'sent_back_email' => DbBool::of($row['sent_back_email'] ?? false),
            'approved_email' => isset($row['approved_email']) ? (LocalizedText::decode((string) $row['approved_email'], languages: LocalizedText::BILINGUAL) ?: null) : null,
            // WHIT-1762: reminders to people who started it and did not send it.
            'draft_reminders' => ($row['draft_reminders_since'] ?? null) !== null,
            // WHIT-1970: how many working days an answer usually takes, for the person who sent it.
            'usual_answer_days' => ($row['usual_answer_days'] ?? null) === null ? null : (int) $row['usual_answer_days'],
            // The questions a person chose to keep out of that document.
            'document_left_out' => self::decodeLeftOut($row['document_left_out'] ?? null),
            // WHIT-1707: off, offered or test on this form; null follows the workspace.
            'guided_fill' => ($row['guided_fill'] ?? null) === null ? null : (string) $row['guided_fill'],
            'guided_share' => (int) ($row['guided_share'] ?? 50),
            // S5: so the builder can say "Routed to" without `route_templates:read`.
            'route_template_name' => isset($row['route_template_name']) ? (string) $row['route_template_name'] : null,
            'created_by_profile_id' => $row['created_by_profile_id'] === null
                ? null
                : (int) $row['created_by_profile_id'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
            // ---- opened to the workspace's members (migration 198) ----
            'open_to_members' => DbBool::of($row['open_to_members'] ?? false),
            'members_opened_at' => ($row['members_opened_at'] ?? null) === null ? null : (string) $row['members_opened_at'],
            'members_opened_by_profile_id' => ($row['members_opened_by_profile_id'] ?? null) === null
                ? null
                : (int) $row['members_opened_by_profile_id'],
            // ---- the public link (migration 132) ----
            //
            // Read through DbBool rather than a `(bool)` cast: a BOOLEAN column
            // comes back as bool, '1'/'0', 't'/'f' or 'true'/'false' depending on
            // the driver, and `(bool) 'false'` is TRUE — which on THIS column
            // would report every form in the install as open to the public. See
            // {@see \Whity\Core\Db\DbBool} and scripts/ci-db-bool-guard.php.
            'public_enabled' => DbBool::of($row['public_enabled'] ?? false),
            // WHIT-920: the public link asks visitors to sign in first.
            'public_requires_sign_in' => DbBool::of($row['public_requires_sign_in'] ?? false),
            // The slug is returned to tenant members, and that is a decision
            // rather than an oversight: it is not a secret FROM them. The point
            // of enabling a link is to hand it out, so an author who cannot read
            // it back cannot use the feature at all, and a `forms:read` holder is
            // somebody the tenant already trusts with every submission the form
            // received. It is withheld from exactly one audience — the anonymous
            // caller, who already has it — see {@see PublicFormView}.
            'public_slug' => $row['public_slug'] === null ? null : (string) $row['public_slug'],
            // WHIT-1618: the short address, `/f/<this>`, beside the slug.
            'public_alias' => ($row['public_alias'] ?? null) === null ? null : (string) $row['public_alias'],
            'public_opens_at' => $row['public_opens_at'] === null ? null : (string) $row['public_opens_at'],
            'public_closes_at' => $row['public_closes_at'] === null ? null : (string) $row['public_closes_at'],
            'public_enabled_at' => $row['public_enabled_at'] === null
                ? null
                : (string) $row['public_enabled_at'],
            'public_enabled_by_profile_id' => $row['public_enabled_by_profile_id'] === null
                ? null
                : (int) $row['public_enabled_by_profile_id'],
            // Computed by the query, not by this method — see
            // {@see self::WINDOW_OPEN_SQL} for why the comparison is the
            // database's and not PHP's. Absent from a row this class did not
            // fetch (it never is today) defaults to "inside", matching a form
            // with no window at all.
            'public_window_open' => DbBool::of($row['public_window_open'] ?? true),
            // Derived, never stored: a client rendering the lifecycle controls
            // should not have to carry a second copy of the transition table.
            // Absent from the column list on purpose — it is an opinion about
            // what may happen next, not a fact about the row.
            'available_transitions' => FormStatus::transitionsFrom($status),
            'accepts_submissions' => FormStatus::acceptsSubmissions($status),
        ];
    }
}
