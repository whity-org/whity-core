<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

use Whity\Core\RBAC\CorePermissions as P;

/**
 * Route schemas for the staff side of learning (design 57, WHIT-1662).
 * Kept apart from {@see CoreApiSchemas}, which merges these in. The
 * learner's side is in {@see CustomerAreaApiSchemas}.
 *
 * MCP: the `core.learning` toolset. No write declares an undo, so an agent's
 * change is a proposal its person approves. Approving, publishing,
 * forgetting a learner and the settings refuse agents outright: a person
 * does them.
 */
final class LearningApiSchemas
{
    private const INT = ['type' => 'integer'];
    private const STR = ['type' => 'string'];
    private const BOOL = ['type' => 'boolean'];

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $text = ['type' => 'object', 'additionalProperties' => self::STR, 'description' => 'One text per language, such as {"en": "…", "ar": "…"}.'];
        $refused = [409 => self::error('Not possible now: the message says why'), 422 => self::error('A value that doesn\'t look right: `field` says which')];
        $notFound = [404 => self::error('No such record in this workspace')];
        $any = self::json('Done', ['type' => 'object']);
        // Read by the tool surface ({@see \Whity\Mcp\Tools\ToolSurface::routeOptions()}): person-only
        // routes refuse agents; enrolling and ending one waits for a person's yes.
        $refuse = ['mcp' => ['agentPolicy' => 'refuse']];
        $propose = ['mcp' => ['agentPolicy' => 'propose']];
        $course = ['type' => 'object', 'properties' => ['handle' => self::STR + ['pattern' => '^[a-z0-9][a-z0-9-]{0,63}$', 'description' => 'A short name for the course in addresses: lower-case letters, digits and dashes.'], 'title' => $text, 'summary' => $text, 'languages' => ['type' => 'array', 'items' => self::STR, 'description' => 'The languages the course is written in, such as ["en", "ar"].'], 'status' => ['type' => 'string', 'description' => 'Learners see a course only once it is published.', 'enum' => ['draft', 'published', 'archived']], 'timed_only' => ['type' => 'boolean', 'description' => 'Timed tests only: no learner gets a question\'s answer, reasons or explanation before their hand-in is recorded. Off by default. Turning it on can\'t take answers back from phones that already opened the course; they drop them the next time they open it.']]];
        $group = ['type' => 'object', 'properties' => ['group' => self::STR + ['description' => 'A group within the course, such as a class or a year. Leave out for none.']]];

        return [
            self::route('GET', '/api/learn/courses', P::LEARN_COURSES_READ, ['summary' => 'List the workspace\'s courses', 'responses' => [200 => $any]]),
            self::route('POST', '/api/learn/courses', P::LEARN_COURSES_MANAGE, ['summary' => 'Add a course', 'request' => $course + ['required' => ['handle', 'title']], 'responses' => [201 => $any] + $refused]),
            self::route('GET', '/api/learn/courses/{id:\d+}', P::LEARN_COURSES_READ, ['summary' => 'Get a course with its topics and skills', 'responses' => [200 => $any] + $notFound]),
            self::route('PATCH', '/api/learn/courses/{id:\d+}', P::LEARN_COURSES_MANAGE, ['summary' => 'Change a course', 'description' => 'What you leave out stays as it is.', 'request' => $course, 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('PUT', '/api/learn/courses/{id:\d+}/facets/{key:[a-z0-9][a-z0-9_-]{0,63}}', P::LEARN_COURSES_MANAGE, ['summary' => 'Add or rename a group of topics and its topics', 'description' => 'Topics are matched by key; a topic left out stays.', 'request' => ['type' => 'object', 'required' => ['name'], 'properties' => ['name' => $text, 'values' => ['type' => 'array', 'description' => 'The topics in this group, each with a key and a name.', 'items' => ['type' => 'object', 'required' => ['key', 'name'], 'properties' => ['key' => self::STR, 'name' => $text]]]]], 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('PUT', '/api/learn/courses/{id:\d+}/skills/{key:[a-z0-9][a-z0-9_-]{0,63}}', P::LEARN_COURSES_MANAGE, ['summary' => 'Add or rename a skill', 'request' => ['type' => 'object', 'required' => ['title'], 'properties' => ['title' => $text]], 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('GET', '/api/learn/courses/{id:\d+}/items', P::LEARN_ITEMS_READ, ['summary' => 'List a course\'s questions, drafts included', 'description' => 'In pages, like core\'s other lists: `pagination` gives the total.', 'parameters' => [['name' => 'status', 'in' => 'query', 'required' => false, 'description' => 'Only questions in this state: draft, in_review, approved, published or retired.', 'schema' => self::STR], ['name' => 'page', 'in' => 'query', 'required' => false, 'description' => 'From 1.', 'schema' => ['type' => 'integer']], ['name' => 'per_page', 'in' => 'query', 'required' => false, 'description' => '25 by default, up to 100.', 'schema' => ['type' => 'integer']]], 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/courses/{id:\d+}/items', P::LEARN_ITEMS_WRITE, ['summary' => 'Write a question, or a new draft of one', 'description' => 'By `uid`: a new uid adds a question, a known one adds a draft version; learners keep the published version until the new one is approved and published. Every choice has a reason. Marked as written by an assistant or a plugin when one sends it.', 'request' => ['type' => 'object', 'required' => ['uid', 'type', 'draft'], 'properties' => ['uid' => self::STR + ['description' => 'Your own stable id for the question: the same uid adds a new draft of the same question.'], 'type' => ['type' => 'string', 'description' => 'The kind of question.', 'enum' => ['mcq_single', 'mcq_multi', 'true_false', 'numeric']], 'draft' => ['type' => 'object', 'description' => 'stem, options (id, text, reason), answer_key, explanation, key_point, refs, difficulty, est_seconds.']]], 'responses' => [200 => $any, 201 => $any] + $notFound + $refused]),
            self::route('GET', '/api/learn/items/{id:\d+}', P::LEARN_ITEMS_READ, ['summary' => 'Get a question with every version', 'responses' => [200 => $any] + $notFound]),
            self::route('PUT', '/api/learn/items/{id:\d+}/links', P::LEARN_ITEMS_WRITE, ['summary' => 'Set a question\'s skills and topics', 'request' => ['type' => 'object', 'properties' => ['skills' => ['type' => 'array', 'items' => self::STR, 'description' => 'The keys of the skills this question practises.'], 'facets' => ['type' => 'object', 'description' => 'For each topic group key, the keys of its topics this question is about.', 'additionalProperties' => ['type' => 'array', 'items' => self::STR]]]], 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/items/{id:\d+}/submit', P::LEARN_ITEMS_WRITE, ['summary' => 'Send a question\'s draft for review', 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/items/{id:\d+}/give-back', P::LEARN_ITEMS_APPROVE, ['summary' => 'Give a draft back to its writer', 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/items/{id:\d+}/approve', P::LEARN_ITEMS_APPROVE, $refuse + ['summary' => 'Approve a question\'s draft', 'description' => 'A person only. Send the `version_id` you read: a newer draft that came in since is a 409. The writer can\'t approve their own unless the workspace allows it.', 'request' => ['type' => 'object', 'required' => ['version_id'], 'properties' => ['version_id' => self::INT + ['description' => 'The draft version you read; a newer one is a conflict.']]], 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/items/{id:\d+}/publish', P::LEARN_ITEMS_APPROVE, $refuse + ['summary' => 'Publish an approved question to learners', 'description' => 'A person only.', 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('POST', '/api/learn/items/{id:\d+}/retire', P::LEARN_ITEMS_APPROVE, ['summary' => 'Take a question away from learners', 'description' => 'Answers already given stay.', 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('PUT', '/api/learn/courses/{id:\d+}/enrolments/{contact:\d+}', P::LEARN_ENROLMENTS_MANAGE, $propose + ['summary' => 'Enrol a contact in a course', 'request' => $group, 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('DELETE', '/api/learn/courses/{id:\d+}/enrolments/{contact:\d+}', P::LEARN_ENROLMENTS_MANAGE, $propose + ['summary' => 'End a contact\'s enrolment', 'description' => 'Their answers are kept for the workspace\'s keeping time, then deleted.', 'responses' => [204 => ['description' => 'Ended']] + $notFound]),
            self::route('PUT', '/api/learn/courses/{id:\d+}/teachers/{profile:\d+}', P::LEARN_ENROLMENTS_MANAGE, $refuse + ['summary' => 'Make a team member a teacher of a course', 'description' => 'A person only: a teacher reads learners\' results. With a group, they teach only that group.', 'request' => $group, 'responses' => [200 => $any] + $notFound + $refused]),
            self::route('DELETE', '/api/learn/courses/{id:\d+}/teachers/{profile:\d+}', P::LEARN_ENROLMENTS_MANAGE, $refuse + ['summary' => 'Stop someone teaching a course', 'description' => 'A person only.', 'responses' => [204 => ['description' => 'Removed']] + $notFound]),
            self::route('GET', '/api/learn/courses/{id:\d+}/results', P::LEARN_RESULTS_READ, ['summary' => 'Results of a course, by learner, topic and skill', 'description' => 'Each learner\'s `timed_tests` says how many timed tests the school timed, how many were timed on the phone (started offline), and how many answers came late. The school times a test\'s start and hand-in; an answer\'s own time comes from the phone (how long it waited before it was sent). A teacher sees the groups they teach; `learn_results:read_all` sees everyone. An assistant or plugin sees a code for each learner, not a name, unless the workspace turns names on, and nothing for a group under five learners.', 'responses' => [200 => $any] + $notFound]),
            self::route('POST', '/api/learn/learners/{contact:\d+}/forget', P::LEARN_LEARNERS_FORGET, $refuse + ['summary' => 'Forget a learner', 'description' => 'A person only. Deletes the learner\'s answers, tests, notes and states in every course, ends open tests and tells their devices to remove their copy. Says how many were removed.', 'responses' => [200 => $any] + $notFound]),
            self::route('GET', '/api/learn/settings', P::SETTINGS_READ, ['summary' => 'Learning\'s settings', 'responses' => [200 => $any]]),
            self::route('PATCH', '/api/learn/settings', P::SETTINGS_WRITE, $refuse + ['summary' => 'Change learning\'s settings', 'description' => 'A person only. `keep_months` is 3 to 60.', 'request' => ['type' => 'object', 'properties' => ['enabled' => self::BOOL + ['description' => 'Turn it on to prepare courses. Students see a course only once you publish it.'], 'keep_months' => self::INT + ['minimum' => 3, 'maximum' => 60, 'description' => 'How many months learners\' answers are kept after their enrolment ends.'], 'ai_names' => self::BOOL + ['description' => 'Whether AI apps and plugins see learners\' names in results, instead of codes.'], 'self_approve' => self::BOOL + ['description' => 'Whether a writer may approve their own questions.']]], 'responses' => [200 => $any] + $refused]),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions, or only a person can do this')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['learning']] + $schema];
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
}
