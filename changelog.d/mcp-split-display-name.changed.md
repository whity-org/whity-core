- **A plugin's MCP address carries the plugin's name.** An AI app connecting to
  a plugin's own address, such as `/mcp/elmak.connector`, now shows the title
  the plugin gave that toolset ("Elmak") instead of a name made from
  "whity-core/elmak.connector". The title is sent as the server's display
  `title` and as the sign-in metadata's `resource_name`. Core and operator
  splits keep "Whity · <split>".
