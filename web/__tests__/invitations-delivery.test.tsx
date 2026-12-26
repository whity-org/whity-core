/**
 * WHIT-1715: the Users screen says what became of an invitation's email. A link
 * to pass on by hand appears only when the server sends no email.
 */

import React from "react";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { InvitationsPanel } from "@/app/(protected)/admin/users/invitations-panel";

const addToast = jest.fn();
jest.mock("@/lib/toast-context", () => ({ useToast: () => ({ addToast }) }));
jest.mock("@/hooks/useCapabilities", () => ({
  useCapabilities: () => ({ hasPermission: () => true }),
}));

const row = {
  id: 7,
  email: "sara@example.test",
  role_id: 2,
  role_name: "user",
  status: "pending",
  expires_at: "2026-12-28 10:00:00",
  created_at: "2026-12-21 10:00:00",
};
const mockGet = jest.fn();
const mockPost = jest.fn();
jest.mock("@/lib/api/client", () => ({
  api: {
    GET: (...args: unknown[]) => mockGet(...args),
    POST: (...args: unknown[]) => mockPost(...args),
  },
}));

const LINK = "https://app.test/accept-invitation?token=abc";

async function resend(answer: Record<string, unknown>) {
  mockPost.mockResolvedValue({
    data: { data: { ...row, ...answer } },
    response: { ok: true },
  });
  const user = userEvent.setup();
  render(<InvitationsPanel />);
  await user.click(
    await screen.findByRole("button", { name: "Invitation actions" }),
  );
  await user.click(await screen.findByRole("menuitem", { name: "Resend" }));
  await waitFor(() => expect(mockPost).toHaveBeenCalled());
  return user;
}

beforeEach(() => {
  jest.clearAllMocks();
  mockGet.mockResolvedValue({ data: { data: [row] } });
});

test("a sent email is reported as sent, with no link", async () => {
  await resend({ delivery: "sent" });
  await waitFor(() =>
    expect(addToast).toHaveBeenCalledWith(
      expect.stringContaining("was sent to sara@example.test"),
      "success",
    ),
  );
  expect(screen.queryByText("No email was sent")).not.toBeInTheDocument();
});

test("with email off it says so and the link can be copied", async () => {
  const user = await resend({ delivery: "off", link: LINK });
  expect(await screen.findByText("No email was sent")).toBeInTheDocument();
  expect(screen.getByText(/They choose a password on the page it opens/)).toBeInTheDocument();
  expect(screen.getByLabelText("Invitation link")).toHaveValue(LINK);
  expect(addToast).not.toHaveBeenCalled();
  await user.click(screen.getByRole("button", { name: "Copy link" }));
  await waitFor(() =>
    expect(addToast).toHaveBeenCalledWith("Link copied.", "success"),
  );
  expect(await navigator.clipboard.readText()).toBe(LINK);
});

test("a refused email is an error, not a success", async () => {
  await resend({ delivery: "failed" });
  await waitFor(() =>
    expect(addToast).toHaveBeenCalledWith(
      expect.stringContaining("could not be sent"),
      "error",
    ),
  );
  expect(screen.queryByText("No email was sent")).not.toBeInTheDocument();
});

test("offers no Resend for the first owner's, which only the server sends", async () => {
  mockGet.mockResolvedValue({ data: { data: [{ ...row, makes_owner: true }] } });
  const user = userEvent.setup();
  render(<InvitationsPanel />);
  await user.click(await screen.findByRole("button", { name: "Invitation actions" }));
  expect(await screen.findByRole("menuitem", { name: "Revoke" })).toBeInTheDocument();
  expect(screen.queryByRole("menuitem", { name: "Resend" })).toBeNull();
  expect(screen.queryByRole("menuitem", { name: "Wrong address?" })).toBeNull();
});
