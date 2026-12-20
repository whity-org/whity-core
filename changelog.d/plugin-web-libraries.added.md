- **Plugin screens can bring their own libraries and static files.** A
  `package.json` and lockfile in the plugin's `web/` folder are installed by
  the web image build with React shared from the host, and `web/public/` is
  served at `/plugin-assets/<Plugin>/` and linked with `host.asset()`, so a
  plugin can use a scanner or chart library without core shipping it.
