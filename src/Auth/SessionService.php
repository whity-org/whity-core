<?php

declare(strict_types=1);

namespace Whity\Auth;

use PDO;
use Whity\Core\Notification\Push\PushSubscriptionRepository;

/**
 * Lifecycle for interactive login sessions (WC-f-sessions-table).
 *
 * A "session" is a refresh-token FAMILY: one `sessions` row that records the
 * CURRENT access + refresh jti for an interactive login, rotated in place on
 * every refresh. This gives users a list of their active sessions (user-agent,
 * IP, created / last-seen) and per-session revocation.
 *
 * Revocation reuses the shared `revoked_tokens` jti keyspace: it blacklists the
 * session's current access + refresh jti — which validateAccessToken's existing
 * isTokenRevoked check already consults — so the live access token dies
 * immediately, and stamps revoked_at on the row. No change to the hot
 * validation path and no new token claim.
 *
 * Native-device credentials are NOT tracked here (they live in `devices`,
 * migration 044, with their own list); this is interactive logins only.
 *
 * Worker-safe: no static/global state — all state is per-call on the stack.
 * Every method is best-effort where it must never break auth: a session-table
 * failure must not stop a login/refresh, so the AuthHandler call sites guard
 * accordingly.
 */
final class SessionService
{
    public function __construct(private readonly PDO $db) {}

    /**
     * Record a NEW interactive session (on login / tenant-selection completion).
     *
     * @param string   $expiresAt  'Y-m-d H:i:s' of the refresh token's expiry.
     * @param int|null $tokenEpoch The epoch the tokens carry (WHIT-1521).
     * @param bool     $app        Started in token mode, for an app (WHIT-1981).
     */
    public function start(
        int $profileId,
        int $tenantId,
        string $accessJti,
        string $refreshJti,
        string $expiresAt,
        ?string $userAgent,
        ?string $ip,
        ?string $family = null,
        ?int $tokenEpoch = null,
        bool $app = false,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO sessions
                 (profile_id, tenant_id, refresh_jti, access_jti, user_agent, ip_address, expires_at, family, token_epoch,
                  issued_to_app)
             VALUES (:profile_id, :tenant_id, :refresh_jti, :access_jti, :user_agent, :ip, :expires_at, :family, :token_epoch, '
                . ($app ? 'TRUE' : 'FALSE') . ')'
        );
        $stmt->execute([
            ':profile_id'  => $profileId,
            ':tenant_id'   => $tenantId,
            ':refresh_jti' => $refreshJti,
            ':access_jti'  => $accessJti,
            ':user_agent'  => $userAgent !== null ? substr($userAgent, 0, 512) : null,
            ':ip'          => $ip !== null ? substr($ip, 0, 45) : null,
            ':expires_at'  => $expiresAt,
            ':family'      => $family,
            ':token_epoch' => $tokenEpoch,
        ]);
    }

    /** How long a just-replaced refresh token may race its successor (#2264). */
    public const REUSE_GRACE_SECONDS = 30;

    /** Lost refresh answers in a row a session survives (WHIT-1981). */
    public const LOST_ANSWERS_IN_A_ROW = 3;

    /**
     * A rotation younger than this is two requests racing, not a lost answer:
     * a phone tries again only after its own request timed out.
     */
    public const LOST_ANSWER_SETTLE_SECONDS = 2;

    /**
     * Whether $jti is the refresh token a live session's last rotation
     * replaced, and that rotation's successor was never used to refresh: an
     * answer that got lost on its way to a phone (WHIT-1981). Only for an
     * app's session in the token's own workspace; not after the session ended
     * (revoked, expired) or LOST_ANSWERS_IN_A_ROW times in a row.
     */
    public function isLostAnswer(string $jti, int $tenantId): bool
    {
        return $this->lostAnswerEnds($jti, $tenantId) !== null;
    }

    /**
     * When the session a lost answer belongs to ends ('Y-m-d H:i:s'), or null
     * when $jti is not one ({@see isLostAnswer()}). A recovered pair never
     * outlives it.
     */
    public function lostAnswerEnds(string $jti, int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT expires_at FROM sessions
              WHERE tenant_id = :tenant AND previous_refresh_jti = :jti AND issued_to_app = TRUE
                AND revoked_at IS NULL AND expires_at > NOW()
                AND lost_answers < :most AND rotated_at <= :settled
              LIMIT 1'
        );
        $stmt->execute([
            ':tenant'  => $tenantId,
            ':jti'     => $jti,
            ':most'    => self::LOST_ANSWERS_IN_A_ROW,
            ':settled' => self::settled(),
        ]);
        $ends = $stmt->fetchColumn();

        return is_string($ends) && $ends !== '' ? $ends : null;
    }

    /**
     * The answer to the refresh that presented $oldJti was lost (WHIT-1981):
     * the session takes the new pair, its never-used successor pair is
     * revoked, and the count of lost answers goes up. Its end stays where it
     * was: a recovery never makes a session live longer. One UPDATE matched on
     * the successor's jti is the claim, as in {@see rotate()}: of two requests
     * with one old token, only the first gets a live pair. The claim and the
     * revocations are one transaction (joining one already open): if any
     * part fails, nothing changed and the phone can try again. False when the
     * session no longer qualifies.
     */
    public function recoverLostAnswer(
        string $oldJti,
        string $newAccessJti,
        string $newRefreshJti,
        int $tenantId,
        ?int $tokenEpoch = null,
    ): bool {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $won = $this->claimLostAnswer($oldJti, $newAccessJti, $newRefreshJti, $tenantId, $tokenEpoch);
            if ($own) {
                $won ? $this->db->commit() : $this->db->rollBack();
            }

            return $won;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    private function claimLostAnswer(
        string $oldJti,
        string $newAccessJti,
        string $newRefreshJti,
        int $tenantId,
        ?int $tokenEpoch,
    ): bool {
        $read = $this->db->prepare(
            'SELECT id, access_jti, refresh_jti, expires_at FROM sessions
              WHERE tenant_id = :tenant AND previous_refresh_jti = :jti AND issued_to_app = TRUE
                AND revoked_at IS NULL AND expires_at > NOW()
                AND lost_answers < :most AND rotated_at <= :settled'
        );
        $read->execute([
            ':tenant'  => $tenantId,
            ':jti'     => $oldJti,
            ':most'    => self::LOST_ANSWERS_IN_A_ROW,
            ':settled' => self::settled(),
        ]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $unusedRefresh = (string) $row['refresh_jti'];
        $ends = (string) $row['expires_at'];
        $unusedAccess = $row['access_jti'] !== null ? (string) $row['access_jti'] : null;

        // Matched by the session's own id and the successor just read: a racing
        // request finds refresh_jti already changed and updates nothing.
        $claim = $this->db->prepare(
            'UPDATE sessions
                SET refresh_jti = :new_refresh, access_jti = :new_access,
                    last_seen_at = NOW(),
                    rotated_at = :rotated_at, token_epoch = :token_epoch,
                    lost_answers = lost_answers + 1
              WHERE tenant_id = :tenant AND id = :id AND refresh_jti = :unused AND previous_refresh_jti = :old
                AND issued_to_app = TRUE AND revoked_at IS NULL AND lost_answers < :most AND rotated_at <= :settled'
        );
        $claim->execute([
            ':tenant'      => $tenantId,
            ':new_refresh' => $newRefreshJti,
            ':new_access'  => $newAccessJti,
            ':rotated_at'  => date('Y-m-d H:i:s'),
            ':token_epoch' => $tokenEpoch,
            ':id'          => (int) $row['id'],
            ':unused'      => $unusedRefresh,
            ':old'         => $oldJti,
            ':most'        => self::LOST_ANSWERS_IN_A_ROW,
            ':settled'     => self::settled(),
        ]);
        if ($claim->rowCount() === 0) {
            return false;
        }

        // The successor nobody received dies now, both halves: whoever does
        // hold it shows themselves at its next use, which ends the session.
        $revoke = $this->db->prepare(
            'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING'
        );
        $revoke->execute([$unusedRefresh, $ends]);
        if ($unusedAccess !== null && $unusedAccess !== '') {
            $revoke->execute([$unusedAccess, date('Y-m-d H:i:s', time() + 3600)]);
        }

        return true;
    }

    private static function settled(): string
    {
        return date('Y-m-d H:i:s', time() - self::LOST_ANSWER_SETTLE_SECONDS);
    }

    /**
     * The session whose refresh jti is $refreshJti, and how many answers in a
     * row it has lost.
     *
     * @return array{session: int, in_a_row: int}|null
     */
    public function lostAnswerState(string $refreshJti): ?array
    {
        // @tenant-guard-ignore: matched by the caller's own current refresh jti, unique platform-wide.
        $stmt = $this->db->prepare('SELECT id, lost_answers FROM sessions WHERE refresh_jti = ? LIMIT 1');
        $stmt->execute([$refreshJti]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? ['session' => (int) $row['id'], 'in_a_row' => (int) $row['lost_answers']] : null;
    }

    /**
     * The family id of the live session whose current access or refresh jti is
     * $jti, or null when there is none (or it predates families).
     */
    public function familyOf(string $jti): ?string
    {
        // @tenant-guard-ignore: matched by the caller's own current jti (access OR refresh), unique platform-wide.
        $stmt = $this->db->prepare(
            'SELECT family FROM sessions
              WHERE (refresh_jti = :jti OR access_jti = :jti) AND revoked_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([':jti' => $jti]);
        $family = $stmt->fetchColumn();

        return is_string($family) && $family !== '' ? $family : null;
    }

    /**
     * A refresh token that was already rotated away came back (#2264, #2191).
     *
     * Its session is found by the token's `fam` claim, or, for a token minted
     * before families, by being the session's previous refresh jti. If it is the
     * token the last rotation replaced and that rotation was under
     * REUSE_GRACE_SECONDS ago, it is two tabs racing: 'grace', nothing changes.
     * Any other reuse means two holders of one family, so the whole session is
     * revoked (both current jtis blacklisted, the row stamped): 'revoked'.
     * 'already_revoked' and 'unknown' change nothing. A live session's own current
     * token is 'unknown' too: it was retired a moment ago and never used twice.
     *
     * 'ended' changes nothing either and is no reuse at all: the session was
     * closed (a suspension, a sign-out, an administrator) and the browser that
     * was still open came back with the token it held (WHIT-2131).
     *
     * @return 'grace'|'revoked'|'already_revoked'|'ended'|'unknown'
     */
    public function onRefreshReuse(string $jti, ?string $family, ?int $now = null): string
    {
        $now ??= time();

        if ($family !== null && $family !== '') {
            // @tenant-guard-ignore: family is a 128-bit random id carried by the caller's own signed refresh token, unique platform-wide.
            $stmt = $this->db->prepare(
                'SELECT id, access_jti, refresh_jti, expires_at, previous_refresh_jti, rotated_at, revoked_at
                   FROM sessions WHERE family = ? ORDER BY id DESC LIMIT 1'
            );
            $stmt->execute([$family]);
        } else {
            // @tenant-guard-ignore: matched by a refresh jti from the caller's own signed token; jtis are unique platform-wide.
            $stmt = $this->db->prepare(
                'SELECT id, access_jti, refresh_jti, expires_at, previous_refresh_jti, rotated_at, revoked_at
                   FROM sessions WHERE previous_refresh_jti = ? OR refresh_jti = ? ORDER BY id DESC LIMIT 1'
            );
            $stmt->execute([$jti, $jti]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return 'unknown';
        }
        $rotatedAt = is_string($row['rotated_at']) ? strtotime($row['rotated_at']) : false;
        $racing = $row['previous_refresh_jti'] === $jti
            && $rotatedAt !== false
            && $now - $rotatedAt <= self::REUSE_GRACE_SECONDS;
        if ($row['revoked_at'] !== null) {
            return $racing || $row['refresh_jti'] === $jti ? 'ended' : 'already_revoked';
        }
        if ($racing) {
            return 'grace';
        }
        if ($row['refresh_jti'] === $jti) {
            // Never rotated away, so nobody used it: a password change, a sign-out or a
            // move to another workspace has retired it and is about to write the row.
            // A second tab that comes in between ends nothing.
            return 'unknown';
        }

        $this->blacklistAndStamp(
            (int) $row['id'],
            $row['access_jti'] !== null ? (string) $row['access_jti'] : null,
            (string) $row['refresh_jti'],
            (string) $row['expires_at']
        );

        return 'revoked';
    }

    /**
     * Rotate an existing session in place: the family whose CURRENT access OR
     * refresh jti is $matchJti adopts the freshly-minted access + refresh jtis
     * and its last_seen / expiry are bumped. Returns false when no active row
     * matched (a session that predates this feature, or was already revoked) —
     * the caller keeps working; it simply is not (yet) listed.
     *
     * Matching on EITHER jti is deliberate: the refresh flow presents a refresh
     * token (so $matchJti is the current refresh_jti), while the re-mint flows
     * (switch-tenant / password-change / logout-others) authenticate with an
     * access token (so $matchJti is the current access_jti). Both jtis are
     * 128-bit-random platform-wide unique, so this never rotates the wrong row.
     *
     * The access token being replaced is revoked too (WHIT-905). Otherwise it kept
     * working until it expired, so signing out, which revokes only the tokens it
     * is handed, left an older access token alive for up to 15 minutes.
     *
     * The row moves to the workspace the new tokens act in (#2218): after a
     * switch-tenant it kept the sign-in workspace, so the person's own session
     * vanished from GET /api/v1/me/sessions in the new one and could not be
     * revoked there. Null keeps the row's workspace.
     *
     * @param string $matchJti  The caller's CURRENT access or refresh jti.
     * @param string $expiresAt 'Y-m-d H:i:s' of the new refresh token's expiry.
     * @param int|null $tokenEpoch The epoch the new tokens carry (WHIT-1521).
     * @param bool     $app        The live token came from the header or body in
     *                             token mode: the session belongs to an app
     *                             from now on (WHIT-1981). Never set back.
     */
    public function rotate(
        string $matchJti,
        string $newAccessJti,
        string $newRefreshJti,
        string $expiresAt,
        ?int $tenantId = null,
        ?string $family = null,
        ?int $tokenEpoch = null,
        bool $app = false,
    ): bool {
        // @tenant-guard-ignore: matched by the caller's own current jti (access OR refresh), unique platform-wide.
        $previous = $this->db->prepare(
            'SELECT access_jti, refresh_jti FROM sessions
              WHERE (refresh_jti = :match OR access_jti = :match) AND revoked_at IS NULL'
        );
        $previous->execute([':match' => $matchJti]);
        $previousRow = $previous->fetch(PDO::FETCH_ASSOC);
        if (!is_array($previousRow)) {
            return false;
        }
        $replacedAccessJti = $previousRow['access_jti'];
        $replacedRefreshJti = (string) $previousRow['refresh_jti'];

        // Matched by the caller's own current jti (access OR refresh) — each is a platform-wide UNIQUE handle, so it cannot touch another tenant's session row.
        $stmt = $this->db->prepare(
            'UPDATE sessions
                SET refresh_jti = :new_refresh, access_jti = :new_access,
                    last_seen_at = NOW(), expires_at = :expires_at,
                    previous_refresh_jti = :replaced_refresh, rotated_at = :rotated_at,
                    token_epoch = :token_epoch, lost_answers = 0'
                . ($app ? ', issued_to_app = TRUE' : '')
                . ($tenantId !== null ? ', tenant_id = :tenant_id' : '')
                . ($family !== null ? ', family = :family' : '') . '
              WHERE refresh_jti = :replaced_refresh AND revoked_at IS NULL'
        );
        // Matched on the refresh jti just read, so of two requests racing on one
        // token only the first rotates; the other gets false (#2264).
        $params = [
            ':new_refresh'      => $newRefreshJti,
            ':new_access'       => $newAccessJti,
            ':expires_at'       => $expiresAt,
            ':replaced_refresh' => $replacedRefreshJti,
            ':rotated_at'       => date('Y-m-d H:i:s'),
            ':token_epoch'      => $tokenEpoch,
        ];
        if ($family !== null) {
            $params[':family'] = $family;
        }
        if ($tenantId !== null) {
            $params[':tenant_id'] = $tenantId;
        }
        $stmt->execute($params);
        $rotated = $stmt->rowCount() > 0;

        if ($rotated && is_string($replacedAccessJti) && $replacedAccessJti !== '' && $replacedAccessJti !== $newAccessJti) {
            // Kept until well past any access token's 15-minute life, then swept.
            $this->db->prepare(
                'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING'
            )->execute([$replacedAccessJti, date('Y-m-d H:i:s', time() + 3600)]);
        }

        return $rotated;
    }

    /**
     * Whether $refreshJti is the CURRENT refresh jti of a session that is not
     * revoked and not expired. handleRefresh() requires it (#2265), so a
     * refresh token rotates only inside a recorded, revocable session.
     */
    public function isLiveRefresh(string $refreshJti): bool
    {
        // @tenant-guard-ignore: refresh_jti is a 128-bit random handle unique platform-wide, carried by the caller's own validated refresh token.
        $stmt = $this->db->prepare(
            'SELECT 1 FROM sessions
              WHERE refresh_jti = ? AND revoked_at IS NULL AND expires_at > NOW()
              LIMIT 1'
        );
        $stmt->execute([$refreshJti]);

        return $stmt->fetchColumn() !== false;
    }

    /** The same for an access jti: switching workspace moves only a listed session on. */
    public function isLiveAccess(string $accessJti): bool
    {
        // @tenant-guard-ignore: access_jti is a 128-bit random handle unique platform-wide, carried by the caller's own validated access token.
        $stmt = $this->db->prepare(
            'SELECT 1 FROM sessions
              WHERE access_jti = ? AND revoked_at IS NULL AND expires_at > NOW()
              LIMIT 1'
        );
        $stmt->execute([$accessJti]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The live session an access or refresh jti belongs to now, by its id, which
     * stays the same when the tokens are renewed (WHIT-2175); null: none.
     */
    public function liveIdOf(string $jti): ?int
    {
        // @tenant-guard-ignore: matched by a jti of the caller's own validated token; jtis are 128-bit random handles unique platform-wide.
        $stmt = $this->db->prepare(
            'SELECT id FROM sessions
              WHERE (access_jti = :jti OR refresh_jti = :jti) AND revoked_at IS NULL AND expires_at > NOW()
              LIMIT 1'
        );
        $stmt->execute([':jti' => $jti]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Whether this session of this person has not ended since (WHIT-2175). */
    public function isLive(int $id, int $profileId): bool
    {
        // @tenant-guard-ignore: one session by its id, for the person it belongs to, whichever workspace it is in.
        $stmt = $this->db->prepare('SELECT 1 FROM sessions WHERE id = ? AND profile_id = ? AND revoked_at IS NULL AND expires_at > NOW()');
        $stmt->execute([$id, $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /** A sign-in older than this no longer has a moment after it. */
    public const AFTER_SIGN_IN_SECONDS = 600;

    /**
     * Take the moment after this sign-in, once (WHIT-1798): true for the first
     * caller within AFTER_SIGN_IN_SECONDS of signing in, false for everyone
     * after. Of two tabs asking together only one gets it. Changing workspace or
     * renewing the session keeps the row, so neither gives a second one.
     */
    public function takeAfterSignIn(string $accessJti, int $profileId, ?int $now = null): bool
    {
        $now ??= time();
        // @tenant-guard-ignore: matched by the caller's own current access jti, unique platform-wide.
        $stmt = $this->db->prepare(
            'UPDATE sessions SET after_sign_in_at = :now
              WHERE access_jti = :jti AND profile_id = :profile_id AND revoked_at IS NULL
                AND after_sign_in_at IS NULL AND created_at > :since'
        );
        $stmt->execute([
            ':now'        => date('Y-m-d H:i:s', $now),
            ':jti'        => $accessJti,
            ':profile_id' => $profileId,
            ':since'      => date('Y-m-d H:i:s', $now - self::AFTER_SIGN_IN_SECONDS),
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * List a profile+tenant's active (non-revoked, non-expired) sessions, newest
     * first, flagging the caller's own current session (matched by access jti).
     *
     * @return list<array<string, mixed>>
     */
    public function listForProfile(int $profileId, int $tenantId, ?string $currentAccessJti): array
    {
        $stmt = $this->db->prepare("
            SELECT s.id, s.access_jti, s.user_agent, s.ip_address, s.created_at, s.last_seen_at, s.expires_at
            FROM   sessions s
            WHERE  s.profile_id = ?
              AND  s.tenant_id = ?
              AND  s.revoked_at IS NULL
              AND  s.expires_at > NOW()
            ORDER BY s.last_seen_at DESC
        ");
        $stmt->execute([$profileId, $tenantId]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map(static function (array $row) use ($currentAccessJti): array {
            $accessJti = $row['access_jti'] !== null ? (string) $row['access_jti'] : null;
            $userAgent = $row['user_agent'] !== null ? (string) $row['user_agent'] : null;
            return [
                'id'           => (int) $row['id'],
                'user_agent'   => $userAgent,
                // Friendly label parsed from the UA ("Chrome on Windows") for the
                // sessions/devices UI, so it need not render the raw string (WC-b3330495).
                'device'       => \Whity\Core\Http\DeviceLabel::fromUserAgent($userAgent),
                'ip_address'   => $row['ip_address'] !== null ? (string) $row['ip_address'] : null,
                'created_at'   => (string) $row['created_at'],
                'last_seen_at' => (string) $row['last_seen_at'],
                'expires_at'   => (string) $row['expires_at'],
                'current'      => $currentAccessJti !== null && $accessJti === $currentAccessJti,
            ];
        }, $rows));
    }

    /**
     * Revoke one session by id (ownership-gated): blacklist its current jtis and
     * stamp revoked_at. Returns false when the id does not exist, is already
     * revoked, or belongs to a different profile/tenant.
     */
    public function revokeById(int $id, int $profileId, int $tenantId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT access_jti, refresh_jti, expires_at FROM sessions
             WHERE id = ? AND profile_id = ? AND tenant_id = ? AND revoked_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([$id, $profileId, $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }

        $this->blacklistAndStamp(
            $id,
            $row['access_jti'] !== null ? (string) $row['access_jti'] : null,
            (string) $row['refresh_jti'],
            (string) $row['expires_at']
        );

        return true;
    }

    /**
     * Revoke every active session for a profile+tenant EXCEPT the caller's own,
     * identified by its current access jti ($keepAccessJti). Blacklists each
     * revoked session's jtis. Returns the number of sessions revoked. Used by the
     * "revoke all other sessions" API and, for list accuracy, by logout-others.
     */
    public function revokeAllExcept(int $profileId, int $tenantId, string $keepAccessJti): int
    {
        $stmt = $this->db->prepare(
            'SELECT id, access_jti, refresh_jti, expires_at FROM sessions
             WHERE profile_id = ? AND tenant_id = ? AND revoked_at IS NULL
               AND (access_jti IS NULL OR access_jti != ?)'
        );
        $stmt->execute([$profileId, $tenantId, $keepAccessJti]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $this->blacklistAndStamp(
                (int) $row['id'],
                $row['access_jti'] !== null ? (string) $row['access_jti'] : null,
                (string) $row['refresh_jti'],
                (string) $row['expires_at']
            );
        }

        return count($rows);
    }

    /**
     * Revoke every active session a profile holds, in every workspace. Used
     * when the account is deactivated (#2238): deactivation is a global switch
     * on the profile, so its sessions end everywhere. Returns the number revoked.
     */
    public function revokeAllForProfile(int $profileId): int
    {
        // @tenant-guard-ignore: deactivation is a GLOBAL profile switch (ADR 0005 §1); every session of this one profile ends, whatever workspace it is in.
        $stmt = $this->db->prepare(
            'SELECT id, access_jti, refresh_jti, expires_at FROM sessions
             WHERE profile_id = ? AND revoked_at IS NULL'
        );
        $stmt->execute([$profileId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $this->blacklistAndStamp(
                (int) $row['id'],
                $row['access_jti'] !== null ? (string) $row['access_jti'] : null,
                (string) $row['refresh_jti'],
                (string) $row['expires_at']
            );
        }

        return count($rows);
    }

    /**
     * Revoke the session whose CURRENT access or refresh jti is $jti: both of
     * its jtis are listed in revoked_tokens and the row is stamped. Used on
     * sign-out (#2264), so signing out with only the access token also ends the
     * paired 7-day refresh token, and the session leaves the list. Returns false
     * when no live row matched.
     */
    public function revokeByJti(string $jti): bool
    {
        // @tenant-guard-ignore: matched by a jti the caller presented on sign-out; jtis are 128-bit random handles unique platform-wide.
        $stmt = $this->db->prepare(
            'SELECT id, access_jti, refresh_jti, expires_at FROM sessions
              WHERE (access_jti = :jti OR refresh_jti = :jti) AND revoked_at IS NULL
              LIMIT 1'
        );
        $stmt->execute([':jti' => $jti]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return false;
        }

        $this->blacklistAndStamp(
            (int) $row['id'],
            $row['access_jti'] !== null ? (string) $row['access_jti'] : null,
            (string) $row['refresh_jti'],
            (string) $row['expires_at']
        );

        return true;
    }

    /**
     * Blacklist a session's current jti(s) into the shared revoked_tokens table
     * (so validateAccessToken rejects them immediately), stamp revoked_at, and
     * stop push to the devices it turned on (WHIT-1521).
     */
    private function blacklistAndStamp(int $id, ?string $accessJti, string $refreshJti, string $expiresAt): void
    {
        $ins = $this->db->prepare(
            'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING'
        );
        if ($accessJti !== null && $accessJti !== '') {
            $ins->execute([$accessJti, $expiresAt]);
        }
        $ins->execute([$refreshJti, $expiresAt]);

        // @tenant-guard-ignore: $id was resolved from a profile_id+tenant_id-scoped SELECT by the caller (revokeById / revokeAllExcept), so this by-id update is already tenant-bounded.
        $this->db->prepare('UPDATE sessions SET revoked_at = NOW() WHERE id = ?')->execute([$id]);
        (new PushSubscriptionRepository($this->db))->forgetSession($id);
        // A phone paired with a desktop from this session stops relaying (ADR 0006, WHIT-1672).
        \Whity\Core\Remote\RemoteRelay::forgetSession($this->db, $id);
    }
}
