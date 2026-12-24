import type { Meta, StoryObj } from "@storybook/nextjs-vite"

import TenantsPage from "@/app/(protected)/admin/tenants/page"
import { arabicHandlers, withArabic } from "../../.storybook/arabic"
import { capabilitiesHandler, defaultHandlers, http, HttpResponse, MOCK_USER } from "../../.storybook/mocks"

/** The operator's workspaces, two of them closing: one that waits now, and one that will. */
const tenant = (id: number, en: string, ar: string, over: object = {}) => ({
  id, name: en, nameLanguage: "en", names: { en, ar }, slug: en.toLowerCase(), userCount: 4, createdAt: "2026-03-02T08:00:00Z",
  closesAt: null, plan: null, status: { state: "active", daysLeft: null }, ...over,
})
const northwind = { closesAt: "2026-12-20T09:00:00Z", userCount: 0 }
const orbit = { closesAt: "2027-01-03T09:00:00Z", userCount: 2 }

const pageHandlers = [
  capabilitiesHandler(["tenants:read", "tenants:write", "tenants:delete"]),
  http.get("*/api/v1/me", () => HttpResponse.json({ user: { ...MOCK_USER, tenant_id: 0 }, memberships: [] })),
  http.get("*/api/v1/tenants", () =>
    HttpResponse.json({
      data: [tenant(3, "Northwind", "نورث ويند", northwind), tenant(4, "Orbit", "أوربت", orbit), tenant(5, "Sunrise", "صن رايز")],
      pagination: { page: 1, perPage: 100, total: 3, totalPages: 1 },
      waitingDeletions: [
        {
          ...tenant(3, "Northwind", "نورث ويند", northwind), since: "2026-12-20T10:00:00Z", ahead: false,
          reasons: [
            { code: "files", details: ["tenants/3/documents/2026/contract.pdf", "tenants/3/branding/logo.png"], more: 4 },
            { code: "refund", details: [], more: 0 },
          ],
        },
        {
          ...tenant(4, "Orbit", "أوربت", orbit), since: "2026-12-20T10:00:00Z", ahead: true,
          reasons: [{ code: "plugin_table", details: ["acme_orders", "acme_order_lines"], more: 0 }],
        },
      ],
    })
  ),
]

const meta = {
  title: "Admin/Workspaces",
  component: TenantsPage,
  parameters: { nextjs: { appDirectory: true }, msw: { handlers: [...pageHandlers, ...defaultHandlers] } },
} satisfies Meta<typeof TenantsPage>

export default meta
type Story = StoryObj<typeof meta>

export const DeletionsWaiting: Story = {}

export const DeletionsWaitingArabic: Story = {
  decorators: [withArabic],
  parameters: { msw: { handlers: [...arabicHandlers, ...pageHandlers, ...defaultHandlers] } },
}
