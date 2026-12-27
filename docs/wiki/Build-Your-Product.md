# Build your product on Whity

[العربية](Build-Your-Product-ar.md)

Sign-in, people, roles, files, notifications, settings and the app around them
are Whity's. You write what makes your product different, in one repository,
and put your brand on it. You don't need a copy of Whity's code.

You need [Docker](https://docs.docker.com/get-docker/), open and running, and
[Node.js](https://nodejs.org/en/download) 22.18 or newer. You don't need to install PHP, though
what the API does is written in it and the screens are written in React.

Steps 1 to 3 get you to your first change in about 10 minutes, most of it one download.

Three words come back below. A **plugin** is the part you write: it adds tables, an API and screens
to Whity. A **skin** is your brand: colours, fonts, logo and words. A **workspace** is one customer's
own space.

## 1. Make it

```bash
npm install -g @whity/cli
whity new Learnco --record Course
cd learnco
```

The first line installs the `whity` command, once. The folder gets the product's name in small letters.

`--record` is the thing your product keeps. It names the example's table, API,
screen and menu entry, so there is nothing to rename later; without it the
command asks. The Arabic menu name is a general word: put yours in
`getFrontendFeatures()`.

This writes a plugin with one table, three API routes and one screen, a skin,
`product.json`, sample data, tests and a CI workflow. All of it is yours to
change.

## 2. Run it

```bash
whity dev
```

This starts a real Whity on your computer: the app, its background workers and
Postgres from the official release, and the web app with its build tools. It
runs the migrations, adds `sample-data.json`, and prints the address and the
sign-in. The first run takes 3 to 10 minutes, most of it one download; later
ones take under a minute. Then you have your terminal back and it keeps running.

Open the address (`http://localhost:3200` for your first product) and sign in
with the email and password it printed. You land on your own screen, with three
example records. It is a whole Whity with a development web server, so stop it
when you are not using it.

| Command | What it does |
|---|---|
| `whity dev` | Start, or bring a running one up to date (new migrations, new libraries) |
| `whity dev --logs` | Follow the logs |
| `whity dev --stop` | Stop. The data stays |
| `whity dev --reset` | Delete the data and start again |

Each product has its own containers, data and port, so several can run at once.
The passwords are for your computer only: the port is open to it alone.

## 3. Change it

Try it now: open `plugin/LearncoPlugin.php`, find `'en' => 'Courses'`, make it
`'en' => 'Our courses'`, save, and reload the page. The menu has the new name.

What you save shows after a reload, without restarting:

| To change | Edit |
|---|---|
| The name, home page, hidden menu items, any setting | [`product.json`](Product-File.md) |
| Your brand: colours, fonts, logo, menu, sign-in, words | `plugin/skin/` ([Brand your product](Brand-Your-Product.md)) |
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

Without PHP on your computer, run the tests in a container (on Windows, in Git Bash with
`MSYS_NO_PATHCONV=1` in front):

```bash
docker run --rm -v "$PWD:/app" composer:2 sh -c "composer install && composer test"
```

With PHP and Composer, it is `composer install` and then `composer test`. It ends with `OK`.

The tests include Whity's own check that no table or query can reach another
workspace's rows. The same tests run on GitHub for every pull request.

## 5. Check it

```bash
whity check
```

This builds the two images your product ships as, on the release in
`product.json`: the app image, with your plugin and `product.json` in it, and
the web image, with your screens type-checked and compiled in. Then it loads
the plugin in the app image and names everything that release would refuse or
silently leave out: a menu entry, a skin, a setting, a missing migration. It
needs [Git](https://git-scm.com/downloads), and the web image takes 5 to 15 minutes. It is done when
it says `It fits Whity`.

`whity check --whity v0.2.41` asks the same about another release, and `--save`
moves the product to it when it passes. It doesn't run your tests or start a
database; `composer test` and `whity dev` do.

## 6. Ship it

GitHub builds the images for you, so the product needs a repository there. Make an empty one on
GitHub, then, in the product's folder and with your own address:

```bash
git init -b main
git add .
git commit -m "First version"
git remote add origin https://github.com/acme/learnco.git
git push -u origin main
```

In the rest of this step `acme/learnco` stands for your own account and repository.

`.github/workflows/images.yml` runs the check for every pull request. On `main`
and on tags like `v1.2.0` it also pushes the images to your repository's own
packages: `ghcr.io/<owner>/<repo>` and `ghcr.io/<owner>/<repo>/web`, tagged with
the commit and `latest` or the version tag. To make a version:

```bash
git tag v1.2.0
git push origin v1.2.0
```

To run them, [install Whity](Whity-CLI.md) at the release in `product.json` and
put this `docker-compose.override.yml` beside its compose file:

```yaml
x-product: &product
  image: ghcr.io/acme/learnco:v1.2.0
services:
  frankenphp: *product
  queue-worker: *product
  events-relay: *product
  scheduler: *product
  health-watch: *product
  web:
    image: ghcr.io/acme/learnco/web:v1.2.0
```

GitHub keeps new packages private. On the server, sign Docker in first with `docker login ghcr.io`:
your GitHub name, and a [token](https://docs.github.com/en/packages/working-with-a-github-packages-registry/working-with-the-container-registry#authenticating-to-the-container-registry)
that may read packages. Or make the two packages public on GitHub.

Then, in that folder, make your product's tables and start it:

```bash
docker compose pull
docker compose run --rm frankenphp php bin/whity-cli migrate run
docker compose up -d
```

The first time, sign in and
[make a workspace for the people who will use your product](Whity-CLI.md#after-you-sign-in) (step 3 there).
Open your screen in that workspace. The System workspace, where you start, is only for running Whity:
your product can't keep records in it.

Run the three commands again each time you change the version. Without the second line your
screens open, but the tables behind them don't exist.

`.github/workflows/whity-update.yml` looks for a newer Whity every day. When the
product passes the check and its tests there, it opens a pull request that moves
to it; when it doesn't, the run fails and says why. Turn on **Settings › Actions
› General › Allow GitHub Actions to create and approve pull requests** for it.

Both files call workflows kept in Whity, at the tag `product-v1`. They need
Whity 0.2.41 or newer. Only a
Whity release moves that tag, so a fix reaches you without an edit. To decide
about each change yourself, put a full commit of whity-core in place of
`product-v1`; the `whity` command they run always comes from that same commit:

```yaml
uses: whity-org/whity-core/.github/workflows/product-images.yml@<40-character commit>
```

What they may do in your repository: the check only reads. The push job can
write packages. The job that opens the update pull request can write to the
repository, and runs none of your code.

A screen library from a private npm registry needs a token: set
`PLUGIN_NPM_TOKEN` for `whity check`, and pass it to both workflows as the
secret `plugin_npm_token`.

## What to know

- `product.json` sets defaults. What an administrator saves in Settings wins,
  and an update never overwrites it. It needs Whity 0.2.41 or newer;
  an older one ignores the file.
- `"whity"` in `product.json` is the release you build on. To move to a newer
  one, run `whity check --whity <release> --save`, then `composer update` and
  `whity dev`.
- A product made for Whity 0.2.40 or older gets a theme in
  `plugin/themes/brand.json` instead of a skin, because those releases have no
  skins. To move it, see [Brand your product](Brand-Your-Product.md).
- Printing documents to PDF needs Whity's render service, which `whity dev`
  doesn't start.
- `whity dev --core <path>` runs on a Whity checkout instead of a release, for
  work on Whity itself.
