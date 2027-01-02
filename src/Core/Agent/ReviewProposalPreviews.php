<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Whity\Core\Document\Opinion\OpinionParts;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionNames;
use Whity\Mcp\Tools\ProposalDiffRegistry;
use Whity\Sdk\Mcp\McpToolContext;

/**
 * What a review step asked for by an AI app would do, for the person who approves
 * it (WHIT-2357): which application, who is asked, and the email that goes out,
 * made by what sends it.
 *
 * Nothing is shown to somebody the step itself would refuse. Rows that name people
 * are for the person only: the app reads the same through the review operations,
 * which leave out whoever is private.
 *
 * @phpstan-type Row array{label: string, before?: string, after: mixed, peopleOnly?: true}
 */
final class ReviewProposalPreviews
{
    public function __construct(
        private readonly PDO $db,
        private readonly RouteRepository $routes,
        private readonly DocumentRouter $router,
        private readonly RouteOpinions $opinions,
        private readonly GuidedReviewEmail $email,
        private readonly GuidedSendBack $sendBack,
    ) {
    }

    public function registerOn(ProposalDiffRegistry $previews): void
    {
        foreach ([
            'post_api_routes_routeid_opinions'      => $this->asking(...),
            'post_api_routes_routeid_opinion_notes' => $this->choosing(...),
            'post_api_routes_routeid_actions'       => $this->acting(...),
        ] as $tool => $preview) {
            $previews->register($tool, static function (array $arguments, int $tenantId, ?McpToolContext $context) use ($preview): ?array {
                $routeId = filter_var($arguments['routeId'] ?? null, FILTER_VALIDATE_INT);

                return $context === null || $context->profileId <= 0 || !is_int($routeId) ? null : $preview($tenantId, $context->profileId, $routeId, $arguments);
            });
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return list<Row>|null
     */
    public function asking(int $tenantId, int $callerId, int $routeId, array $arguments): ?array
    {
        $askable = $this->opinions->askable($tenantId, $callerId, $routeId);
        if ($askable === null) {
            return null;
        }
        $days = is_int($arguments['days'] ?? null) ? $arguments['days'] : $askable['days'];
        $names = [];
        $emails = [];
        foreach (is_array($arguments['reviewers'] ?? null) ? $arguments['reviewers'] : [] as $id) {
            if (!is_int($id) || !isset($askable['people'][$id])) {
                continue;
            }
            $names[] = $askable['people'][$id];
            $email = $this->opinions->requestEmail($tenantId, $callerId, $routeId, $days, $id);
            if ($email !== null) {
                $emails[$email['language']] = self::letter($email['subject'], $email['body'], $email['button']);
            }
        }
        $rows = [$this->application($tenantId, $routeId), self::forPeople('reviewers', implode(', ', $names)), ['label' => 'days', 'after' => $days]];
        if (is_string($arguments['message'] ?? null) && trim($arguments['message']) !== '') {
            $rows[] = ['label' => 'message', 'after' => $arguments['message']];
        }
        $rows[] = self::forPeople('reviewer_email', $emails === [] ? self::noEmail() : implode("\n\n— — —\n\n", $emails));

        return $rows;
    }

    /**
     * Each choice, and the email as it would read with the notes that are kept
     * then. Nothing is sent by choosing.
     *
     * @param array<string, mixed> $arguments
     * @return list<Row>|null
     */
    public function choosing(int $tenantId, int $callerId, int $routeId, array $arguments): ?array
    {
        $page = $this->opinions->forCoordinator($tenantId, $callerId, $routeId);
        if ($page === null) {
            return null;
        }
        $choices = array_values(array_filter(is_array($arguments['choices'] ?? null) ? $arguments['choices'] : [], is_array(...)));
        $rows = [$this->application($tenantId, $routeId)];
        $note = [];
        foreach ($page['opinions'] as $opinion) {
            if ($opinion['can_decide'] !== true) {
                continue;
            }
            foreach ($choices as $choice) {
                if (($choice['opinion_id'] ?? null) !== $opinion['id']) {
                    continue;
                }
                $about = $choice['part'] ?? null;
                $decision = $choice['decision'] ?? null;
                $mine = array_keys(array_filter($opinion['parts'], static fn (array $part): bool => $about === null || $part['part'] === $about));
                if ($mine === []) {
                    continue;
                }
                $before = OpinionParts::joined(array_map(static fn (int $i): array => $opinion['parts'][$i], $mine), 'original');
                foreach ($mine as $n => $i) {
                    $opinion['parts'][$i]['decision'] = $decision;
                    $opinion['parts'][$i]['text'] = match ($decision) {
                        RouteOpinionRepository::NOTE_KEPT => $opinion['parts'][$i]['original'],
                        // One new wording takes the place of all of them.
                        RouteOpinionRepository::NOTE_EDITED => $n === 0 ? (string) ($choice['text'] ?? '') : null,
                        default => null,
                    };
                }
                $rows[] = match ($decision) {
                    RouteOpinionRepository::NOTE_KEPT => ['label' => 'note', 'after' => $before],
                    RouteOpinionRepository::NOTE_EDITED => ['label' => 'note', 'before' => $before, 'after' => (string) ($choice['text'] ?? '')],
                    default => ['label' => 'note', 'before' => $before, 'after' => ['en' => 'Left out', 'ar' => 'لن تُرسل']],
                };
            }
            // As {@see RouteOpinions::forCoordinator()} joins them: not while a part is undecided.
            $whole = OpinionParts::whole($opinion['parts']);
            if ($whole['decision'] !== null && $whole['text'] !== null) {
                $note[] = $whole['text'];
            }
        }
        $email = $note === [] ? null : $this->toApplicant($tenantId, $callerId, $routeId, implode("\n\n", $note));
        if ($email !== null) {
            $rows[] = self::forPeople('email_when_sent_back', $email);
        }

        return $rows;
    }

    /**
     * Sending back to the applicant and passing on. Anything else is shown by what
     * the call sends.
     *
     * @param array<string, mixed> $arguments
     * @return list<Row>|null
     */
    public function acting(int $tenantId, int $callerId, int $routeId, array $arguments): ?array
    {
        $note = is_string($arguments['note'] ?? null) ? trim($arguments['note']) : '';
        if (($arguments['action'] ?? null) === RouteAction::SENT_BACK && $this->sendBack->preview($tenantId, $callerId, $routeId) !== null) {
            return [
                $this->application($tenantId, $routeId),
                ['label' => 'action', 'after' => ['en' => 'Send it back to the applicant for changes', 'ar' => 'إعادة الطلب إلى مقدّمه للتعديل']],
                ['label' => 'note', 'after' => $note],
                self::forPeople('applicant_email', $this->toApplicant($tenantId, $callerId, $routeId, $note) ?? self::noEmail()),
            ];
        }
        $next = ($arguments['action'] ?? null) === RouteAction::FORWARDED ? $this->email->preview($this->router, $tenantId, $callerId, $routeId) : null;
        if ($next === null) {
            return null;
        }
        $email = $next['email'];
        $names = implode(', ', array_column($next['people'], 'name'));
        $more = $next['total'] - count($next['people']);
        $rows = [
            $this->application($tenantId, $routeId),
            ['label' => 'action', 'after' => $next['decides']
                ? ['en' => 'Pass it on for a decision', 'ar' => 'تمرير الطلب لاتخاذ القرار']
                : ['en' => 'Pass it on to the next stage', 'ar' => 'تمرير الطلب إلى المرحلة التالية']],
            self::forPeople('people', $more > 0 ? "{$names} +{$more}" : $names),
        ];
        if ($note !== '') {
            $rows[] = ['label' => 'note', 'after' => $note];
        }
        // Every other value the call sends, so nothing that goes along is unseen.
        if (is_array($arguments['values'] ?? null) && $arguments['values'] !== []) {
            $rows[] = ['label' => 'values', 'after' => $arguments['values']];
        }
        $rows[] = self::forPeople('email', $email === null || !in_array(true, array_column($next['people'], 'emailed'), true)
            ? self::noEmail()
            : self::letter($email['subject'], $email['before'] . $email['title'] . $email['after'] . ($note === '' ? '' : "\n\n“{$note}”"), $email['button']));

        return $rows;
    }

    /** The applicant's email with this note in it, or null when none goes out. */
    private function toApplicant(int $tenantId, int $callerId, int $routeId, string $note): ?string
    {
        $preview = $this->sendBack->preview($tenantId, $callerId, $routeId);
        if ($preview === null || !$preview['emailed']) {
            return null;
        }
        $email = $preview['email'];

        return self::letter((string) $email['subject'], "{$email['before']}{$email['title']}{$email['after']}\n\n“{$note}”", "{$email['button']}\n\n{$email['footnote']}");
    }

    /** @return Row */
    private function application(int $tenantId, int $routeId): array
    {
        $route = $this->routes->findById($routeId, $tenantId);
        $id = $route !== null && $route['subject_type'] === FormSubmissionRouteSubject::TYPE ? (int) $route['subject_id'] : 0;
        $about = (new SubmissionNames($this->db))->about($tenantId, [$id])[$id] ?? null;

        return ['label' => 'application', 'after' => implode(' · ', array_filter(
            [$about['headline'] ?? (string) ($route['title'] ?? ''), $about['reference'] ?? null],
            static fn (?string $part): bool => $part !== null && $part !== '',
        ))];
    }

    /** @return Row */
    private static function forPeople(string $label, mixed $after): array
    {
        return ['label' => $label, 'after' => $after, 'peopleOnly' => true];
    }

    /** @return array{en: string, ar: string} */
    private static function noEmail(): array
    {
        return ['en' => 'No email goes out. They find it in Whity.', 'ar' => 'لا تُرسل رسالة بريد. يجدونه في Whity.'];
    }

    private static function letter(string $subject, string $body, string $end): string
    {
        return "{$subject}\n\n{$body}\n\n{$end}";
    }
}
