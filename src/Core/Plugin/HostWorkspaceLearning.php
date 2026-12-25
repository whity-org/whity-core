<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\Learning\Courses;
use Whity\Core\Learning\Enrolments;
use Whity\Core\Learning\Items;
use Whity\Core\Learning\LearningEvents;
use Whity\Core\Learning\LearningRefused as CoreRefused;
use Whity\Core\Learning\Results;
use Whity\Sdk\Learning\LearningRefused;
use Whity\Sdk\Learning\WorkspaceLearning;

/** {@see WorkspaceLearning} pinned to the workspace the call runs in (SDK 1.272). */
final class HostWorkspaceLearning implements WorkspaceLearning
{
    use PinnedWorkspace;

    private const SERVICE = 'Learning';

    /** @param \Closure(): ?int $workspace */
    public function __construct(
        private readonly PDO $db,
        private readonly Results $results,
        \Closure $workspace,
        private readonly ?LearningEvents $events = null,
    ) {
        $this->workspace = $workspace;
    }

    /** The same service for another plugin's workspace: the host registers one, each scope pins its own. */
    public function pinnedTo(\Closure $workspace): self
    {
        return new self($this->db, $this->results, $workspace, $this->events);
    }

    public function courses(): array
    {
        return $this->guard(fn (): array => array_map(
            static fn (array $c): array => ['id' => $c['id'], 'handle' => $c['handle'], 'title' => $c['title'], 'status' => $c['status']],
            (new Courses($this->db))->all($this->workspace()),
        ));
    }

    public function items(int $courseId, ?string $status = null): array
    {
        return $this->guard(function () use ($courseId, $status): array {
            (new Courses($this->db))->find($this->workspace(), $courseId);

            return (new Items($this->db))->forStaff($this->workspace(), $courseId, $status);
        });
    }

    public function saveDraft(int $courseId, string $uid, string $type, array $draft): array
    {
        return $this->guard(function () use ($courseId, $uid, $type, $draft): array {
            (new Courses($this->db))->find($this->workspace(), $courseId);

            return (new Items($this->db))->saveDraft($this->workspace(), $courseId, $uid, $type, $draft, null, 'plugin', 'plugin');
        });
    }

    public function enrol(int $courseId, int $contactId, ?string $group = null): void
    {
        $this->guard(function () use ($courseId, $contactId, $group): bool {
            $t = $this->workspace();
            (new Courses($this->db))->find($t, $courseId);
            (new Enrolments($this->db))->enrol($t, $courseId, $contactId, $group);
            $this->events?->enrolmentCreated($t, $courseId, $contactId, $group, null);

            return true;
        });
    }

    public function endEnrolment(int $courseId, int $contactId): void
    {
        $this->guard(function () use ($courseId, $contactId): bool {
            (new Enrolments($this->db))->end($this->workspace(), $courseId, $contactId);

            return true;
        });
    }

    public function totals(int $courseId): array
    {
        return $this->guard(function () use ($courseId): array {
            $t = $this->workspace();
            (new Courses($this->db))->find($t, $courseId);
            $all = $this->results->forCourse($t, $courseId, null, true, false);
            unset($all['rows']);

            return $all;
        });
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function guard(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (CoreRefused $e) {
            $field = $e->extra['field'] ?? null;

            throw new LearningRefused($e->clientMessage, $e->status, is_string($field) ? $field : null);
        }
    }
}
