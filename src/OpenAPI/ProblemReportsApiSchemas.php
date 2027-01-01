<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

use Whity\Core\ProblemReports\ProblemReports;
use Whity\Core\ProblemReports\ReportFacts;

/**
 * API documentation for "Report a problem" (WHIT-2180). Kept apart from
 * CoreApiSchemas and merged into it. None of it is offered to agents: reports
 * hold personal details and a person's own words.
 */
final class ProblemReportsApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];
    private const TIME = ['type' => 'string', 'format' => 'date-time'];
    private const MANAGE = 'problem_reports:manage';
    private const PLATFORM = 'settings:manage';

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $own = self::data(SchemaBuilder::ref('MyProblemReport'));
        $full = self::data(SchemaBuilder::ref('ProblemReport'));
        $passed = self::data(SchemaBuilder::ref('PassedOnProblemReport'));
        $gone = [404 => self::error('No such report here')];
        $fix = [422 => self::error('Something to put right: `details.code` says what')];
        $limited = [429 => self::error('Too many in an hour')];
        $picture = [200 => ['description' => 'The picture, drawn again without what a camera adds', 'content' => array_fill_keys(['image/png', 'image/jpeg'], ['schema' => ['type' => 'string', 'format' => 'binary']])]] + $gone;
        $paging = [self::query('page', self::INT, 'From 1'), self::query('per_page', self::INT, 'Up to 100; 25 if left out')];
        $mine = '/api/me/problem-reports';
        $one = '/api/problem-reports/{number:\d+}';
        $platform = '/api/passed-on-problem-reports';

        return [
            self::route('POST', $mine, null, [
                'summary' => 'Report a problem',
                'description' => self::SENDING . ' Codes: `words_too_long`, `words_not_text`, `picture_too_large`, `picture_wrong_type`, `picture_too_many_pixels`, `picture_unreadable`, `picture_unavailable`.',
                'request' => self::report('ProblemReportRequest'),
                'responses' => [201 => self::json('The report', $own), 503 => self::error('Pictures can\'t be taken right now')] + $fix + $limited,
            ]),
            self::route('GET', $mine . '/{number:\d+}', null, [
                'summary' => 'Read a problem you reported',
                'responses' => [200 => self::json('The report and its answers', $own)] + $gone,
            ]),
            self::route('DELETE', $mine . '/{number:\d+}', null, [
                'summary' => 'Delete a problem you reported',
                'description' => 'For everybody, with its picture and answers. It can\'t be undone.',
                'responses' => [204 => ['description' => 'Deleted']] + $gone,
            ]),
            self::route('GET', $mine . '/{number:\d+}/picture', null, ['summary' => 'The picture you sent', 'responses' => $picture]),
            self::route('POST', $mine . '/{number:\d+}/answers', null, [
                'summary' => 'Write back',
                'description' => 'Writing on a closed report opens it again. Codes: `words_empty`, `words_too_long`, `words_not_text`.',
                'request' => 'ProblemReportAnswerRequest',
                'responses' => [201 => self::json('The report', $own)] + $gone + $fix + $limited,
            ]),
            self::route('POST', $mine . '/{number:\d+}/close', null, [
                'summary' => 'Say that it works now',
                'description' => 'Closes the report.',
                'responses' => [200 => self::json('The report', $own)] + $gone,
            ]),
            self::route('GET', '/api/problem-reports', self::MANAGE, [
                'summary' => 'List the problems people reported',
                'description' => 'Of this workspace, newest first.',
                'parameters' => [self::query('status', ['type' => 'string', 'enum' => ['open', 'closed'], 'default' => 'open'], 'Open is new and being looked at'), ...$paging],
                'responses' => [200 => self::json('The reports', self::page('ProblemReportSummary', ['counts' => SchemaBuilder::ref('ProblemReportCounts')]))] + $fix,
            ]),
            self::route('GET', '/api/problem-reports/count', self::MANAGE, [
                'summary' => 'How many reports there are',
                'description' => '`new` is the number beside the menu: reports nobody looked at yet.',
                'responses' => [200 => self::json('The counts', self::data(SchemaBuilder::ref('ProblemReportCounts')))],
            ]),
            self::route('GET', $one, self::MANAGE, ['summary' => 'Read one report', 'responses' => [200 => self::json('The report', $full)] + $gone]),
            self::route('PATCH', $one, self::MANAGE, [
                'summary' => 'Change the status of a report',
                'description' => 'Code: `status_unknown`.',
                'request' => 'ProblemReportStatusRequest',
                'responses' => [200 => self::json('The report', $full)] + $gone + $fix,
            ]),
            self::route('GET', $one . '/picture', self::MANAGE, ['summary' => 'The picture of a report', 'responses' => $picture]),
            self::route('POST', $one . '/answers', self::MANAGE, [
                'summary' => 'Answer a report',
                'description' => 'Somebody signed in hears of it in their Inbox and by email. A visitor gets the answer by email, if they gave an address. Codes: `words_empty`, `words_too_long`, `words_not_text`, `no_way_to_answer`.',
                'request' => 'ProblemReportAnswerRequest',
                'responses' => [
                    201 => self::json('The report', self::object([
                        'data' => SchemaBuilder::ref('ProblemReport'),
                        'emailed' => self::BOOL + ['nullable' => true, 'description' => 'For a visitor: whether the email went. Null for somebody signed in.'],
                    ])),
                    409 => self::error('A visitor who gave no address can\'t be answered'),
                ] + $gone + $fix,
            ]),
            self::route('GET', $one . '/passing-on', self::MANAGE, [
                'summary' => 'See what the platform administrators would read',
                'description' => 'Exactly what they read once it is passed on. Nothing is passed on by reading this.',
                'parameters' => [self::query('picture', self::BOOL + ['default' => true], 'False to leave the picture out')],
                'responses' => [200 => self::json('What they would read', $passed)] + $gone,
            ]),
            self::route('POST', $one . '/passing-on', self::MANAGE, [
                'summary' => 'Pass a report on to the platform administrators',
                'description' => 'They can read it from then on, and nothing else: not who reported it, nor the answers. A second time changes nothing. Code: `picture_choice_missing`.',
                'request' => 'ProblemReportPassOnRequest',
                'responses' => [200 => self::json('The report', $full)] + $gone + $fix,
            ]),
            self::route('GET', $platform, self::PLATFORM, [
                'summary' => 'List the problem reports passed on to you',
                'description' => 'For the platform administrators, in the system workspace. Newest first.',
                'parameters' => $paging,
                'responses' => [200 => self::json('The reports', self::page('PassedOnProblemReportWithId'))],
            ]),
            self::route('GET', $platform . '/{id:\d+}', self::PLATFORM, [
                'summary' => 'Read a problem report passed on to you',
                'responses' => [200 => self::json('The report', self::data(SchemaBuilder::ref('PassedOnProblemReportWithId')))] + $gone,
            ]),
            self::route('GET', $platform . '/{id:\d+}/picture', self::PLATFORM, ['summary' => 'The picture of a report passed on to you', 'responses' => $picture]),
            self::route('POST', '/api/public/problem-reports', null, self::visitor('Report a problem on a workspace\'s own site', 'For a page that only the site\'s address names, such as its sign-in.')),
            self::route('POST', '/api/public/problem-reports/{page:[a-z-]{1,30}}/{key:[A-Za-z0-9_-]{1,255}}', null, self::visitor(
                'Report a problem on a public page',
                '`page` and the `key` in that page\'s address: `form`, `verify`, `manage-booking`, `waitlist-offer`, `quote`, `proposal`, `proposal-scope` and `proposal-questions` with the code of the link; '
                    . '`booking`, `menu`, `chat`, `join` and `customer-area` with the workspace\'s handle.',
            )),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $key = ['type' => 'string', 'maxLength' => ReportFacts::MAX_KEY, 'nullable' => true];
        $person = self::object(['profile_id' => self::INT + ['nullable' => true], 'name' => self::STR]);
        $number = ['number' => self::INT, 'label' => self::STR + ['description' => 'As people say it: P-1041.']];
        $status = ['type' => 'string', 'enum' => ProblemReports::STATUSES];
        $step = [
            'at' => self::TIME,
            'kind' => ['type' => 'string', 'enum' => ReportFacts::KINDS],
            'label' => $key + ['description' => 'What was pressed, as `domain:key` of a text. What was opened may be a route such as /documents/[id].'],
            'count' => self::INT,
            'status' => self::INT + ['nullable' => true, 'description' => 'For a failure: the HTTP status.'],
            'reference' => self::STR + ['nullable' => true, 'description' => 'For a failure: the error reference, such as 7f3a-91c2.'],
        ];
        $facts = [
            'page' => $key + ['description' => 'A route such as /documents/[id], or `domain:key` of a text.'],
            'doing' => $key + ['description' => 'What the person was doing, as `domain:key` of a text.'],
            'steps' => ['type' => 'array', 'maxItems' => ReportFacts::MAX_STEPS, 'items' => SchemaBuilder::ref('ProblemReportStep')],
            'language' => ['type' => 'string', 'enum' => ['en', 'ar']],
            'browser' => self::STR + ['nullable' => true],
            'device' => self::STR + ['nullable' => true],
            'screen' => self::object(['width' => self::INT, 'height' => self::INT]) + ['nullable' => true],
            'version' => self::STR + ['nullable' => true],
            'sent_at' => self::TIME,
        ];
        $answer = ['id' => self::INT, 'from_team' => self::BOOL, 'by' => $person, 'body' => self::STR, 'at' => self::TIME];
        $goes = ['goes_at' => self::TIME + ['description' => 'When it is deleted by itself, as things stand.']];
        $summary = $number + [
            'status' => $status,
            'words' => self::STR,
            'picture' => self::BOOL,
            'reporter' => self::object([
                'kind' => ['type' => 'string', 'enum' => ['member', 'customer', 'visitor'], 'description' => 'A visitor was not signed in.'],
                'profile_id' => self::INT + ['nullable' => true],
                'name' => self::STR + ['nullable' => true],
                'email' => self::STR + ['nullable' => true],
            ]),
            'page' => $facts['page'],
            'sent_at' => self::TIME,
            'closed_at' => self::TIME + ['nullable' => true],
        ];
        $passedOn = [
            'number' => self::INT,
            'words' => self::STR,
            'picture' => self::BOOL,
            'passed_on' => self::object(['workspace' => self::STR, 'by' => self::STR, 'at' => self::TIME]),
        ] + $facts;
        $sent = [
            'words' => ['type' => 'string', 'maxLength' => ReportFacts::MAX_WORDS],
            'page' => $facts['page'],
            'doing' => $facts['doing'],
            'steps' => ['type' => 'array', 'items' => self::object($step, ['at', 'kind']), 'description' => 'The newest ' . ReportFacts::MAX_STEPS . ' are kept.'],
            'language' => $facts['language'],
            'screen' => self::object(['width' => self::INT, 'height' => self::INT]),
            'version' => self::STR,
        ];

        return [
            'ProblemReportStep' => self::object($step),
            'MyProblemReport' => self::object($number + [
                'status' => $status,
                'words' => self::STR,
                'picture' => self::BOOL,
                'answers' => ['type' => 'array', 'items' => self::object(['by' => $person + ['nullable' => true, 'description' => 'Null when the name of the team\'s person is not for you.']] + $answer)],
                'sent_at' => self::TIME,
                'closed_at' => self::TIME + ['nullable' => true],
                'passed_on_at' => self::TIME + ['nullable' => true, 'description' => 'When an admin passed it on to the platform administrators.'],
            ] + $goes),
            'ProblemReportCounts' => self::object(['new' => self::INT, 'open' => self::INT, 'closed' => self::INT]),
            'ProblemReportSummary' => self::object($summary),
            'ProblemReport' => self::object($summary + $facts + [
                'answers' => ['type' => 'array', 'items' => self::object($answer)],
                'can_answer' => self::BOOL + ['description' => 'False for a visitor who gave no address.'],
                'passed_on' => self::object(['by' => $person, 'at' => self::TIME, 'picture' => self::BOOL]) + ['nullable' => true],
            ] + $goes),
            'PassedOnProblemReport' => self::object($passedOn),
            'PassedOnProblemReportWithId' => self::object(['id' => self::INT] + $passedOn),
            'ProblemReportRequest' => self::object($sent, []),
            'PublicProblemReportRequest' => self::object($sent + [
                'email' => ['type' => 'string', 'maxLength' => 254, 'description' => 'Only to get an answer.'],
                'website' => self::STR + ['description' => 'Hidden from people. Send it empty.'],
                'bot_token' => self::STR,
            ], []),
            'ProblemReportAnswerRequest' => self::object(['body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => ReportFacts::MAX_WORDS]]),
            'ProblemReportStatusRequest' => self::object(['status' => $status]),
            'ProblemReportPassOnRequest' => self::object(['picture' => self::BOOL + ['description' => 'Whether the picture goes along.']]),
        ];
    }

    private const SENDING = 'Send JSON, or a form with the JSON in `report` and a PNG or JPG of up to 5 MB in `picture`. A field that is not listed, or a fact in another form, is left out and the report is still taken.';

    /** @return array<string, mixed> */
    private static function visitor(string $summary, string $description): array
    {
        return [
            'summary' => $summary,
            'description' => $description . ' No sign-in. ' . self::SENDING
                . ' Codes: those of a signed-in report, and `no_workspace`, `email_invalid`, `bot_check_needed` (with `provider` and `site_key`), `bot_check_failed`, `bot_check_unavailable`.',
            'request' => self::report('PublicProblemReportRequest'),
            'responses' => [
                201 => self::json('Received', self::data(self::object(['number' => self::INT, 'label' => self::STR, 'answer_by_email' => self::BOOL]))),
                422 => self::error('Something to put right: `details.code` says what'),
                429 => self::error('Too many from one address in an hour, or to one workspace in a day'),
                503 => self::error('Reports, or pictures, can\'t be taken right now'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function report(string $component): array
    {
        return ['required' => true, 'content' => [
            'application/json' => ['schema' => SchemaBuilder::ref($component)],
            'multipart/form-data' => ['schema' => self::object([
                'report' => self::STR + ['description' => 'The same JSON, as text.'],
                'picture' => ['type' => 'string', 'format' => 'binary'],
            ], ['report'])],
        ]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, ?string $permission, array $schema): array
    {
        if (!str_starts_with($path, '/api/public/')) {
            $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Not allowed, or not a person')];
        }

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['problem reports'], 'mcp' => ['expose' => false]] + $schema];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function query(string $name, array $schema, string $description): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => $schema];
    }

    /**
     * @param array<string, mixed> $more
     * @return array<string, mixed>
     */
    private static function page(string $component, array $more = []): array
    {
        return self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref($component)]] + $more + ['page' => self::INT, 'per_page' => self::INT, 'total' => self::INT]);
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
     * @param array<string, mixed> $properties
     * @param list<string>|null $required all of them when left out
     * @return array<string, mixed>
     */
    private static function object(array $properties, ?array $required = null): array
    {
        $required ??= array_keys($properties);

        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }
}
