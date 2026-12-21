- **People can join their organisation's workspace by signing in with their
  work address.** With `auth.sso_email_domain_join` on, someone the operator's
  identity provider signs in with a verified address has their invitations
  accepted and joins any workspace that proved it owns their email domain (the
  DNS check) with auto-join on, in that claim's role and within its seat limit.
  An approved list of people is a list of invitations. Off by default.
