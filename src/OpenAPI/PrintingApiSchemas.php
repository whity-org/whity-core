<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

use Whity\Core\Printing\LabelSettings;
use Whity\Core\Printing\PrintJobs;

/**
 * Route and component schemas for printing from the browser (WHIT-2155,
 * whity-desktop ADR 0011): `/api/printing` for people, `/api/runner` for the
 * computer that prints. Kept apart from {@see CoreApiSchemas}, which merges
 * these in. None of it is offered to agents.
 */
final class PrintingApiSchemas
{
    private const MANAGE = 'printers:manage';
    private const PRINT = 'printers:print';

    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $job = SchemaBuilder::ref('PrintJob');
        $notFound = [404 => self::error('Not in this workspace')];
        $made = [200 => self::json('The job this key already made', self::data($job)), 201 => self::json('The job', self::data($job))];

        return [
            self::person('GET', '/api/printing', self::MANAGE, [
                'summary' => 'Show printing from Whity',
                'description' => 'Whether it is on, the computers and their printers, and the last 20 jobs.',
                'responses' => [200 => self::json('Printing in this workspace', self::data(SchemaBuilder::ref('PrintingOverview')))],
            ]),
            self::person('PATCH', '/api/printing', self::MANAGE, [
                'summary' => 'Turn printing from Whity on or off',
                'description' => 'Turning it off cancels what waits.',
                'request' => 'PrintingSwitchRequest',
                'responses' => [200 => self::json('What it is now', self::data(self::object(['on' => self::bool()], ['on'])))],
            ]),
            self::person('POST', '/api/printing/codes', self::MANAGE, [
                'summary' => 'Make a code to connect a computer',
                'description' => 'Shown in this answer only. It works once, for ten minutes, and replaces your earlier one.',
                'responses' => [
                    201 => self::json('The code, and the address to type on the computer', self::data(self::object([
                        'code' => self::str(), 'expires_at' => self::time(), 'address' => self::str(),
                    ], ['code', 'expires_at', 'address']))),
                    409 => self::error('Printing is off, or the workspace has as many computers as it can'),
                ],
            ]),
            self::person('POST', '/api/printing/computers/{id:\d+}/approve', self::MANAGE, [
                'summary' => 'Let a waiting computer print',
                'description' => 'Compare its check number with the one on the computer first.',
                'responses' => [200 => self::json('The computer', self::data(SchemaBuilder::ref('PrintComputer'))), 409 => self::error('It waited too long')] + $notFound,
            ]),
            self::person('DELETE', '/api/printing/computers/{id:\d+}', self::MANAGE, [
                'summary' => 'Remove a computer',
                'description' => 'Its access ends now, and what waits for it is cancelled.',
                'responses' => [204 => ['description' => 'Removed']] + $notFound,
            ]),
            self::person('PATCH', '/api/printing/printers/{id:\d+}', self::MANAGE, [
                'summary' => 'Change a printer',
                'description' => 'What you leave out stays as it is. A printer needs a name and at least one role before it can be on. Turning it off cancels what waits.',
                'request' => 'PrinterRequest',
                'responses' => [200 => self::json('The printer', self::data(SchemaBuilder::ref('ManagedPrinter')))] + $notFound,
            ]),
            self::person('POST', '/api/printing/printers/{id:\d+}/test', self::MANAGE, [
                'summary' => 'Print a test page',
                'request' => 'PrintTestRequest',
                'responses' => $made + $notFound + [409 => self::error('Printing or the printer is off, or its line is full')],
            ]),
            self::person('GET', '/api/printing/printers', self::PRINT, [
                'summary' => 'List the printers you may use',
                'responses' => [200 => self::json('The printers', self::object(['data' => ['type' => 'array', 'items' => SchemaBuilder::ref('Printer')]], ['data']))],
            ]),
            self::person('POST', '/api/printing/labels', self::PRINT, [
                'summary' => 'Print labels',
                'description' => 'From a description: a size and parts with a place in millimetres, never a printer\'s own commands. The size must be the one the printer is set up for.',
                'request' => 'PrintLabelsRequest',
                'responses' => $made + $notFound + [
                    409 => self::error('Printing or the printer is off, or its line is full'),
                    422 => self::error('Something on the label can\'t be printed, or its size or the number of copies isn\'t right'),
                ],
            ]),
            self::person('POST', '/api/documents/{id:\d+}/print', self::PRINT, [
                'summary' => 'Print a finished document',
                'description' => 'Its current PDF goes to the computer as pictures of its pages. Needs `documents:read` too.',
                'request' => 'PrintDocumentRequest',
                'responses' => $made + $notFound + [
                    409 => self::error('Printing or the printer is off, its line is full, or there is no PDF yet'),
                    422 => self::error('This printer can\'t print it, or too many copies'),
                    503 => self::error('The print service isn\'t answering, or needs an update'),
                ],
            ]),
            self::person('GET', '/api/printing/jobs/{id:\d+}', self::PRINT, [
                'summary' => 'Show how one of your prints is going',
                'description' => '`sent` means the computer passed it to the printer. Whity never says that the paper came out.',
                'responses' => [200 => self::json('The job', self::data($job))] + $notFound,
            ]),
            self::person('DELETE', '/api/printing/jobs/{id:\d+}', self::PRINT, [
                'summary' => 'Take back a print that still waits',
                'responses' => [200 => self::json('The job', self::data($job)), 409 => self::error('The computer already took it')] + $notFound,
            ]),
            self::computer('POST', '/api/runner/pair', [
                'summary' => 'Connect this computer with a code',
                'description' => 'Answers the computer\'s credential, once. It can do nothing until an admin approves it.',
                'request' => 'RunnerPairRequest',
                'responses' => [
                    201 => self::json('The credential', self::data(self::object([
                        'credential' => self::str(), 'computer_id' => self::int(), 'workspace' => self::str(),
                        'check_number' => self::str() + ['description' => 'Six digits an admin compares with the ones in Whity.'],
                    ], ['credential', 'computer_id', 'workspace', 'check_number']))),
                    422 => self::error('The code doesn\'t work'),
                    429 => self::error('Too many wrong codes'),
                ],
            ]),
            self::computer('GET', '/api/runner/me', [
                'summary' => 'What this computer may do now',
                'responses' => [200 => self::json('Approved or not, and the printers it may use', self::data(self::object([
                    'computer_id' => self::int(), 'name' => self::str(), 'workspace' => self::str(), 'approved' => self::bool(), 'printing' => self::bool(),
                    'printers' => ['type' => 'array', 'items' => self::object(['id' => self::int(), 'key' => self::str(), 'kind' => self::kind(), 'label' => SchemaBuilder::ref('LabelSettings')], ['id', 'key', 'kind'])],
                ], ['computer_id', 'name', 'workspace', 'approved', 'printing', 'printers'])))],
            ]),
            self::computer('PUT', '/api/runner/printers', [
                'summary' => 'Say which printers this computer has',
                'request' => 'RunnerPrintersRequest',
                'responses' => [204 => ['description' => 'Noted'], 422 => self::error('Not a list of printers')],
            ]),
            self::computer('POST', '/api/runner/jobs/next', [
                'summary' => 'Take the next print job',
                'description' => '`data` is null when nothing waits. Each job is given out once.',
                'responses' => [200 => self::json('The job, or null', self::data(self::object([
                    'id' => self::int(), 'printer_id' => self::int(), 'kind' => self::str(), 'copies' => self::int(),
                    'document' => self::object(['type' => self::str(), 'sha256' => self::str()], ['type', 'sha256']) + ['nullable' => true],
                ], ['id', 'printer_id', 'kind', 'copies', 'document']) + ['nullable' => true]))],
            ]),
            self::computer('GET', '/api/runner/jobs/{id:\d+}/document', [
                'summary' => 'Fetch the document of a job this computer took',
                'responses' => [200 => ['description' => 'The document', 'content' => array_fill_keys(PrintJobs::DOCUMENT_TYPES, ['schema' => ['type' => 'string', 'format' => 'binary']])]] + $notFound,
            ]),
            self::computer('POST', '/api/runner/jobs/{id:\d+}/result', [
                'summary' => 'Say how a job went',
                'request' => 'RunnerResultRequest',
                'responses' => [204 => ['description' => 'Noted'], 409 => self::error('Not a job this computer took')],
            ]),
            self::computer('GET', '/api/runner/live', [
                'summary' => 'Where to hear that a job waits',
                'description' => '`data` is null where this Whity has no live line; ask for the next job every ten seconds instead.',
                'responses' => [200 => self::json('The live line, or null', self::data(self::object([
                    'url' => self::str(), 'token' => self::str(), 'topic' => self::str(), 'expires_in' => self::int(),
                ], ['url', 'token', 'topic', 'expires_in']) + ['nullable' => true]))],
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $printer = [
            'id' => self::int(), 'name' => self::str() + ['nullable' => true], 'system_name' => self::str(), 'kind' => self::kind(),
            'on' => self::bool(), 'missing' => self::bool() + ['description' => 'The computer no longer sees it.'],
            'role_ids' => ['type' => 'array', 'items' => self::int()], 'plugins' => self::plugins(), 'max_copies' => self::int(),
            'label' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('LabelSettings')]],
        ];
        $label = [
            'width_mm' => self::mm(LabelSettings::WIDTH_MM), 'height_mm' => self::mm(LabelSettings::HEIGHT_MM),
            'print_width_mm' => self::mm(LabelSettings::PRINT_WIDTH_MM) + ['description' => 'How wide the printer prints. Labels can be wider: it runs through the middle of them.'],
            'move_right_mm' => self::mm(LabelSettings::MOVE_MM) + ['description' => 'Every label is moved by this much. Less than 0 is to the left.'],
            'move_down_mm' => self::mm(LabelSettings::MOVE_MM) + ['description' => 'Less than 0 is up.'],
            'between' => ['type' => 'string', 'enum' => LabelSettings::BETWEEN, 'description' => 'What is between two labels: a gap, a black mark on the back, or nothing.'],
            'between_mm' => self::mm([0, 25]), 'dpi' => ['type' => 'integer', 'enum' => [203, 300]],
            'darkness' => self::int() + ['minimum' => 0, 'maximum' => 15], 'speed' => self::int() + ['minimum' => 1, 'maximum' => 12, 'description' => 'Inches a second.'],
            'turned' => self::bool() + ['description' => 'Print it the other way round.'],
        ];
        $computer = [
            'id' => self::int(), 'name' => self::str(), 'status' => ['type' => 'string', 'enum' => ['waiting', 'online', 'offline']],
            'check_number' => self::str() + ['nullable' => true, 'description' => 'While it waits to be approved.'],
            'platform' => ['type' => 'string', 'enum' => ['windows', 'linux']], 'version' => self::str(),
            'last_seen_at' => self::time() + ['nullable' => true], 'created_at' => self::time(),
            'printers' => ['type' => 'array', 'items' => SchemaBuilder::ref('ManagedPrinter')],
        ];

        return [
            'ManagedPrinter' => self::object($printer, array_keys($printer)),
            'PrintComputer' => self::object($computer, array_keys($computer)),
            'PrintJob' => self::object([
                'id' => self::int(), 'printer_id' => self::int(), 'printer' => self::str(), 'computer' => self::str(),
                'kind' => ['type' => 'string', 'enum' => ['test', 'document', 'receipt', 'label']], 'copies' => self::int(),
                'state' => ['type' => 'string', 'enum' => ['waiting', 'sending', 'sent', 'failed', 'unknown', 'expired', 'cancelled'], 'description' => '`unknown`: it may have printed.'],
                'reason' => self::str() + ['nullable' => true], 'created_at' => self::time(), 'ended_at' => self::time() + ['nullable' => true],
            ], ['id', 'printer_id', 'printer', 'computer', 'kind', 'copies', 'state', 'reason', 'created_at', 'ended_at']),
            'PrintingOverview' => self::object([
                'on' => self::bool(),
                'computers' => ['type' => 'array', 'items' => SchemaBuilder::ref('PrintComputer')],
                'jobs' => ['type' => 'array', 'items' => SchemaBuilder::ref('PrintJob')],
                'roles' => ['type' => 'array', 'items' => self::object(['id' => self::int(), 'name' => self::str(), 'can_print' => self::bool()], ['id', 'name', 'can_print'])],
                'plugins' => ['type' => 'array', 'description' => 'The plugins on here that print.', 'items' => self::object([
                    'key' => self::str(), 'name' => self::object(['en' => self::str(), 'ar' => self::str()], ['en', 'ar']),
                ], ['key', 'name'])],
            ], ['on', 'computers', 'jobs', 'roles', 'plugins']),
            'Printer' => self::object([
                'id' => self::int(), 'name' => self::str(), 'kind' => self::kind(), 'online' => self::bool(), 'max_copies' => self::int(),
                'label' => ['nullable' => true, 'allOf' => [SchemaBuilder::ref('LabelSettings')]],
            ], ['id', 'name', 'kind', 'online', 'max_copies']),
            'PrintingSwitchRequest' => self::object(['on' => self::bool()], ['on']),
            'PrinterRequest' => self::object([
                'name' => self::str(), 'kind' => self::kind(), 'on' => self::bool(), 'role_ids' => ['type' => 'array', 'items' => self::int()], 'plugins' => self::plugins(),
                'max_copies' => self::int() + ['nullable' => true, 'minimum' => 1, 'maximum' => 1000, 'description' => 'For receipts and labels; null for the usual number.'],
                'label' => self::object($label, []) + ['description' => 'For a label printer. What you leave out stays as it is.'],
            ], []),
            'LabelSettings' => self::object($label, array_keys($label)),
            'LabelPart' => self::object([
                'type' => ['type' => 'string', 'enum' => ['text', 'barcode', 'qr', 'picture', 'fill', 'box']],
                'x' => ['type' => 'number'], 'y' => ['type' => 'number'], 'width' => ['type' => 'number'],
                'height' => ['type' => 'number', 'description' => 'Not for a QR code, which is square.'],
                'value' => self::str() + ['description' => 'The text, or what a scanner reads.'],
                'align' => ['type' => 'string', 'enum' => ['start', 'middle', 'end'], 'description' => 'For text. The start of Arabic is on the right.'],
                'code' => ['type' => 'string', 'enum' => ['code128', 'ean13']], 'text' => self::bool() + ['description' => 'Whether the value is written under the bars.'],
                'png' => self::str() + ['description' => 'A PNG in base64.'], 'line' => ['type' => 'number', 'description' => 'How thick the line of a box is, in mm.'],
            ], ['type', 'x', 'y', 'width']),
            'PrintLabelsRequest' => self::object([
                'printer_id' => self::int(), 'copies' => self::int() + ['minimum' => 1, 'default' => 1],
                'key' => self::str() + ['minLength' => 8, 'maxLength' => 100, 'description' => 'A new one for each print, such as a UUID. The same one again finds the same job.'],
                'label' => self::object([
                    'width' => ['type' => 'number'], 'height' => ['type' => 'number'],
                    'labels' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'array', 'maxItems' => 40, 'items' => SchemaBuilder::ref('LabelPart')]],
                ], ['width', 'height', 'labels']),
            ], ['printer_id', 'key', 'label']),
            'PrintTestRequest' => self::object([
                'key' => self::str() + ['minLength' => 8, 'maxLength' => 100, 'description' => 'A new one for each print, such as a UUID. The same one again finds the same job.'],
            ], ['key']),
            'PrintDocumentRequest' => self::object([
                'printer_id' => self::int(), 'copies' => self::int() + ['minimum' => 1, 'default' => 1],
                'key' => self::str() + ['minLength' => 8, 'maxLength' => 100, 'description' => 'A new one for each print, such as a UUID. The same one again finds the same job.'],
            ], ['printer_id', 'key']),
            'RunnerPairRequest' => self::object([
                'workspace' => self::str(), 'code' => self::str(), 'name' => self::str(),
                'platform' => ['type' => 'string', 'enum' => ['windows', 'linux']], 'version' => self::str(),
            ], ['workspace', 'code', 'name', 'platform', 'version']),
            'RunnerPrintersRequest' => self::object(['printers' => ['type' => 'array', 'maxItems' => 100, 'items' => self::object([
                'key' => self::str(), 'name' => self::str(), 'kind' => self::kind(),
                'language' => self::str() + ['nullable' => true, 'description' => 'The label language the printer names itself, such as tspl2.'],
            ], ['key', 'name'])]], ['printers']),
            'RunnerResultRequest' => self::object([
                'state' => ['type' => 'string', 'enum' => ['sent', 'failed', 'unknown']], 'reason' => self::str(),
            ], ['state']),
        ];
    }

    /**
     * @param array{0: int, 1: int} $range
     * @return array<string, mixed>
     */
    private static function mm(array $range): array
    {
        return ['type' => 'number', 'minimum' => $range[0], 'maximum' => $range[1]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function person(string $method, string $path, string $permission, array $schema): array
    {
        $schema['responses'] += [401 => self::error('Missing or invalid authentication'), 403 => self::error('Not allowed')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => ['tags' => ['printing'], 'mcp' => ['expose' => false]] + $schema];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function computer(string $method, string $path, array $schema): array
    {
        $schema['responses'] += $path === '/api/runner/pair' ? [] : [401 => self::error('This computer was removed'), 403 => self::error('Not approved yet')];

        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => null, 'schema' => ['tags' => ['printing'], 'mcp' => ['expose' => false]] + $schema];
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
        return self::object(['data' => $item], ['data']);
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /** @return array<string, mixed> */
    private static function kind(): array
    {
        return ['type' => 'string', 'enum' => ['document', 'receipt', 'label']];
    }

    /** @return array<string, mixed> */
    private static function plugins(): array
    {
        return ['type' => 'array', 'items' => self::str(), 'description' => 'The plugins that may use it, by key. None at first.'];
    }

    /** @return array<string, mixed> */
    private static function int(): array
    {
        return ['type' => 'integer'];
    }

    /** @return array<string, mixed> */
    private static function str(): array
    {
        return ['type' => 'string'];
    }

    /** @return array<string, mixed> */
    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }

    /** @return array<string, mixed> */
    private static function time(): array
    {
        return ['type' => 'string', 'format' => 'date-time'];
    }
}
