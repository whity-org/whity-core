<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\TokenValidator;
use Whity\Core\Dashboard\ListOrders;
use Whity\Core\EasyMode\EasyModeStart;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * A person's display preferences (design decisions W.3, A.1, A.3).
 *
 *   GET /api/v1/me/display-preferences  — text size, Show technical details, Animations
 *   PUT /api/v1/me/display-preferences  — change any of them
 *
 * Animations (LT.4): full (default), calm (scenes fade in at their end) or off
 * (still). The device's reduce-motion setting means off on top of this.
 *
 * App mode (WHIT-1800): easy, full, or null while the person hasn't chosen,
 * which shows what the workspace starts people with: `appModeStart`, full unless
 * it says otherwise. `askAppMode` is the person's own "ask me after I sign in",
 * and `appModeAsked` whether a workspace of theirs asks at all (WHIT-1812).
 * `appModeOwn`: a plugin on in this workspace brings an easy mode of its own, so
 * core shows neither its easy frame nor the choice here (WHIT-1820).
 *
 * The order of the person's lists in this workspace (WHIT-2151): `inboxOrder` and
 * `responsesOrder`, newest or oldest, null while they haven't chosen.
 *
 * Session-gated and strictly self-scoped: the profile comes from the validated
 * token, never the body. No RBAC permission (self-service, like language).
 */
final class DisplayPreferencesApiHandler
{
    private const TEXT_SIZES = ['standard', 'larger'];

    private const ANIMATIONS = ['full', 'calm', 'off'];

    /** WHIT-1225 (TH.12): Higher contrast, whatever the workspace's theme. */
    private const CONTRASTS = ['standard', 'high'];

    /** WHIT-1800: easy mode or full Whity, in every workspace. */
    private const APP_MODES = ['easy', 'full'];

    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly PDO $db,
        private readonly ?EasyModeStart $easyMode = null,
        private readonly ?ListOrders $orders = null,
    ) {}

    /**
     * @param array<string, mixed> $params
     */
    public function get(Request $request, array $params = []): Response
    {
        $who = $this->resolvePerson($request);
        if ($who === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $who;

        $preferences = $this->read($profileId, $tenantId);
        if ($preferences === null) {
            return Response::error('Unauthenticated', 401);
        }

        return Response::json(['data' => $preferences], 200);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function update(Request $request, array $params = []): Response
    {
        $who = $this->resolvePerson($request);
        if ($who === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $who;

        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('A JSON object is required', 422);
        }

        $textSize = $body['textSize'] ?? null;
        $technical = $body['showTechnicalDetails'] ?? null;
        $animations = $body['animations'] ?? null;
        $contrast = $body['contrast'] ?? null;
        $appMode = $body['appMode'] ?? null;
        $askAppMode = $body['askAppMode'] ?? null;
        $orders = $this->orders === null ? [] : array_filter([
            ListOrders::INBOX => $body['inboxOrder'] ?? null,
            ListOrders::RESPONSES => $body['responsesOrder'] ?? null,
        ], static fn (mixed $order): bool => $order !== null);
        if ($textSize === null && $technical === null && $animations === null && $contrast === null && $appMode === null && $askAppMode === null && $orders === []) {
            return Response::error('Nothing to change', 422);
        }
        if ($textSize !== null && !in_array($textSize, self::TEXT_SIZES, true)) {
            return Response::error('textSize must be standard or larger', 422);
        }
        if ($technical !== null && !is_bool($technical)) {
            return Response::error('showTechnicalDetails must be true or false', 422);
        }
        if ($animations !== null && !in_array($animations, self::ANIMATIONS, true)) {
            return Response::error('animations must be full, calm or off', 422);
        }
        if ($contrast !== null && !in_array($contrast, self::CONTRASTS, true)) {
            return Response::error('contrast must be standard or high', 422);
        }
        if ($appMode !== null && !in_array($appMode, self::APP_MODES, true)) {
            return Response::error('appMode must be easy or full', 422);
        }
        if ($askAppMode !== null && !is_bool($askAppMode)) {
            return Response::error('askAppMode must be true or false', 422);
        }

        foreach ($orders as $order) {
            if (!in_array($order, ListOrders::ORDERS, true)) {
                return Response::error('inboxOrder and responsesOrder must be newest or oldest', 422);
            }
        }
        foreach ($orders as $list => $order) {
            $this->orders?->choose($tenantId, $profileId, $list, $order);
        }

        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($textSize !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET text_size = ? WHERE id = ?');
            $stmt->execute([$textSize, $profileId]);
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($technical !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET show_technical_details = ? WHERE id = ?');
            $stmt->bindValue(1, $technical, PDO::PARAM_BOOL);
            $stmt->bindValue(2, $profileId, PDO::PARAM_INT);
            $stmt->execute();
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($animations !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET animations = ? WHERE id = ?');
            $stmt->execute([$animations, $profileId]);
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($contrast !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET contrast = ? WHERE id = ?');
            $stmt->execute([$contrast, $profileId]);
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($appMode !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET app_mode = ? WHERE id = ?');
            $stmt->execute([$appMode, $profileId]);
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        if ($askAppMode !== null) {
            $stmt = $this->db->prepare('UPDATE profiles SET ask_app_mode = ? WHERE id = ?');
            $stmt->bindValue(1, $askAppMode, PDO::PARAM_BOOL);
            $stmt->bindValue(2, $profileId, PDO::PARAM_INT);
            $stmt->execute();
        }

        return Response::json(['data' => $this->read($profileId, $tenantId)], 200);
    }

    /**
     * @return array{textSize: string, showTechnicalDetails: bool, animations: string, contrast: string, appMode: string|null, askAppMode: bool, appModeStart: string, appModeAsked: bool, appModeOwn: bool, inboxOrder: string|null, responsesOrder: string|null}|null
     */
    private function read(int $profileId, int $tenantId): ?array
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT text_size, show_technical_details, animations, contrast, app_mode, ask_app_mode FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'textSize'             => in_array($row['text_size'], self::TEXT_SIZES, true) ? (string) $row['text_size'] : 'standard',
            'showTechnicalDetails' => filter_var($row['show_technical_details'], FILTER_VALIDATE_BOOLEAN),
            'animations'           => in_array($row['animations'], self::ANIMATIONS, true) ? (string) $row['animations'] : 'full',
            'contrast'             => in_array($row['contrast'] ?? null, self::CONTRASTS, true) ? (string) $row['contrast'] : 'standard',
            'appMode'              => in_array($row['app_mode'] ?? null, self::APP_MODES, true) ? (string) $row['app_mode'] : null,
            'askAppMode'           => filter_var($row['ask_app_mode'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'appModeStart'         => $this->easyMode?->startsWith($profileId, $tenantId) ?? EasyModeStart::FULL,
            'appModeAsked'         => $this->easyMode?->asks($profileId, $tenantId) ?? false,
            'appModeOwn'           => $this->easyMode?->ownIn($tenantId) ?? false,
            'inboxOrder'           => $this->orders?->chosen($tenantId, $profileId, ListOrders::INBOX),
            'responsesOrder'       => $this->orders?->chosen($tenantId, $profileId, ListOrders::RESPONSES),
        ];
    }

    /** @return array{int, int}|null The person, and the workspace they are signed in to (0 when none). */
    private function resolvePerson(Request $request): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            if (stripos($header, 'Bearer ') === 0) {
                $token = trim(substr($header, 7));
                if ($token !== '') {
                    $claims = $this->tokenValidator->validateAccessTokenFromBearer($token);
                }
            }
        }
        $profileId = $claims['profile_id'] ?? null;

        $tenantId = $claims['active_tenant_id'] ?? null;

        return is_int($profileId) && $profileId > 0 ? [$profileId, is_int($tenantId) ? $tenantId : 0] : null;
    }
}
