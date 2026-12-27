import type { AudienceGroupPreview } from '@whity/ui/audience-group-picker';
import type {
  RouteFlowGraph,
  RouteFlowQuorum,
  RouteFlowSatisfaction,
  RouteFlowStep,
  RouteFlowVerdict,
} from '@whity/ui/route-flow/model';

/**
 * Wire types for the route-template surface (#1027).
 *
 * Mirrors `RouteTemplatePresenter` (`src/Core/Document/RouteTemplate/RouteTemplatePresenter.php`)
 * field for field.
 *
 * Hand-written rather than taken from `@whity/api-client`, matching the
 * convention its nearest neighbours state (`routing-wire.ts`,
 * `document-library/types.ts`): the generated client is built from the DYNAMIC
 * `/api/openapi.json`, which describes whatever plugin routes a given install
 * happens to have loaded, so it is not a stable description of a CORE resource.
 * Depending on it would make a core screen's types a function of the install
 * that last ran `npm run generate:api`.
 *
 * SNAKE CASE ON THE WIRE, CAMEL CASE IN THE KIT
 * ---------------------------------------------
 * The kit's model speaks camelCase because that is what a TypeScript component
 * library reads like to the three clients that consume it, and the API speaks
 * snake_case because that is what the rest of this backend speaks. The mapping
 * is {@link toFlowGraph} / {@link toGraphRequest}, in one place, so neither side
 * has to know about the other's spelling and a field added to one is a compile
 * error until it is added to the other.
 */

export interface RouteTemplateSummary {
  id: number;
  name: string;
  description: string | null;
  step_count: number;
  /** How many routes were started from this design. */
  usage_count: number;
  created_by: number | null;
  created_at: string;
  updated_at: string;
}

export interface RouteTemplateStepWire {
  position: number;
  rule_kind: string;
  rule_config: Record<string, unknown>;
  label: string | null;
  decision: boolean;
  /** `null` means "follow the tenant setting" — NOT "no quorum". */
  decision_quorum: RouteFlowQuorum | null;
  /**
   * Whether this stage asks its people to act, or simply tells them (#1054).
   *
   * Optional on the wire because the server defaults a missing value to `act` —
   * and that default is exactly why omitting it here was destructive rather
   * than merely lossy. Sent on every save now, so a delivery stage survives a
   * round trip through the canvas.
   */
  satisfied_by: RouteFlowSatisfaction;
  /** WHIT-919: false turns off sending back to the author at this stage. True when absent. */
  allow_send_back?: boolean;
  /** WHIT-921: `finalise` on the stage that makes the final document; null on every other. */
  kind?: 'finalise' | null;
  /** WHIT-921: the template the final document stage renders with; null uses the form's. */
  final_template_id?: number | null;
  /** WHIT-1016: values the person letting it through fills in. None when absent. */
  inputs?: RouteTemplateStepInputWire[];
  /** WHIT-1018: the form's people questions whose answers this stage leaves out. None when absent. */
  exclude_named_in?: string[];
  /** WHIT-1712: the role whose holders a person here may ask for an opinion; null asks nobody. */
  opinion_role_id?: number | null;
  /** WHIT-1712: days given to answer, unless a request says otherwise. 7 when absent. */
  opinion_days?: number;
  /** WHIT-1712: whether one person passing it on settles it for the others too. */
  first_act_closes?: boolean;
  /** WHIT-2133: working days to answer; null follows the workspace's setting. */
  answer_days?: number | null;
  canvas_x: number;
  canvas_y: number;
}

/** WHIT-1016: one value a stage asks for. */
export interface RouteTemplateStepInputWire {
  key: string;
  label: string;
  label_ar?: string | null;
  required?: boolean;
  max_length?: number;
  type?: 'text' | 'person' | 'choice';
  /** WHIT-1163: a choice's options. */
  options?: { value: string; label: string; label_ar?: string | null }[];
}

export interface RouteTemplateEdgeWire {
  from: number;
  to: number;
  verdict: RouteFlowVerdict;
}

export interface RouteTemplateGraphWire extends RouteTemplateSummary {
  /** What a step with a null `decision_quorum` will actually do. */
  default_quorum: RouteFlowQuorum;
  /** The tenant's `documents.routing_max_steps` — the authoritative ceiling. */
  max_steps: number;
  steps: RouteTemplateStepWire[];
  edges: RouteTemplateEdgeWire[];
  /**
   * WHIT-920: published forms whose public link takes anonymous submissions
   * through this design. Nobody can send those back for changes.
   */
  anonymous_public_forms?: Array<{ id: number; name: string }>;
  /** WHIT-1859: whether its people get the easy review pages first; absent means off. */
  guided_review?: boolean;
  /** WHIT-1866: the final document is signed by hand, and the applicant told once it is ready. */
  certificate_by_hand?: boolean;
  /** Why this design can't use them; empty when it can. */
  guided_problems?: GuidedProblem[];
  /** WHIT-921: whether a stage may make the final document here (a render service is configured). */
  can_finalise?: boolean;
}

export interface GuidedProblem {
  code: string;
  position: number | null;
}

/** WHIT-1712: what the server gives a stage that says nothing. */
export const DEFAULT_OPINION_DAYS = 7;

/** The wire graph, as the kit editor holds it. */
export function toFlowGraph(wire: RouteTemplateGraphWire): RouteFlowGraph {
  return {
    defaultQuorum: wire.default_quorum,
    steps: wire.steps.map(
      (s): RouteFlowStep => ({
        position: s.position,
        ruleKind: s.rule_kind,
        ruleConfig: s.rule_config,
        label: s.label,
        decision: s.decision,
        decisionQuorum: s.decision_quorum,
        // Defaulted rather than assumed present, so a graph read from a server
        // that predates #1054 draws as `act` instead of `undefined`.
        satisfiedBy: s.satisfied_by ?? 'act',
        // WHIT-920: on unless the design turned it off; a server that predates
        // #1723 sends nothing, which meant on.
        allowSendBack: s.allow_send_back !== false,
        // WHIT-921: carried, so a save keeps the final document stage as it is.
        kind: s.kind === 'finalise' ? 'finalise' : null,
        finalTemplateId: s.final_template_id ?? null,
        // WHIT-1016: carried, so a save keeps what the stage asks for.
        inputs: (s.inputs ?? []).map((input) => ({
          key: input.key,
          label: input.label,
          labelAr: input.label_ar ?? null,
          required: input.required !== false,
          maxLength: input.max_length ?? 100,
          type: input.type === 'person' || input.type === 'choice' ? input.type : 'text',
          ...(input.type === 'choice'
            ? { options: (input.options ?? []).map((o) => ({ value: o.value, label: o.label, labelAr: o.label_ar ?? null })) }
            : {}),
        })),
        excludeNamedIn: s.exclude_named_in ?? [],
        // WHIT-1712: carried, so a save keeps who may be asked for an opinion.
        opinionRoleId: s.opinion_role_id ?? null,
        opinionDays: s.opinion_days ?? DEFAULT_OPINION_DAYS,
        firstActCloses: s.first_act_closes === true,
        answerDays: s.answer_days ?? null,
        canvasX: s.canvas_x,
        canvasY: s.canvas_y,
      })
    ),
    edges: wire.edges.map((e) => ({ from: e.from, to: e.to, verdict: e.verdict })),
  };
}

/**
 * The body for `PUT /api/v1/document-route-templates/{id}/graph`.
 *
 * `default_quorum` and `max_steps` are deliberately NOT sent back. They are
 * facts about the tenant that the server owns and re-derives on every read; a
 * client that echoed them would be offering to overwrite a setting from a canvas.
 */
export function toGraphRequest(graph: RouteFlowGraph): {
  steps: RouteTemplateStepWire[];
  edges: RouteTemplateEdgeWire[];
} {
  return {
    steps: graph.steps.map((s) => ({
      position: s.position,
      rule_kind: s.ruleKind,
      rule_config: s.ruleConfig,
      label: s.label,
      decision: s.decision,
      decision_quorum: s.decisionQuorum,
      // #1054/#1064. WITHOUT THIS LINE A SAVE DESTROYS A DELIVERY STAGE: the
      // server reads a missing `satisfied_by` as `act`, so moving one node on a
      // canvas turned "everybody is told" into "everybody must answer" — for
      // every recipient of that stage, silently, with the trail showing a
      // perfectly ordinary graph save.
      satisfied_by: s.satisfiedBy,
      // WHIT-920: always sent, so a save never turns a stage that has it off
      // back on (the server reads a missing value as on).
      allow_send_back: s.allowSendBack !== false,
      // WHIT-921: only the final document stage says what it is.
      ...(s.kind === 'finalise' ? { kind: 'finalise' as const, final_template_id: s.finalTemplateId ?? null } : {}),
      // WHIT-1016: always sent, so a save never empties what a stage asks for
      // (the server reads a missing list as none). A final document stage asks
      // nobody anything.
      inputs:
        s.kind === 'finalise'
          ? []
          : (s.inputs ?? []).map((input) => ({
              key: input.key,
              label: input.label.trim(),
              label_ar: input.labelAr?.trim() ? input.labelAr.trim() : null,
              required: input.required,
              max_length: input.maxLength,
              // Only a person or a choice is said: a value with no type is text.
              ...(input.type === 'person' ? { type: 'person' as const } : {}),
              ...(input.type === 'choice'
                ? {
                    type: 'choice' as const,
                    options: (input.options ?? []).map((o) => ({
                      value: o.value,
                      label: o.label.trim(),
                      label_ar: o.labelAr?.trim() ? o.labelAr.trim() : null,
                    })),
                  }
                : {}),
            })),
      // WHIT-1018: always sent, so a save never stops leaving people out.
      exclude_named_in: s.kind === 'finalise' ? [] : (s.excludeNamedIn ?? []),
      // WHIT-1712: always sent too, for the same reason.
      opinion_role_id: s.kind === 'finalise' ? null : (s.opinionRoleId ?? null),
      opinion_days: s.opinionDays ?? DEFAULT_OPINION_DAYS,
      first_act_closes: s.kind !== 'finalise' && s.firstActCloses === true,
      // WHIT-2133: carried, so a save never loses it.
      answer_days: s.kind === 'finalise' || s.satisfiedBy === 'delivery' ? null : (s.answerDays ?? null),
      canvas_x: s.canvasX,
      canvas_y: s.canvasY,
    })),
    edges: graph.edges.map((e) => ({ from: e.from, to: e.to, verdict: e.verdict })),
  };
}

/**
 * The shape both of #1003's preview endpoints answer with.
 *
 * The count field is `total`, NOT `count` — verified against a running server
 * rather than assumed. The first draft of this screen read `count`, typechecked,
 * linted, and would have rendered an empty audience line on every node while
 * looking entirely healthy: exactly the class of failure a screen full of
 * fallbacks hides.
 *
 * Only `total` is read. The `sample` of names it also returns is deliberately
 * ignored: this screen shows HOW MANY people a node reaches and never who they
 * are, because a surface that rendered 1,043 rows would have rebuilt the
 * thousand-node problem the whole design exists to avoid.
 */
export interface AudiencePreviewWire {
  data: {
    total: number;
    /**
     * The SERVER's own flag, never re-derived from `total > sample.length`.
     * #1015's picker is emphatic about this and it is right: a client that got
     * it wrong would present ten people as the whole group, which is the single
     * misreading the whole design exists to prevent.
     */
    truncated: boolean;
    sample_size: number;
    sample: Array<{ profile_id: number; display_name?: string | null }>;
  };
}

/**
 * The wire preview in the shape `@whity/ui/audience-group-picker` reads.
 *
 * A mapper rather than matching field names on the wire: the API speaks
 * snake_case like the rest of this backend, and the kit speaks camelCase like a
 * TypeScript component library. One conversion here means neither side has to
 * know about the other's spelling.
 */
export function toAudienceGroupPreview(wire: AudiencePreviewWire): AudienceGroupPreview {
  return {
    total: wire.data.total,
    truncated: wire.data.truncated,
    sampleSize: wire.data.sample_size,
    members: wire.data.sample.map((m) => ({
      profileId: m.profile_id,
      displayName: m.display_name ?? null,
    })),
  };
}

/**
 * Which preview endpoint answers for a given rule kind.
 *
 * Not one endpoint for everything, because #999 deliberately refuses one case:
 * `POST /user-groups/preview` resolves a rule that could DEFINE a group, and a
 * group cannot be defined as another group, so it rejects `rule_kind: "group"`
 * outright — with a message about defining groups, which would be baffling
 * beside a route stage that legitimately names one.
 *
 * A group STAGE is previewed by the stored group it names instead:
 * `GET /user-groups/{id}/preview`. Same resolver, same `preview_sample_size`,
 * same shape — and gated on `groups:read` rather than `groups:write`, so it is
 * the LOOSER of the two, which means a group node is the node most likely to be
 * able to show its size.
 *
 * Returns null when the config cannot address a preview at all (a stage whose
 * rule kind is not yet configured), so the caller shows no audience line rather
 * than a failed request.
 */
export function audiencePreviewRequest(
  ruleKind: string,
  ruleConfig: Record<string, unknown>
): { url: string; init?: RequestInit } | null {
  if (ruleKind === 'group') {
    const groupId = ruleConfig.group_id;
    if (typeof groupId !== 'number') {
      return null;
    }
    return { url: `/api/v1/user-groups/${groupId}/preview` };
  }

  if (Object.keys(ruleConfig).length === 0) {
    return null;
  }

  return {
    url: '/api/v1/user-groups/preview',
    init: {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ rule_kind: ruleKind, rule_config: ruleConfig }),
    },
  };
}
