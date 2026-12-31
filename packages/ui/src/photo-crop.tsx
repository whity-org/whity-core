"use client"

import * as React from "react"

import { Button } from "./button"
import { Icon } from "./icon"
import { Slider } from "./slider"
import { cn } from "./utils"

/** Where a photo sits under the circle. Distances are parts of the circle's width, so they hold at any size. */
export interface PhotoPlace {
  zoom: number
  x: number
  y: number
  /** Quarter turns. */
  turn: 0 | 90 | 180 | 270
}

const MAX_ZOOM = 4
const START: PhotoPlace = { zoom: 1, x: 0, y: 0, turn: 0 }

interface PhotoSize {
  width: number
  height: number
}

/** The photo's width at zoom 1, as parts of the circle's: its shorter side fills the circle. */
function widthInCircle(photo: PhotoSize): number {
  return photo.width / Math.min(photo.width, photo.height)
}

/** The same place, moved so that the photo covers the whole circle. */
export function insideCircle(place: PhotoPlace, photo: PhotoSize): PhotoPlace {
  const zoom = Math.min(MAX_ZOOM, Math.max(1, place.zoom))
  const short = Math.min(photo.width, photo.height)
  const lying = place.turn === 90 || place.turn === 270
  const [width, height] = lying ? [photo.height, photo.width] : [photo.width, photo.height]
  const limit = (side: number, at: number) => {
    const room = ((side / short) * zoom - 1) / 2
    return Math.min(room, Math.max(-room, at)) || 0
  }
  return { ...place, zoom, x: limit(width, place.x), y: limit(height, place.y) }
}

/**
 * The part under the circle as a small square JPEG. It is drawn again from its
 * pixels, so nothing the camera wrote into the file (the place, the time, the
 * phone) goes along.
 */
export async function drawPhoto(
  image: HTMLImageElement,
  place: PhotoPlace,
  { side = 400, maxBytes = 200_000 }: { side?: number; maxBytes?: number } = {}
): Promise<Blob> {
  const canvas = document.createElement("canvas")
  canvas.width = side
  canvas.height = side
  const pen = canvas.getContext("2d")
  if (!pen) throw new Error("no canvas")
  const photo = { width: image.naturalWidth, height: image.naturalHeight }
  const at = insideCircle(place, photo)
  // A picture with see-through parts gets white behind it: a JPEG would make them black.
  pen.fillStyle = "white"
  pen.fillRect(0, 0, side, side)
  pen.imageSmoothingQuality = "high"
  pen.translate(side / 2 + at.x * side, side / 2 + at.y * side)
  pen.rotate((at.turn * Math.PI) / 180)
  const width = widthInCircle(photo) * at.zoom * side
  const height = (width * photo.height) / photo.width
  pen.drawImage(image, -width / 2, -height / 2, width, height)
  for (const quality of [0.9, 0.75, 0.55]) {
    const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, "image/jpeg", quality))
    if (blob && blob.size <= maxBytes) return blob
  }
  throw new Error("too large")
}

/** The photo at a place, in a circle that fills its box. */
function PlacedPhoto({ src, photo, place }: { src: string; photo: PhotoSize; place: PhotoPlace }) {
  const width = widthInCircle(photo) * 100
  return (
    <img
      src={src}
      alt=""
      draggable={false}
      className="pointer-events-none absolute max-w-none select-none"
      style={{
        width: `${width}%`,
        insetInlineStart: `${50 - width / 2 + place.x * 100}%`,
        top: `${50 - (width * photo.height) / photo.width / 2 + place.y * 100}%`,
        transform: `rotate(${place.turn}deg) scale(${place.zoom})`,
      }}
    />
  )
}

export interface PhotoCropLabels {
  /** What the area is, for a screen reader. */
  area: string
  hint: string
  zoom: string
  turn: string
  preview: string
}

const LABELS: PhotoCropLabels = {
  area: "Your photo. The arrow keys move it.",
  hint: "Drag to move it, pinch to zoom.",
  zoom: "Zoom",
  turn: "Turn",
  preview: "How it’ll look",
}

/**
 * A photo under a circle (M.38): drag to move, pinch, the wheel or the slider
 * to zoom, a button for a quarter turn, and how it looks at the sizes of a
 * list. Everything works with one thumb, and with the keyboard.
 * {@link drawPhoto} makes the picture from the place it reports.
 */
export function PhotoCrop({
  image,
  onChange,
  labels,
  className,
}: {
  /** A photo that has loaded. */
  image: HTMLImageElement
  onChange: (place: PhotoPlace) => void
  labels?: Partial<PhotoCropLabels>
  className?: string
}) {
  const L = { ...LABELS, ...labels }
  const photo = { width: image.naturalWidth, height: image.naturalHeight }
  const [place, setPlace] = React.useState(START)
  const circle = React.useRef<HTMLDivElement>(null)
  const fingers = React.useRef(new Map<number, { x: number; y: number }>())

  const move = (change: (now: PhotoPlace) => PhotoPlace) =>
    setPlace((now) => insideCircle(change(now), { width: image.naturalWidth, height: image.naturalHeight }))

  React.useEffect(() => onChange(place), [place, onChange])

  // React listens to the wheel passively, and then the page would scroll along.
  React.useEffect(() => {
    const area = circle.current
    if (!area) return
    const onWheel = (event: WheelEvent) => {
      event.preventDefault()
      setPlace((now) =>
        insideCircle({ ...now, zoom: now.zoom * Math.exp(-event.deltaY / 400) }, { width: image.naturalWidth, height: image.naturalHeight })
      )
    }
    area.addEventListener("wheel", onWheel, { passive: false })
    return () => area.removeEventListener("wheel", onWheel)
  }, [image])

  const drag = (event: React.PointerEvent<HTMLDivElement>) => {
    const before = fingers.current.get(event.pointerId)
    if (!before) return
    const side = event.currentTarget.getBoundingClientRect().width || 1
    const now = { x: event.clientX, y: event.clientY }
    const other = [...fingers.current].find(([id]) => id !== event.pointerId)?.[1]
    fingers.current.set(event.pointerId, now)
    if (other) {
      const apart = (a: { x: number; y: number }) => Math.hypot(a.x - other.x, a.y - other.y) || 1
      move((at) => ({ ...at, zoom: (at.zoom * apart(now)) / apart(before) }))
    } else {
      move((at) => ({ ...at, x: at.x + (now.x - before.x) / side, y: at.y + (now.y - before.y) / side }))
    }
  }
  const lift = (event: React.PointerEvent) => void fingers.current.delete(event.pointerId)

  const onKeyDown = (event: React.KeyboardEvent) => {
    const step = { ArrowLeft: [-0.04, 0], ArrowRight: [0.04, 0], ArrowUp: [0, -0.04], ArrowDown: [0, 0.04] }[event.key]
    if (!step) return
    event.preventDefault()
    move((at) => ({ ...at, x: at.x + step[0], y: at.y + step[1] }))
  }

  return (
    <div data-slot="photo-crop" className={cn("flex flex-col gap-4", className)}>
      {/* A photo has no reading direction: left stays left in Arabic too. */}
      <div
        ref={circle}
        dir="ltr"
        role="group"
        tabIndex={0}
        aria-label={L.area}
        onPointerDown={(event) => {
          event.currentTarget.setPointerCapture?.(event.pointerId)
          fingers.current.set(event.pointerId, { x: event.clientX, y: event.clientY })
        }}
        onPointerMove={drag}
        onPointerUp={lift}
        onPointerCancel={lift}
        onKeyDown={onKeyDown}
        className="relative mx-auto aspect-square w-full max-w-[280px] cursor-grab touch-none overflow-hidden rounded-full bg-muted outline-none focus-visible:ring-3 focus-visible:ring-ring/50 active:cursor-grabbing"
      >
        <PlacedPhoto src={image.src} photo={photo} place={place} />
      </div>
      <p className="text-center text-sm text-muted-foreground">{L.hint}</p>
      <div className="flex items-end gap-3">
        <Slider
          className="min-w-0 flex-1"
          label={L.zoom}
          aria-label={L.zoom}
          min={1}
          max={MAX_ZOOM}
          step={0.05}
          value={[place.zoom]}
          showValueBadge={false}
          showInput={false}
          onValueChange={([zoom]) => move((at) => ({ ...at, zoom }))}
        />
        <Button
          type="button"
          variant="outline"
          onClick={() => move((at) => ({ ...at, x: -at.y, y: at.x, turn: ((at.turn + 90) % 360) as PhotoPlace["turn"] }))}
        >
          <Icon name="rotate" size={18} />
          {L.turn}
        </Button>
      </div>
      <div className="flex items-center gap-3 text-sm text-muted-foreground">
        {L.preview}
        {[48, 32, 24].map((side) => (
          <span key={side} dir="ltr" className="relative shrink-0 overflow-hidden rounded-full bg-muted" style={{ width: side, height: side }}>
            <PlacedPhoto src={image.src} photo={photo} place={place} />
          </span>
        ))}
      </div>
    </div>
  )
}
