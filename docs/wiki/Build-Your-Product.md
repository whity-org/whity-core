# Build your product on Whity

Sign-in, people, roles, files, notifications, settings and the app around them
are Whity's. You write what makes your product different, in one repository,
and put your brand on it. You don't fork Whity or check it out.

You need [Docker](https://docs.docker.com/get-docker/) and Node.js 20 or newer.
PHP and Composer are only needed to run the tests outside CI.

## 1. Make it

```bash
npx @whity/cli new Learnco --record Course
cd learnco
```

`--record` is the thing your product keeps. It names the example's table, API,
screen and menu entry, so there is nothing to rename later; without it the
command asks. The Arabic menu name is a general word: put yours in
`getFrontendFeatures()`.

This writes a plugin with one table, three API routes and one screen, a theme,
`product.json`, sample data, tests and a CI workflow. All of it is yours to
change.

## 2. Run it

```bash
npx @whity/cli dev
```

This starts a real Whity on your computer: the app, its background workers and
Postgres from the official release, and the web app with its build tools. It
runs the migrations, adds `sample-data.json`, and prints the address and the
sign-in. The first run downloads and builds for several minutes; later ones
take about a minute. It is a whole Whity with a development web server, so stop
it when you are not using it.

| Command | What it does |
|---|---|
| `whity dev` | Start, or bring a running one up to date (new migrations, new libraries) |
| `whity dev --logs` | Follow the logs |
| `whity dev --stop` | Stop. The data stays |
| `whity dev --reset` | Delete the data and start again |

Each product has its own containers, data and port, so several can run at once.
The passwords are for your computer only: the port is open to it alone.

## 3. Change it

What you save shows at once, without restarting:

| To change | Edit |
|---|---|
| The name, home page, hidden menu items, any setting | [`product.json`](Product-File.md) |
| Colours, font and shape | `plugin/themes/brand.json` ([Themes](Theme-Customization.md)) |
| A screen | `plugin/web/screens/` ([Web screens](Plugin-Web-Extensions.md)) |
| What the API does | `plugin/Api/` |
| Routes, permissions, menu entries | `plugin/<Name>Plugin.php` ([Plugins](Plugin-Development.md)) |

For a new table, add a class to `plugin/Migrations/`, name it in
`getMigrations()` and the table in `getTables()`, and run `whity dev` again.
Give it a `tenant_id` column: every customer workspace is in the same database,
and `WorkspaceTables` keeps each one to its own rows.

For a second screen, add an entry to `getFrontendFeatures()` and the component
under the same id in `plugin/web/whity-web-extension.tsx`.

An npm library goes in `plugin/web/package.json` with its `package-lock.json`.
React, Next and `@whity/*` are the host's and stay out of it. Then stop and
start `whity dev`.

## 4. Test it

```bash
composer install
composer test
```

The tests include Whity's own check that no table or query can reach another
workspace's rows. The same tests run on GitHub for every pull request.

## What to know

- `product.json` sets defaults. What an administrator saves in Settings wins,
  and an update never overwrites it. It needs the Whity release after 0.2.40;
  an older one ignores the file.
- `"whity"` in `product.json` is the release you build on. To move to a newer
  one, change it, put the same release in `composer.json`, and run `whity dev`.
- Printing documents to PDF needs Whity's render service, which `whity dev`
  doesn't start.
- `whity dev --core <path>` runs on a Whity checkout instead of a release, for
  work on Whity itself.
