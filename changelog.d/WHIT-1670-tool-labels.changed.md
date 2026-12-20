- **MCP tool labels can't claim a write is a read.** A plugin route's declared
  `mcp_annotations` can no longer say a POST, PUT, PATCH or DELETE is
  read-only, or a DELETE is not destructive; the label is refused and the
  route is reported. Core keeps its own read-only POSTs (checks, previews). A plugin's own tool can't be both read-only and
  destructive. On a directory connector (a `guided` toolset) every listed tool
  says whether it changes data, and a plugin tool labelled read-only that
  tries to write is refused and rolled back.
