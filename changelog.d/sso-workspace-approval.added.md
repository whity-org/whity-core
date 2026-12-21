- **Workspaces made on a first single sign-on can wait for approval.** With
  `auth.sso_self_provision_approval_required` on, a person who signs in through
  the operator's identity provider and creates a workspace sees that it is
  waiting, and the workspace appears in the system workspace's pending
  registrations until someone approves it. For installations that vet each new
  customer by hand. Off by default.
