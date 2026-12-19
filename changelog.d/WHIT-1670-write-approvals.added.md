- **A plugin can ask that AI apps' writes wait for a person.** A toolset
  declared with `writesNeedApproval: true` turns every write an AI app asks
  for there, a person's own app or a workspace agent, into a proposal in that
  person's Approvals; accepting it runs the write once. Reads run as before.
