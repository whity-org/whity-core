"use client"

import * as React from "react"
import { avatarPatternShapes } from "./avatar-pattern"
import { Icon } from "./icon"
import { Mark } from "./mark"
import { cn } from "./utils"

/** The seeded pattern (M.34) as SVG elements: no markup is ever injected. */
function AvatarPattern({ seed, hue }: { seed: string; hue?: number }) {
  const { background, rotate, shapes } = avatarPatternShapes(seed, hue)
  return (
    <svg data-slot="avatar-pattern" viewBox="0 0 40 40" aria-hidden="true" className="block size-full rounded-full">
      <rect width="40" height="40" fill={background} />
      <g transform={`rotate(${rotate} 20 20)`}>
        {shapes.map((shape, index) =>
          shape.kind === "circle" ? (
            <circle key={index} cx={shape.cx} cy={shape.cy} r={shape.r} fill={shape.fill} />
          ) : (
            <rect
              key={index}
              x={shape.x}
              y={shape.y}
              width={shape.width}
              height={shape.height}
              rx={shape.rx}
              fill={shape.fill}
              {...(shape.dash ? { stroke: shape.stroke, strokeWidth: 2.6, strokeDasharray: "4.5 3" } : {})}
              {...(shape.rotate != null ? { transform: `rotate(${shape.rotate} 20 24)` } : {})}
            />
          )
        )}
      </g>
    </svg>
  )
}

export type ActorKind = "person" | "agent" | "system"

/** Who a picture is of. Ids only: never an email address or a name. */
export interface PersonIdentity {
  /** The person's profile id, the same in every workspace. */
  personId?: number | string | null
  /** The contact's id, for a customer or supplier. It wins, so they look as they do in Contacts. */
  contactId?: number | string | null
}

/**
 * The one rule for a person's generated picture (M.35): the same person looks the
 * same on every screen. Undefined when only a name is known, and then the Avatar
 * shows initials.
 */
function personSeed({ personId, contactId }: PersonIdentity): string | undefined {
  if (contactId != null && contactId !== "") return `contact-${contactId}`
  if (personId != null && personId !== "") return String(personId)
  return undefined
}

/** The picture somebody chose for themselves (M.34): another pattern, or a photo. */
export interface PersonPicture {
  /** The seed of the pattern they picked. */
  seed?: string | null
  /** The address of their photo. */
  src?: string | null
}

/**
 * Where an app keeps the pictures people chose. An Avatar asks here by profile
 * id, so a new screen shows them without doing anything for it.
 */
export interface PersonPictureStore {
  /** Somebody is on the screen: find out what they chose. */
  want: (personId: string) => void
  /** What is known now; undefined shows the pattern of their id. The same object until it changes. */
  get: (personId: string) => PersonPicture | undefined
  subscribe: (changed: () => void) => () => void
}

const PersonPictureContext = React.createContext<PersonPictureStore | null>(null)

/** Gives every Avatar below it the pictures people chose. */
const PersonPictureProvider = PersonPictureContext.Provider

const nothingToWatch = () => () => {}

function useChosenPicture(personId: string | null): PersonPicture | undefined {
  const store = React.useContext(PersonPictureContext)
  const read = () => (personId == null ? undefined : store?.get(personId))
  React.useEffect(() => {
    if (personId != null) store?.want(personId)
  }, [store, personId])
  return React.useSyncExternalStore(store?.subscribe ?? nothingToWatch, read, () => undefined)
}

/** Up to two initials, from the first letters of the first two words. */
function initials(name: string): string {
  return (
    name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((word) => word.charAt(0))
      .join("")
      .toUpperCase() || "?"
  )
}

/**
 * Who did something, at a glance: people get their own Whity pattern (M.34) or a
 * photo, agents the robot face on the tint, and the system the Whity mark.
 * Pass `personId` (or `contactId`) for every person: initials are only for
 * somebody known by nothing but a name.
 * Agents never get a human face or a photo (stage 8). An optional dot shows
 * presence. The reference is docs/design/components/Avatar (`.wy-avatar`).
 */
function Avatar({
  name,
  kind = "person",
  src,
  personId,
  contactId,
  pattern,
  hue,
  size = 32,
  status,
  labels,
  className,
}: PersonIdentity & {
  name: string
  kind?: ActorKind
  /** A photo, for people only. */
  src?: string
  /** Another stable seed, for somebody who is neither a person nor a contact yet. Never an email address. */
  pattern?: string
  /** The hue of the installation colour where the account was made (`brandHue`); Whity Blue by default. */
  hue?: number
  size?: number
  status?: "online" | "busy" | "offline"
  /** Overrides for the accessible name suffixes, e.g. Arabic. */
  labels?: { agent?: string }
  className?: string
}) {
  const L = { agent: "agent", ...labels }
  // What the screen gives wins, and a contact is not asked about: only people choose a picture.
  const asked = kind === "person" && !src && pattern == null && contactId == null && personId != null && personId !== ""
  const chosen = useChosenPicture(asked ? String(personId) : null)
  const [missing, setMissing] = React.useState<string | null>(null)
  const photo = src ?? chosen?.src ?? undefined
  const seed = pattern ?? chosen?.seed ?? personSeed({ personId, contactId })
  return (
    <span
      data-slot="avatar"
      data-kind={kind}
      role="img"
      aria-label={kind === "agent" ? `${name} (${L.agent})` : name}
      style={{ width: size, height: size, fontSize: Math.max(11, Math.round(size * 0.36)) }}
      className={cn(
        "relative inline-grid shrink-0 place-items-center rounded-full leading-none font-semibold",
        kind === "agent" && "bg-primary-tint text-primary-tint-foreground",
        kind === "system" && "bg-card shadow-[inset_0_0_0_1px_var(--border)]",
        // In the dark a skin's quiet fill can be the card's own colour: the line keeps the circle.
        kind === "person" && "bg-muted text-foreground dark:shadow-[inset_0_0_0_1px_var(--border)]",
        className
      )}
    >
      {kind === "agent" ? (
        <Icon name="robot" size={Math.round(size * 0.56)} stroke={2} />
      ) : kind === "system" ? (
        <Mark size={Math.round(size * 0.62)} label="" />
      ) : photo && photo !== missing ? (
        <img src={photo} alt="" onError={() => setMissing(photo)} className="size-full rounded-full object-cover" />
      ) : seed != null ? (
        <AvatarPattern seed={seed} hue={hue} />
      ) : (
        initials(name)
      )}
      {status && (
        <span
          aria-hidden="true"
          className={cn(
            "absolute -end-px -bottom-px box-border size-[32%] min-h-2 min-w-2 rounded-full border-2 border-card",
            status === "online" ? "bg-success" : status === "busy" ? "bg-warning" : "bg-muted-foreground"
          )}
        />
      )}
    </span>
  )
}

export { Avatar, PersonPictureProvider, initials, personSeed }
