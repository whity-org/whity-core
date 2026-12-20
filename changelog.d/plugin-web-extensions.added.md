- **Plugins can ship their own screens inside Whity's shell.** A plugin an
  operator installs can include a `web/` folder whose React screens are compiled
  into the web app and render with the sidebar, Ctrl+K, the phone layout and
  Arabic, each with its own addresses under `/admin/x/<feature>/…`. Nothing is
  loaded at run time. A product built on Whity gets every new shell feature by
  rebuilding on the new core release. The DemoCatalog reference plugin's screen
  now lives in the plugin instead of in the web app.
