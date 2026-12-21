<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for the time log (WHIT-1466, design section 44
 * §6). Kept apart from {@see CoreApiSchemas}, which merges these in.
 *
 * MCP: every route is a tool in the `core.timelog` toolset (tag `time-log`). No
 * write declares an undo, so an agent's entry is always a proposal its person
 * approves (section 44 §12).
 */
final class TimeLogApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['time-log'];
        $code = self::data(SchemaBuilder::ref('TimeCode'));
        $entry = self::data(SchemaBuilder::ref('TimeEntry'));
        $notFound = [404 => self::error('Not found, or not yours to see')];
        $refused = [409 => self::error('Not possible in its state: a closed code, a locked entry, no timer running'), 422 => self::error('A value that doesn\'t look right')];
        $range = [
            self::param('from', 'string', 'The first day, YYYY-MM-DD (needed).'),
            self::param('to', 'string', 'The last day, YYYY-MM-DD (needed).'),
            self::param('profile_id', 'string', '`me` (the default), `all`, or a person\'s profile id; anyone but you needs time:read:all.'),
        ];

        return [
            self::route('GET', '/api/time/codes', 'time:log', [
                'summary' => 'List time codes',
                'description' => 'What time can be logged against, in order: the workspace\'s own codes (Client work, Internal, Sales, Training to start with) and one per accepted proposal option. Open ones only unless `closed=true`.',
                'tags' => $tags,
                'parameters' => [
                    self::param('closed', 'string', '`true` to include closed codes.'),
                    self::param('taskaat_task_ref', 'string', 'Only the codes tied to this Taskaat task, such as `ABC-12`.'),
                ],
                'responses' => [200 => self::json('The codes', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('TimeCode')]], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/time/codes', 'settings:write', [
                'summary' => 'Add a time code',
                'description' => 'A short key, a name in one or both languages, and whether its time is billable by default.',
                'tags' => $tags,
                'request' => 'TimeCodeRequest',
                'responses' => [201 => self::json('The code', $code)] + $refused + self::auth(),
            ]),
            self::route('PATCH', '/api/time/codes/{id:\d+}', 'settings:write', [
                'summary' => 'Rename, change or close a time code',
                'description' => 'A closed code keeps its time and takes no new time.',
                'tags' => $tags,
                'request' => 'TimeCodeUpdateRequest',
                'responses' => [200 => self::json('The code', $code)] + $refused + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/time/task-code', 'time:log', [
                'summary' => 'Find or add the time code for a task',
                'description' => 'The code already tied to `taskaat_task_ref` (200), or a new code for it (201), so time can be logged and timed against a Taskaat task. '
                    . 'An open code is preferred over a closed one. Anyone who logs time may ask; renaming or closing it stays with the workspace\'s settings.',
                'tags' => $tags,
                'request' => 'TimeTaskCodeRequest',
                'responses' => [200 => self::json('The task\'s code', $code), 201 => self::json('The new code for the task', $code)] + [422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
            self::route('GET', '/api/time/entries', 'time:log', [
                'summary' => 'List logged time',
                'description' => 'Entries between two days (at most 93), newest first, with the total and billable minutes. Your own unless you hold time:read:all. '
                    . 'With `taskaat_task_ref` the days are optional: left out, all of the task\'s time.',
                'tags' => $tags,
                'parameters' => array_merge($range, [
                    self::param('time_code_id', 'integer', 'Only time against this code.'),
                    self::param('taskaat_task_ref', 'string', 'Only time against the codes tied to this Taskaat task, such as `ABC-12`.'),
                    self::param('billable', 'string', '`true` or `false`: only billable, or only not billable, time.'),
                ]),
                'responses' => [200 => self::json('The entries', self::object([
                    'data' => ['type' => 'array', 'items' => SchemaBuilder::ref('TimeEntry')],
                    'total_minutes' => self::int(), 'billable_minutes' => self::int(),
                ], ['data', 'total_minutes', 'billable_minutes']))] + [403 => self::error('Someone else\'s time needs time:read:all'), 422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
            self::route('POST', '/api/time/entries', 'time:log', [
                'summary' => 'Log time',
                'description' => 'Your own minutes on a day against a code. A day holds at most 24 hours; a closed code takes no new time. Billable follows the code unless given. '
                    . 'The same `external_ref` returns the entry made before (200).',
                'tags' => $tags,
                'request' => 'TimeEntryRequest',
                'responses' => [201 => self::json('The entry', $entry), 200 => self::json('The entry made before with this external_ref', $entry)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/time/entries/{id:\d+}', 'time:log', [
                'summary' => 'Get a time entry',
                'tags' => $tags,
                'responses' => [200 => self::json('The entry', $entry)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/time/entries/{id:\d+}', 'time:log', [
                'summary' => 'Change one of your time entries',
                'description' => 'Its day, minutes, code, billable or note. A locked entry (its month fed an approved hourly rate) can\'t change.',
                'tags' => $tags,
                'request' => 'TimeEntryUpdateRequest',
                'responses' => [200 => self::json('The entry', $entry)] + $refused + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/time/entries/{id:\d+}', 'time:log', [
                'summary' => 'Delete one of your time entries',
                'description' => 'Not a locked one.',
                'tags' => $tags,
                'responses' => [200 => self::json('Deleted', self::data(self::object(['deleted' => self::bool()], ['deleted'])))] + $refused + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/time/timer', 'time:log', [
                'summary' => 'Your running timer',
                'description' => 'The entry a timer is running on, with the minutes so far, or null.',
                'tags' => $tags,
                'responses' => [200 => self::json('The running entry, or null', self::object(['data' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('TimeEntry')]]], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/time/timer/start', 'time:log', [
                'summary' => 'Start a timer',
                'description' => 'On a code, for today. A timer already running is stopped first and comes back as `stopped`.',
                'tags' => $tags,
                'request' => 'TimeTimerRequest',
                'responses' => [201 => self::json('The running entry, and the one stopped', self::data(self::object([
                    'entry' => SchemaBuilder::ref('TimeEntry'),
                    'stopped' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('TimeEntry')]],
                ], ['entry', 'stopped'])))] + $refused + self::auth(),
            ]),
            self::route('POST', '/api/time/timer/stop', 'time:log', [
                'summary' => 'Stop your timer',
                'description' => 'Writes the minutes since it started (at least one) on the day it started.',
                'tags' => $tags,
                'responses' => [200 => self::json('The stopped entry', $entry)] + $refused + self::auth(),
            ]),
            self::route('GET', '/api/time/summary', 'time:log', [
                'summary' => 'Time per person and per code',
                'description' => 'Total and billable minutes between two days (at most 400), per person and per code. Your own unless you hold time:read:all.',
                'tags' => $tags,
                'parameters' => $range,
                'responses' => [200 => self::json('The summary', self::data(SchemaBuilder::ref('TimeSummary')))] + [403 => self::error('Someone else\'s time needs time:read:all'), 422 => self::error('A value that doesn\'t look right')] + self::auth(),
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $names = self::object(['en' => self::str(), 'ar' => self::str()], []);
        $name = ['description' => 'Text, or {"en": …, "ar": …}. Text alone is English.', 'oneOf' => [self::str(), $names]];
        $minutesLine = [
            'minutes' => self::int() + ['description' => 'All time logged.'],
            'billable_minutes' => self::int() + ['description' => 'The billable part.'],
        ];

        return [
            'TimeCode' => self::object([
                'id' => self::int(),
                'code' => self::str() + ['description' => 'A short key, such as `client` or `internal`.'],
                'name' => self::str(), 'names' => $names,
                'kind' => self::str() + ['description' => '`general`, or `proposal_item` for an accepted proposal option.'],
                'billable' => self::bool() + ['description' => 'Whether time against it is billable by default.'],
                'proposal_item_id' => self::int(true),
                'taskaat_task_ref' => self::str(true) + ['description' => 'The Taskaat task the code is for, if any.'],
                'contact_id' => self::int(true),
                'position' => self::int(),
                'closed_at' => self::str(true) + ['description' => 'When it was closed; a closed code takes no new time.'],
            ], ['id', 'code', 'name', 'names', 'kind', 'billable', 'position', 'closed_at']),
            'TimeCodeRequest' => self::object([
                'code' => self::str() + ['maxLength' => 40, 'description' => 'A short key: lowercase letters, digits, dots, dashes or underscores.'],
                'name' => $name,
                'billable' => self::bool() + ['description' => 'Whether time against it is billable by default. False when left out.'],
                'contact_id' => self::int(true) + ['description' => 'The customer it is for, if any.'],
            ], ['code', 'name']),
            'TimeTaskCodeRequest' => self::object([
                'taskaat_task_ref' => self::str() + ['maxLength' => 128, 'description' => 'The Taskaat task, such as `ABC-12`.'],
                'name' => $name + ['description' => 'The name for a new code; the task ref when left out. Text, or {"en": …, "ar": …}.'],
                'billable' => self::bool() + ['description' => 'Whether a new code\'s time is billable by default. False when left out.'],
            ], ['taskaat_task_ref']),
            'TimeCodeUpdateRequest' => self::object([
                'name' => $name,
                'billable' => self::bool() + ['description' => 'The default for new entries; entries already logged keep theirs.'],
                'closed' => self::bool() + ['description' => 'True to close it, false to open it again.'],
            ], []),
            'TimeEntry' => self::object([
                'id' => self::int(),
                'profile_id' => self::int(), 'person_name' => self::str(true),
                'work_date' => self::str() + ['format' => 'date', 'description' => 'The day, YYYY-MM-DD.'],
                'minutes' => self::int() + ['description' => 'Minutes worked; while a timer runs, the minutes so far.'],
                'time_code_id' => self::int(), 'code' => self::str(), 'code_name' => self::str(), 'code_names' => $names,
                'billable' => self::bool(),
                'note' => self::str(),
                'source' => self::str() + ['description' => '`manual`, `timer`, `agent` or `plugin`.'],
                'running_since' => self::str(true) + ['description' => 'While a timer runs: when it started, UTC.'],
                'locked' => self::bool() + ['description' => 'True once its month fed an approved hourly rate; it can\'t change.'],
                'agent_id' => self::int(true), 'external_ref' => self::str(true),
                'created_at' => self::str(),
            ], ['id', 'profile_id', 'work_date', 'minutes', 'time_code_id', 'code', 'code_name', 'billable', 'note', 'source', 'running_since', 'locked', 'created_at']),
            'TimeEntryRequest' => self::object([
                'work_date' => self::str() + ['format' => 'date', 'description' => 'The day worked, YYYY-MM-DD; not later than tomorrow.'],
                'minutes' => self::int() + ['minimum' => 1, 'maximum' => 1440, 'description' => 'Minutes worked, such as 90 for an hour and a half.'],
                'time_code_id' => self::int() + ['description' => 'What the time was for: an open code from GET /api/time/codes.'],
                'billable' => self::bool() + ['description' => 'Whether it is billable; the code\'s default when left out.'],
                'note' => self::str() + ['maxLength' => 1000, 'description' => 'What was done, in a few words.'],
                'external_ref' => self::str(true) + ['maxLength' => 128, 'description' => 'Your own reference: the same one returns the entry made before.'],
            ], ['work_date', 'minutes', 'time_code_id']),
            'TimeEntryUpdateRequest' => self::object([
                'work_date' => self::str() + ['format' => 'date', 'description' => 'The day worked, YYYY-MM-DD.'],
                'minutes' => self::int() + ['minimum' => 1, 'maximum' => 1440, 'description' => 'Minutes worked.'],
                'time_code_id' => self::int() + ['description' => 'Another open code; billable then follows it unless given.'],
                'billable' => self::bool() + ['description' => 'Whether it is billable.'],
                'note' => self::str() + ['maxLength' => 1000, 'description' => 'What was done.'],
            ], []),
            'TimeTimerRequest' => self::object([
                'time_code_id' => self::int() + ['description' => 'What the time is for: an open code.'],
                'note' => self::str() + ['maxLength' => 1000, 'description' => 'What you are working on.'],
                'work_date' => self::str() + ['format' => 'date', 'description' => 'Your own today, YYYY-MM-DD; the workspace\'s when left out.'],
            ], ['time_code_id']),
            'TimeSummary' => self::object([
                'from' => self::str(), 'to' => self::str(),
                'total_minutes' => self::int(), 'billable_minutes' => self::int(),
                'by_person' => ['type' => 'array', 'items' => self::object(['profile_id' => self::int(), 'person_name' => self::str(true)] + $minutesLine, ['profile_id', 'minutes', 'billable_minutes'])],
                'by_code' => ['type' => 'array', 'items' => self::object(['time_code_id' => self::int(), 'code' => self::str(), 'name' => self::str(), 'names' => $names] + $minutesLine, ['time_code_id', 'code', 'name', 'minutes', 'billable_minutes'])],
            ], ['from', 'to', 'total_minutes', 'billable_minutes', 'by_person', 'by_code']),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => $schema];
    }

    /** @return array<string, mixed> */
    private static function param(string $name, string $type, string $description): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => ['type' => $type]];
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
        return ['description' => $description, 'content' => ['application/json' => ['schema' => SchemaBuilder::ref('Error')]]];
    }

    /** @return array<int, array<string, mixed>> */
    private static function auth(): array
    {
        return [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function data(array $item): array
    {
        return self::object(['data' => $item], ['data']);
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        $schema = ['type' => 'object', 'properties' => $properties];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    private static function int(bool $nullable = false): array
    {
        return $nullable ? ['type' => 'integer', 'nullable' => true] : ['type' => 'integer'];
    }

    /** @return array<string, mixed> */
    private static function str(bool $nullable = false): array
    {
        return $nullable ? ['type' => 'string', 'nullable' => true] : ['type' => 'string'];
    }

    /** @return array<string, mixed> */
    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }
}
