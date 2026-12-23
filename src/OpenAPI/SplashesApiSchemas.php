<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * API documentation for splash screens after sign-in (WHIT-1802, design
 * section 52). Kept apart from CoreApiSchemas and merged into it. None of it is
 * offered to agents: a person writes and publishes what everybody sees.
 */
final class SplashesApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];
    private const DAY = ['type' => 'string', 'format' => 'date', 'nullable' => true];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $splash = self::data(SchemaBuilder::ref('Splash'));
        $settings = self::data(SchemaBuilder::ref('SplashSettings'));
        $notFound = [404 => self::error('No such splash screen in this workspace')];
        $refused = [422 => self::error('Values that need fixing: `fields` says which')];
        $notNow = [409 => self::error('Not possible in the state it is in')];
        $manage = 'splash:manage';

        return [
            self::route('GET', '/api/me/splash', null, [
                'summary' => 'The splash screen waiting for you',
                'description' => 'At most one, or null. Reading it does not mark it as shown. Private people and customers have none.',
                'responses' => [200 => self::json('The splash screen, or null', self::data(['nullable' => true, 'allOf' => [SchemaBuilder::ref('SplashWaiting')]]))],
            ]),
            self::route('POST', '/api/me/splash/{id:\d+}', null, [
                'summary' => 'Say what you did with a splash screen',
                'description' => '`shown` when it opened. `opened` (the button) and `dismissed` end it for you; `later` keeps it for your next sign-in. `not_now` is easy mode\'s: later the first time, dismissed the second.',
                'request' => 'SplashAnswerRequest',
                'responses' => [204 => ['description' => 'Kept']] + $notFound + $refused,
            ]),
            self::route('GET', '/api/splashes', $manage, [
                'summary' => 'List the workspace\'s splash screens',
                'description' => 'Newest first, with totals. Never who saw one. In the system workspace, the operator\'s for every workspace.',
                'responses' => [200 => self::json('The splash screens', self::data(self::list(SchemaBuilder::ref('Splash'))))],
            ]),
            self::route('POST', '/api/splashes', $manage, [
                'summary' => 'Make a splash screen',
                'description' => 'A draft: nobody sees it until it is published. It may be unfinished.',
                'request' => 'SplashRequest',
                'responses' => [201 => self::json('The draft', $splash)] + $refused,
            ]),
            self::route('GET', '/api/splashes/settings', $manage, [
                'summary' => 'Read which of the operator\'s splash screens show here, and the roles to choose from',
                'responses' => [200 => self::json('What shows, and whether the plan lets the workspace choose', $settings)],
            ]),
            self::route('PUT', '/api/splashes/settings', $manage, [
                'summary' => 'Choose which of the operator\'s splash screens show here',
                'description' => 'By kind; what you leave out stays. Needs a plan with `splash.hide_news`: without it every kind shows, and the choice is kept for later. A required notice always shows.',
                'request' => 'SplashSettingsRequest',
                'responses' => [200 => self::json('The choice', $settings)] + $refused,
            ]),
            self::route('GET', '/api/splashes/{id:\d+}', $manage, [
                'summary' => 'Read a splash screen and its totals',
                'responses' => [200 => self::json('The splash screen', $splash)] + $notFound,
            ]),
            self::route('PATCH', '/api/splashes/{id:\d+}', $manage, [
                'summary' => 'Change a splash screen',
                'description' => 'What you leave out stays as it is. A published one must stay complete. An ended one can\'t change: copy it.',
                'request' => 'SplashRequest',
                'responses' => [200 => self::json('The splash screen', $splash)] + $notFound + $notNow + $refused,
            ]),
            self::route('DELETE', '/api/splashes/{id:\d+}', $manage, [
                'summary' => 'Delete a draft or an ended splash screen, with its totals',
                'responses' => [200 => self::json('Deleted', self::data(self::object(['id' => self::INT, 'deleted' => self::BOOL])))] + $notFound + $notNow,
            ]),
            self::route('POST', '/api/splashes/{id:\d+}/picture', $manage, [
                'summary' => 'Upload the picture of a splash screen',
                'description' => 'PNG, JPEG or WebP, up to 5 MB, in the field `file`. Replaces the one it had.',
                'request' => ['required' => true, 'content' => ['multipart/form-data' => ['schema' => self::object(['file' => self::STR + ['format' => 'binary']])]]],
                'responses' => [200 => self::json('The splash screen', $splash)] + $notFound + $notNow + $refused,
            ]),
            self::route('POST', '/api/splashes/{id:\d+}/publish', $manage, [
                'summary' => 'Publish a splash screen',
                'description' => 'People see it at their next sign-in, from its first day. It needs a picture, a link and every text in one language at least.',
                'responses' => [200 => self::json('The splash screen', $splash)] + $notFound + $notNow + $refused,
            ]),
            self::route('POST', '/api/splashes/{id:\d+}/end', $manage, [
                'summary' => 'End a published splash screen now',
                'responses' => [200 => self::json('The splash screen', $splash)] + $notFound + $notNow,
            ]),
            self::route('POST', '/api/splashes/{id:\d+}/copy', $manage, [
                'summary' => 'Copy a splash screen to a new draft',
                'description' => 'Without its dates and totals. People who dismissed the first one see the copy again.',
                'responses' => [201 => self::json('The draft', $splash)] + $notFound,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $texts = self::object(['en' => SchemaBuilder::ref('SplashTexts'), 'ar' => SchemaBuilder::ref('SplashTexts')]);
        $kind = self::STR + ['nullable' => true, 'enum' => ['required', 'new', 'tips', 'offers', null], 'description' => 'What the operator\'s is; it needs one to be published. `required` shows in every workspace, on every plan, before any other. Null for a workspace\'s own.'];
        $about = self::STR + ['nullable' => true, 'enum' => ['security', 'maintenance', 'terms', 'payment', null], 'description' => 'What a required notice is about. Null for the others.'];
        $reason = self::STR + ['maxLength' => 240, 'description' => 'Why everybody must see a required notice. Kept in the audit log, never shown to the people who see it.'];
        $byKind = static fn (array $of, bool $some = false): array => self::object(['new' => $of, 'tips' => $of, 'offers' => $of], $some ? [] : null);
        $audience = self::STR + ['enum' => ['staff']];
        $reach = self::STR + ['enum' => ['all', 'roles', 'admins'], 'description' => '`roles` are the workspace\'s own; `admins`, those who run each workspace, is for the operator\'s.'];
        $place = self::STR + ['enum' => ['first', 'usual', 'last'], 'description' => 'Its place when several are waiting.'];
        $link = self::STR + ['description' => 'What the button opens: a page in Whity that starts with /, or an https address.'];
        $roles = self::list(self::INT);
        $text = static fn (string $what, int $max): array => self::STR + ['maxLength' => $max, 'description' => $what];
        $fields = [
            'heading' => $text('The heading.', 60),
            'body' => $text('One short paragraph.', 240),
            'button' => $text('The words on the button.', 30),
            'alt' => $text('What the picture shows, read to people who can\'t see it.', 160),
        ];
        $picture = self::STR + ['nullable' => true];

        return [
            'SplashTexts' => self::object($fields),
            'SplashWaiting' => self::object([
                'id' => self::INT,
                'from' => self::STR + ['enum' => ['workspace', 'operator']],
                'required' => self::BOOL + ['description' => 'A required notice: offer Later and I\'ve read it (`dismissed`), never Dismiss. `not_now` always brings it back.'],
                'texts' => self::object(['en' => SchemaBuilder::ref('SplashTexts'), 'ar' => SchemaBuilder::ref('SplashTexts')], []),
                'link' => $link,
                'picture_url' => $picture,
            ]),
            'SplashAnswerRequest' => self::object(['answer' => self::STR + ['enum' => ['shown', 'opened', 'dismissed', 'later', 'not_now']]]),
            'Splash' => self::object([
                'id' => self::INT,
                'status' => self::STR + ['enum' => ['draft', 'published', 'ended'], 'description' => 'One whose last day has passed is ended.'],
                'kind' => $kind,
                'notice_for' => $about,
                'reason' => $reason,
                'audience' => $audience,
                'reach' => $reach,
                'role_ids' => $roles,
                'place' => $place,
                'texts' => $texts,
                'link' => $link,
                'picture_url' => $picture,
                'starts_on' => self::DAY,
                'ends_on' => self::DAY,
                'numbers' => SchemaBuilder::ref('SplashNumbers'),
            ]),
            'SplashNumbers' => self::object(['shown' => self::INT, 'opened' => self::INT, 'dismissed' => self::INT, 'later' => self::INT])
                + ['description' => 'People, not times. Never who.'],
            'SplashRequest' => self::object([
                'start_from' => self::STR + ['description' => 'When making one: the id of a ready-made splash screen, from the settings. Gives what you leave out, and the picture.'],
                'kind' => $kind,
                'notice_for' => $about,
                'reason' => $reason,
                'audience' => $audience,
                'reach' => $reach,
                'role_ids' => $roles,
                'place' => $place,
                'texts' => self::object(['en' => self::object($fields, []), 'ar' => self::object($fields, [])], []),
                'link' => $link,
                'starts_on' => self::DAY + ['description' => 'The first day, in each workspace\'s time zone. From publishing when null.'],
                'ends_on' => self::DAY + ['description' => 'The last day. Until ended when null.'],
            ], []),
            'SplashSettings' => self::object([
                'shows' => $byKind(self::BOOL),
                'may_choose' => self::BOOL + ['description' => 'Whether the plan lets the workspace choose. When not, every kind shows.'],
                'hidden_in' => $byKind(self::INT) + ['nullable' => true, 'description' => 'For the operator: how many workspaces turned each kind off. Never which ones. Null for a workspace.'],
                'roles' => self::list(self::object(['id' => self::INT, 'name' => self::STR])) + ['description' => 'The roles a splash screen can be for.'],
                'ready' => self::list(self::object([
                    'id' => self::STR,
                    'plugin' => self::STR + ['description' => 'The name of the plugin that brings it.'],
                    'heading' => self::object(['en' => self::STR, 'ar' => self::STR]),
                ])) + ['description' => 'Ready-made ones to start from, brought by plugins.'],
            ]),
            'SplashSettingsRequest' => self::object(['shows' => $byKind(self::BOOL, some: true)]),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, ?string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['splash screens'], 'mcp' => ['expose' => false]] + $schema];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function json(string $description, array $schema): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /** @return array<string, mixed> */
    private static function error(string $description): array
    {
        return self::json($description, SchemaBuilder::ref('Error'));
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function data(array $item): array
    {
        return self::object(['data' => $item]);
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function list(array $item): array
    {
        return ['type' => 'array', 'items' => $item];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string>|null $required every one when left out
     * @return array<string, mixed>
     */
    private static function object(array $properties, ?array $required = null): array
    {
        $required ??= array_keys($properties);

        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }
}
