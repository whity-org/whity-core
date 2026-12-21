<?php

declare(strict_types=1);

namespace Whity\Core\Form;

/**
 * What an open form page says about itself while the form tests the guided way
 * (WHIT-1707). Its first report, which may be empty, is how a person is given a
 * version; later ones say where they are and for how long the page was in use.
 *
 * It has no room for an answer: anything else in the body is ignored.
 */
final class GuidedRunReport
{
    private function __construct(
        private readonly ?string $version,
        private readonly bool $placed,
        private readonly ?string $section,
        private readonly bool $review,
        private readonly int $activeSeconds,
        private readonly bool $started,
        public readonly bool $editing,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return self|string The report, or what is wrong with it.
     */
    public static function from(array $body): self|string
    {
        $version = $body['version'] ?? null;
        if ($version !== null && $version !== GuidedRuns::GUIDED && $version !== GuidedRuns::NORMAL) {
            return 'version must be guided or normal';
        }
        $section = $body['section'] ?? null;
        if ($section !== null && !is_string($section)) {
            return 'section must be a section key or null';
        }
        $active = $body['active_seconds'] ?? 0;
        if (!is_int($active) || $active < 0) {
            return 'active_seconds must be a whole number of seconds';
        }

        return new self(
            $version,
            array_key_exists('section', $body),
            $section,
            ($body['review'] ?? false) === true,
            $active,
            ($body['started'] ?? false) === true,
            ($body['editing'] ?? false) === true,
        );
    }

    /**
     * @param array<string, mixed> $run
     * @param list<array{key: ?string}> $sections
     * @return string The version this person sees.
     */
    public function apply(GuidedRuns $runs, array $run, array $sections): string
    {
        $step = $this->placed || $this->review ? GuidedRuns::stepIndex($sections, $this->section, $this->review) : null;

        return $runs->report($run, $this->version, $step, $this->activeSeconds, $this->started);
    }
}
