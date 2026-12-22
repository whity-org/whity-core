<?php

declare(strict_types=1);

namespace {{plugin}}\Api;

use Whity\Sdk\Database\WorkspaceTables;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/** The records of the workspace the person is in. WorkspaceTables never reaches another's. */
final class {{Records}}Api
{
    private const TABLE = '{{table}}_{{recordsTable}}';
    private const STATUSES = ['open', 'done'];

    /** @param \Closure(): WorkspaceTables $tables */
    public function __construct(private readonly \Closure $tables)
    {
    }

    public function list(Request $request): Response
    {
        $rows = ($this->tables)()->select(self::TABLE, orderBy: ['id' => 'desc']);

        return Response::json(['data' => array_map(self::shape(...), $rows)]);
    }

    public function create(Request $request): Response
    {
        $body = self::body($request);
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $status = $body['status'] ?? 'open';
        if ($name === '' || mb_strlen($name) > 200) {
            return Response::error('Give it a name of up to 200 characters.', 422);
        }
        if (!in_array($status, self::STATUSES, true)) {
            return Response::error('The status is open or done.', 422);
        }

        $id = (int) ($this->tables)()->insert(self::TABLE, ['name' => $name, 'status' => $status]);

        return Response::json(['data' => ['id' => $id, 'name' => $name, 'status' => $status]], 201);
    }

    /** @param array<string, string> $params */
    public function update(Request $request, array $params = []): Response
    {
        $status = self::body($request)['status'] ?? null;
        if (!in_array($status, self::STATUSES, true)) {
            return Response::error('The status is open or done.', 422);
        }

        $tables = ($this->tables)();
        $where = ['id' => (int) ($params['id'] ?? 0)];
        $tables->update(self::TABLE, ['status' => $status], $where);
        $row = $tables->first(self::TABLE, $where);

        return $row === null ? Response::error('Not found', 404) : Response::json(['data' => self::shape($row)]);
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        $body = json_decode($request->getBody(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, name: string, status: string}
     */
    private static function shape(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'status' => (string) $row['status']];
    }
}
