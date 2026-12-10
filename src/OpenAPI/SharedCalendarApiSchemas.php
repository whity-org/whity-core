<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for the shared calendars (WHIT-1565, design
 * section 49): the workspace's calendar and each unit's, categories, closed
 * days and working days. Kept apart from {@see CoreApiSchemas}, which merges
 * these in.
 *
 * MCP: every route is a tool in the `core.calendar` toolset. No write declares
 * an undo, so an agent's change is always a proposal its person approves.
 */
final class SharedCalendarApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];
    private const DAY = ['type' => 'string', 'format' => 'date'];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $event = self::data(SchemaBuilder::ref('SharedCalendarEvent'));
        $category = self::data(SchemaBuilder::ref('SharedCalendarCategory'));
        $notFound = [404 => self::error('No such record in this workspace, or not one you see')];
        $refused = [409 => self::error('Not possible now: `code` says why'), 422 => self::error('A value that doesn\'t look right: `field` says which')];
        $range = [
            self::param('from', 'string', 'The first day, such as 2026-09-01.', true),
            self::param('to', 'string', 'The last day, such as 2026-12-31. At most 400 days after `from`.', true),
        ];
        $unit = self::param('ou_id', 'integer', 'A unit you see; leave out for the workspace.');

        return [
            self::route('GET', '/api/calendar/shared/calendars', 'calendar:read', [
                'summary' => 'List the shared calendars you see',
                'description' => 'The workspace\'s calendar, and the units whose calendars you see: yours, those below them, and those above them. Says where you may post.',
                'responses' => [200 => self::json('The calendars', self::data(SchemaBuilder::ref('SharedCalendarList')))],
            ]),
            self::route('GET', '/api/calendar/shared/events', 'calendar:read', [
                'summary' => 'List shared calendar events between two days',
                'description' => 'Events of the workspace\'s calendar and of the units you see that touch the days asked for.',
                'parameters' => [...$range, self::param('calendar', 'string', 'Only one calendar: `workspace`, or a unit\'s id.')],
                'responses' => [200 => self::json('The events', self::data(self::list(SchemaBuilder::ref('SharedCalendarEvent'))))] + $refused,
            ]),
            self::route('POST', '/api/calendar/shared/events', 'calendar:read', [
                'summary' => 'Add an event to a shared calendar',
                'description' => 'The workspace\'s calendar needs calendar:shared_manage; a unit\'s needs that, or calendar:unit_post for one of your units or a unit below them. An event in a category that closes is a closure: it must be all day, and it closes those days for bookings, opening hours and working days.',
                'request' => 'SharedCalendarEventRequest',
                'responses' => [201 => self::json('The event', $event)] + $refused,
            ]),
            self::route('GET', '/api/calendar/shared/events/{id:\d+}', 'calendar:read', [
                'summary' => 'Get a shared calendar event',
                'responses' => [200 => self::json('The event', $event)] + $notFound,
            ]),
            self::route('PATCH', '/api/calendar/shared/events/{id:\d+}', 'calendar:read', [
                'summary' => 'Change a shared calendar event',
                'description' => 'What you leave out stays as it is. Moving it to another calendar needs the right to post to both.',
                'request' => 'SharedCalendarEventUpdateRequest',
                'responses' => [200 => self::json('The event', $event)] + $notFound + $refused,
            ]),
            self::route('DELETE', '/api/calendar/shared/events/{id:\d+}', 'calendar:read', [
                'summary' => 'Delete a shared calendar event',
                'description' => 'Deleting a closure opens those days again.',
                'responses' => [200 => self::json('Deleted', self::data(self::object(['id' => self::INT, 'deleted' => self::BOOL])))] + $notFound,
            ]),
            self::route('GET', '/api/calendar/shared/categories', 'calendar:read', [
                'summary' => 'List the shared calendars\' categories',
                'description' => 'In their order, archived ones last. A workspace starts with seven.',
                'responses' => [200 => self::json('The categories', self::data(self::list(SchemaBuilder::ref('SharedCalendarCategory'))))],
            ]),
            self::route('POST', '/api/calendar/shared/categories', 'calendar:shared_manage', [
                'summary' => 'Add a category to the shared calendars',
                'request' => 'SharedCalendarCategoryRequest',
                'responses' => [201 => self::json('The category', $category)] + $refused,
            ]),
            self::route('PATCH', '/api/calendar/shared/categories/{id:\d+}', 'calendar:shared_manage', [
                'summary' => 'Change, archive or bring back a shared calendar category',
                'description' => 'What you leave out stays as it is. Archived categories keep their events.',
                'request' => 'SharedCalendarCategoryUpdateRequest',
                'responses' => [200 => self::json('The category', $category)] + $notFound + $refused,
            ]),
            self::route('GET', '/api/calendar/shared/closed-days', 'calendar:read', [
                'summary' => 'List the days the shared calendars close',
                'description' => 'A day is closed for a unit when the workspace, that unit or a unit above it has a closure that day.',
                'parameters' => [...$range, $unit],
                'responses' => [200 => self::json('The closed days', self::data(self::list(SchemaBuilder::ref('SharedCalendarClosedDay'))))] + $notFound + $refused,
            ]),
            self::route('GET', '/api/calendar/working-days', 'calendar:read', [
                'summary' => 'Count the working days between two days',
                'description' => 'A working day is not a weekend day and not closed for that unit. Both days count. At most 1,100 days.',
                'parameters' => [...$range, $unit],
                'responses' => [200 => self::json('The count, and each day', self::data(SchemaBuilder::ref('SharedCalendarWorkingDays')))] + $notFound + $refused,
            ]),
            self::route('GET', '/api/calendar/working-days/add', 'calendar:read', [
                'summary' => 'Find the day a number of working days after a day',
                'description' => 'Not counting `from` itself, so 1 is the next working day; 0 is `from` when it is a working day.',
                'parameters' => [
                    self::param('from', 'string', 'The day to count from, such as 2026-12-08.', true),
                    self::param('days', 'integer', 'How many working days, 0 to 750.', true),
                    $unit,
                ],
                'responses' => [200 => self::json('The day', self::data(self::object(['from' => self::DAY, 'days' => self::INT, 'date' => self::DAY])))] + $notFound + $refused,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $text = SchemaBuilder::ref('SharedCalendarText');
        $unitNames = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'Each language the unit has a name in, with that name.'];
        $textIn = static fn (string $description): array => ['description' => $description . ' A string, or one per language: {en, ar}.', 'oneOf' => [self::STR, SchemaBuilder::ref('SharedCalendarText')]];
        $colour = self::INT + ['minimum' => 1, 'maximum' => 6, 'description' => 'A colour of the categorical series, 1 to 6.'];
        $time = self::STR + ['pattern' => '^([01]\d|2[0-3]):[0-5]\d$'];
        $event = [
            'ou_id' => self::INT + ['nullable' => true, 'description' => 'The unit whose calendar it is in; null for the workspace calendar.'],
            'category_id' => self::INT + ['description' => 'One of the workspace\'s categories.'],
            'titles' => $textIn('What it is, up to 200 characters.'),
            'notes' => $textIn('More about it, up to 2,000 characters.') + ['nullable' => true],
            'start_date' => self::DAY + ['description' => 'The first day.'],
            'end_date' => self::DAY + ['nullable' => true, 'description' => 'The last day, at most 366 days in all. The first day when left out.'],
            'all_day' => self::BOOL + ['description' => 'True (the default) for whole days; false with start_time and end_time.'],
            'start_time' => $time + ['nullable' => true, 'description' => 'The start on the first day, such as 09:00, in the unit\'s or the workspace\'s zone.'],
            'end_time' => $time + ['nullable' => true, 'description' => 'The end on the last day, such as 11:30.'],
        ];
        $category = [
            'names' => $textIn('What it is called, up to 60 characters.'),
            'colour' => $colour,
            'closes' => self::BOOL + ['description' => 'Whether its all-day events close the day for bookings, opening hours and working days.'],
        ];
        $closure = self::object(['event_id' => self::INT, 'ou_id' => self::INT + ['nullable' => true], 'titles' => $text]);

        return [
            'SharedCalendarText' => self::object(['en' => self::STR, 'ar' => self::STR], []),
            'SharedCalendarEventRequest' => self::object($event, ['category_id', 'titles', 'start_date']),
            'SharedCalendarEventUpdateRequest' => self::object($event, []),
            'SharedCalendarCategoryRequest' => self::object($category, ['names']),
            'SharedCalendarCategoryUpdateRequest' => self::object($category + [
                'position' => self::INT + ['minimum' => 0, 'maximum' => 1000, 'description' => 'Where it comes in the list.'],
                'archived' => self::BOOL + ['description' => 'True archives it, false brings it back.'],
            ], []),
            'SharedCalendarCategory' => self::object([
                'id' => self::INT,
                'key' => self::STR + ['nullable' => true, 'description' => 'For the seven a workspace starts with: holiday, term, exam, deadline, meeting, ceremony, registration.'],
                'names' => $text,
                'colour' => $colour,
                'closes' => self::BOOL,
                'position' => self::INT,
                'archived' => self::BOOL,
            ]),
            'SharedCalendarEvent' => self::object([
                'id' => self::INT,
                'ou' => self::object(['id' => self::INT, 'name' => self::STR, 'names' => $unitNames]) + ['nullable' => true, 'description' => 'The unit whose calendar it is in; null for the workspace calendar.'],
                'category' => self::object(['id' => self::INT, 'names' => $text, 'colour' => $colour, 'closes' => self::BOOL]),
                'titles' => $text,
                'notes' => $text,
                'start_date' => self::DAY,
                'end_date' => self::DAY,
                'all_day' => self::BOOL,
                'start_time' => self::STR + ['nullable' => true],
                'end_time' => self::STR + ['nullable' => true],
                'time_zone' => self::STR,
                'starts_at' => self::STR + ['nullable' => true, 'format' => 'date-time', 'description' => 'For an event with times: when it starts.'],
                'ends_at' => self::STR + ['nullable' => true, 'format' => 'date-time'],
                'is_closure' => self::BOOL + ['description' => 'An all-day event in a category that closes.'],
                'may_edit' => self::BOOL + ['description' => 'Whether you may change or delete it.'],
                'created_by_profile_id' => self::INT + ['nullable' => true],
                'updated_at' => self::STR,
            ]),
            'SharedCalendarList' => self::object([
                'workspace' => self::object(['may_post' => self::BOOL]),
                'units' => self::list(self::object(['id' => self::INT, 'name' => self::STR, 'names' => $unitNames, 'parent_id' => self::INT + ['nullable' => true], 'may_post' => self::BOOL])) + ['description' => 'The units whose calendars you see.'],
                'may_post' => self::BOOL + ['description' => 'Whether you may post to any of them.'],
                'may_manage' => self::BOOL + ['description' => 'Whether you may post everywhere and change the categories.'],
            ]),
            'SharedCalendarClosedDay' => self::object(['date' => self::DAY, 'event_id' => self::INT, 'ou_id' => self::INT + ['nullable' => true], 'titles' => $text]),
            'SharedCalendarWorkingDays' => self::object([
                'working_days' => self::INT,
                'days' => self::list(self::object([
                    'date' => self::DAY,
                    'working' => self::BOOL,
                    'why' => self::STR + ['nullable' => true, 'enum' => ['weekend', 'closed', null], 'description' => 'Why it is not a working day.'],
                    'closure' => $closure + ['nullable' => true],
                ])) + ['description' => 'Each day, in order.'],
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['calendar']] + $schema];
    }

    /** @return array<string, mixed> */
    private static function param(string $name, string $type, string $description, bool $required = false): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => $required, 'description' => $description, 'schema' => ['type' => $type]];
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
