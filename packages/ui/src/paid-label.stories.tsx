import type { Meta, StoryObj } from "@storybook/react-vite"

import { PaidLabel } from "./paid-label"

const meta = {
  title: "Primitives/PaidLabel",
  component: PaidLabel,
  tags: ["autodocs"],
  args: { children: "Paid add-on" },
} satisfies Meta<typeof PaidLabel>

export default meta
type Story = StoryObj<typeof meta>

export const Playground: Story = {}

export const TheThreeLabels: Story = {
  render: () => (
    <div className="flex flex-wrap items-center gap-3">
      <PaidLabel>Paid plan: [plan name]</PaidLabel>
      <PaidLabel>Paid add-on</PaidLabel>
      <PaidLabel>Paid service</PaidLabel>
    </div>
  ),
}

export const Arabic: Story = {
  render: () => (
    <div dir="rtl" lang="ar" className="flex flex-wrap items-center gap-3">
      <PaidLabel>باقة مدفوعة: [plan name]</PaidLabel>
      <PaidLabel>إضافة مدفوعة</PaidLabel>
      <PaidLabel>خدمة مدفوعة</PaidLabel>
    </div>
  ),
}
