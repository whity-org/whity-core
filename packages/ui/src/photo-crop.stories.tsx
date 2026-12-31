import * as React from "react"
import type { Meta, StoryObj } from "@storybook/react-vite"

import { PhotoCrop } from "./photo-crop"

const meta = {
  title: "Components/PhotoCrop",
  component: PhotoCrop,
  tags: ["autodocs"],
} satisfies Meta<typeof PhotoCrop>

export default meta

const SAMPLE = `data:image/svg+xml,${encodeURIComponent(
  '<svg xmlns="http://www.w3.org/2000/svg" width="600" height="400"><rect width="600" height="400" fill="#cfe0f5"/><circle cx="300" cy="170" r="80" fill="#0961bb"/><rect x="180" y="270" width="240" height="130" rx="60" fill="#0b3f75"/></svg>'
)}`

function Example() {
  const [image, setImage] = React.useState<HTMLImageElement | null>(null)
  React.useEffect(() => {
    const next = new Image()
    next.onload = () => setImage(next)
    next.src = SAMPLE
  }, [])
  return image && <PhotoCrop image={image} onChange={() => {}} className="w-80" />
}

/** A photo is placed under a circle before it becomes somebody's picture. */
export const Default: StoryObj = { render: () => <Example /> }
