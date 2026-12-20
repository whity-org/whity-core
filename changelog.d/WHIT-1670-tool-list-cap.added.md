- **A plugin can cap how many tools its MCP address lists.** A toolset declared
  with `toolListLimit` (10 to 500) lists at most that many operations on its
  guided address, reads before writes; the rest are found with
  `search_operations` and still called by name. The list says how many it
  left out (`_meta["dev.whity/unlistedOperations"]`).
