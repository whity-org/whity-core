# Install Whity

[العربية](Whity-CLI-ar.md)

You copy a few commands, answer two questions, and Whity runs on your own server. Somebody else
looks after your computers? Send them this page. It takes about 10 minutes, most of it waiting for
downloads.

## Install

**Only trying it, on your own computer?** Install [Docker Desktop](https://docs.docker.com/get-docker/)
and [Node.js](https://nodejs.org/en/download), open Docker Desktop, and go to step 4.

**For your team** you need two things first:

- **A server:** a rented computer that is always on. Choose Ubuntu 24.04 and 4 GB
  of memory, with nothing else on it. With less than 2 GB Whity is slow. If your hosting company
  has a firewall, let ports 80 and 443 through.
- **A web address** for Whity, such as `office.example.com`. Where you bought the name, add an
  "A record" for it with your server's number (its IP address). It can take an hour or more before
  the address works everywhere.

Then:

1. **Open a terminal.** It is the app called Terminal on a Mac and PowerShell on Windows. Paste one
   command at a time, press Enter, and wait until it is finished.
2. **Connect to the server**, with its own number in place of this one. Your hosting company gave
   you the password; nothing shows while you type it. The first time it asks whether you want to
   continue connecting: type `yes`.

   ```bash
   ssh root@203.0.113.10
   ```

3. **Add the two programs Whity needs**, Docker and Node.js:

   ```bash
   curl -fsSL https://get.docker.com | sh
   curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
   apt-get install -y nodejs
   ```

   They print a lot, warnings included. Docker's ends with a long one about "rootless" mode. That
   is normal: when you can type again, paste the next command.

4. **Install Whity:**

   ```bash
   npm install -g @whity/cli
   whity install
   ```

   It asks for the web address and your email. On your own computer, leave the web address empty and
   press Enter. Then it downloads and starts Whity. That takes 2 to 10 minutes, and the screen can
   stand still meanwhile. It is done when it says "Whity is ready."

   - If it ends with "it opens once the certificate is in", Whity runs but the web address does not
     reach this server yet. Check the A record and ports 80 and 443, then run the command it printed.
   - npm may say that a new version of npm is available. You can ignore it.
   - On Windows, if PowerShell says that running scripts is disabled, type `npm.cmd` and `whity.cmd`
     instead of `npm` and `whity`.
   - On a Mac, if it says `EACCES`, put `sudo` in front of the first command. It asks for your Mac's
     password.
5. **Open the address it prints** and sign in with your email. The password is in the file `.env` in
   the new `whity` folder, after `INITIAL_SYSTEM_ADMIN_PASSWORD=`. To see it on a server or a Mac:

   ```bash
   grep INITIAL_SYSTEM_ADMIN_PASSWORD whity/.env
   ```

   On Windows:

   ```powershell
   Select-String INITIAL_SYSTEM_ADMIN_PASSWORD whity\.env
   ```

   Copy everything after the `=`. Finish the short setup below first, then change it: open the menu
   at the bottom left (it says "system"), choose **My settings**, and fill in the new and the current
   password on the **Profile** page. Two-step sign-in is on the page after it, **Password and two-step**.

You can close the terminal now; Whity keeps running. On your own computer, stop it with
`docker compose stop` in the `whity` folder and start it again with `docker compose up -d`.

If something is missing, the installer says what to do and changes nothing. Fix it and run
`whity install` again; it carries on where it stopped.

### After you sign in

1. The first sign-in opens a short setup in seven steps: the site's name, who may sign up, single
   sign-on (signing in with an account people already have, such as Google), email, and where files
   are kept. You can keep every default and change it later in **Settings**.
2. **Email is off until you set it up.** Without it, invitations, password resets and notices aren't
   sent. In the setup or in Settings, enter the SMTP details: the address, name and password your
   email company gives for sending mail. See [Email setup](Email-SMTP-Setup.md).
3. **Make the first workspace.** In Settings, under Sign-up, turn on "People create their own
   workspaces" and choose "Save sign-up settings". **Reload the page**, or the next choice doesn't
   show. Then open the workspace switcher (it says "System", at the top of the menu) and choose
   "Create workspace". Give it your company's name; you become its owner. When it asks "How will you
   use Whity?", choose "Start blank".
   From then on sign-in asks which one to open: your workspace is for daily work, System is for
   running Whity itself.
   Turn the setting off again if other people shouldn't make workspaces.
4. **Back it up.** Nothing makes a daily backup for you. See
   [Backups of a `whity install`](Backups-and-Restore.md#backups-of-a-whity-install).

## How the install works

The rest of this page is for whoever looks after the server.

`whity` comes from the npm package `@whity/cli` and runs on Linux, macOS and Windows (PowerShell 5.1
and newer). It needs Node 20 or newer and Docker with Compose v2; a server also needs ports 80 and
443 free. If Node is there already, one line does step 4:

```bash
curl -fsSL https://whity.dev/install.sh | sh
```

The email you give becomes the first owner. The install shows one line per step:

```
Whity Core installer  ·  free and open source (AGPL-3.0)

✓ Checked this server   Ubuntu 24.04 · 4 CPUs · 8 GB · 61 GB free
✓ Docker found   27.3.1
? Web address for Whity › office.examplebakery.jo
? Your email (first owner) › amro@examplebakery.jo

✓ Downloaded Whity Core 0.2.42
✓ Started the database and the app
✓ Got a certificate for office.examplebakery.jo
✓ Made your owner account

Whity is ready.
  Open   https://office.examplebakery.jo
  Sign in as amro@examplebakery.jo with the INITIAL_SYSTEM_ADMIN_PASSWORD in /root/whity/.env, ...
  Update later with: whity update
```

Before it changes anything it checks Docker, the ports and that the domain resolves; if one is
missing it says what to do and "Nothing was changed". It installs the latest release into
`./whity` (name one with `whity install v0.2.42`; the oldest it supports is v0.2.21), writes the
files below with generated secrets, starts the database, runs migrations and seed, starts
everything and checks it. [Caddy](https://caddyserver.com) sits in front and gets the certificate
from Let's Encrypt; the step only shows ✓ once the address answers over HTTPS. If Let's Encrypt
can't reach the server yet, it says what to check (the A record, ports 80 and 443) and how to try
again, and finishes the rest.

The password stays in `.env`, as `INITIAL_SYSTEM_ADMIN_PASSWORD`, so it doesn't end up in your
terminal history. Change it after you sign in.

| Option | Default | |
|---|---|---|
| `--domain <name>` | asked | The web address. The installer puts Caddy in front and gets its certificate. |
| `--email <address>` | asked | The first owner's email (`--admin-email` also works). |
| `--port <port>` | `443` | The HTTPS port, when 443 is taken. Port 80 is still needed for the certificate. |
| `--dir <path>` | `./whity` | Install folder. Its name also names the Compose project. |
| `--verbose` | | Show each Docker command's own output. |
| `--url <url>` | `http://localhost:<web port>` | Instead of `--domain`: the address, behind a proxy you run yourself. |
| `--web-port <port>` | `3100` | Port for the web app. |
| `--api-port <port>` | `8100` | Port for the API. |
| `--bind <address>` | `127.0.0.1` | Address the ports are published on. |

Given `--domain` and `--email`, or run without a terminal, it asks nothing. Leaving the web address
empty installs for this computer only, at `http://localhost:3100`.

It is not `bin/whity-cli`. That is the PHP tool that runs on the server against the database
([CLI Reference](CLI_REFERENCE.md)). `whity` calls it inside the containers, so migrations and
seeding always use the code of the installed release.

### Your own proxy instead of Caddy

Outside development the API marks its session cookies `Secure`, and browsers keep those only over
HTTPS or on localhost. So `whity install` refuses a plain `http://` address other than localhost:
the login page would load, but nobody could stay signed in.

To run your own reverse proxy with a certificate in front of the web port, install with its address:

```bash
whity install --url https://app.example.com
```

Also set `TRUSTED_PROXY_HOPS` in `.env` so the API sees each client's real address
([Deployment Guide](DEPLOYMENT_GUIDE.md)). Then run `docker compose up -d` in the install folder.

## What is in the install folder

| File | |
|---|---|
| `.env` | Settings and secrets. Keep it private, and back it up: a database backup can't decrypt what `ENCRYPTION_KEY` protects without it. Every setting here reaches the app and the workers. |
| `docker-compose.yml` | The compose file of the installed release. `whity update` replaces it. |
| `docker-compose.override.yml` | Compose merges it in and `whity update` never touches it. With `--domain` the installer writes it with the Caddy service; after that it is yours. Use it for changes such as mounting a plugin. |
| `Caddyfile` | With `--domain`: the address Caddy serves and gets the certificate for. |
| `backups/` | One folder per update. |

Run the usual Compose commands in this folder: `docker compose ps`, `docker compose logs -f web`.
Uploaded files live in the `storage` volume and the database in `postgres_data`. **`docker compose
down -v` deletes both.**

The compose file ships with each release as the `whity-compose.yml` asset, from
`docker/production/docker-compose.yml`. Releases made before the asset existed use the copy inside
the package.

## Update

```bash
whity update
```

This moves to the latest release. Name a version with `whity update v0.2.22`. Use `--dir` if the
install isn't in `./whity`.

1. Reads the installed version. It refuses a downgrade, because migrations only go forward.
2. Checks that your settings satisfy the new compose file.
3. Pulls all three images at the new version. Whity keeps running, so a slow download costs no
   downtime and a failed one changes nothing.
4. Stops everything except the database. Downtime starts here.
5. Backs up the database and proves the backup: it restores it into a scratch database and compares
   row counts with the live one. With writers stopped, the backup holds every accepted change.
6. Runs migrations with the new image, through `bin/whity-cli`.
7. Starts the new version.
8. Checks that `/api/health`, `/web-build` and the render service report the new version, that no
   migrations are pending, and that no service is stopped or restarting.

If a step before migrations fails, Whity goes back to running the old version and nothing has
changed. The backup covers the database and the config. It doesn't copy uploaded files, which stay
in their volume across updates.

### If an update fails

From migrations onward, the update stops and prints the exact commands to go back. They are the
same in PowerShell, bash and zsh. **Run them one at a time**: `docker compose exec` reads its input,
so it would swallow the following lines if you pasted them all at once.

They have this shape, with your own paths and names filled in:

```bash
cd "<install folder>"
docker compose down
cp backups/<backup>/.env .env
cp backups/<backup>/docker-compose.yml docker-compose.yml
docker compose up -d --wait postgres
docker compose cp backups/<backup>/whity_core.dump postgres:/tmp/restore.dump
docker compose exec -T postgres dropdb -U whity --force whity_core
docker compose exec -T postgres createdb -U whity whity_core
docker compose exec -T postgres pg_restore -U whity -d whity_core --no-owner --exit-on-error /tmp/restore.dump
docker compose exec -T postgres rm /tmp/restore.dump
docker compose up -d --wait
rm .whity-update-in-progress.json
```

Running `whity update` again prints them again and changes nothing. If you fixed the cause and want
to carry on without restoring, add `--force`.

## Build a product

`whity new <name>` makes a product's repository and `whity dev` runs it on a real Whity on your
computer, reloading as you save. `whity check` builds the images it ships as and says what doesn't
fit a Whity release. `whity skin` makes, previews and checks its brand without starting Whity. The
guides are [Build your product on Whity](Build-Your-Product.md) and
[Brand your product](Brand-Your-Product.md).

## Language

The install speaks Arabic when the system language is Arabic (`LANG=ar_JO.UTF-8` and the like) and
the console can show it: Linux, macOS and Windows Terminal. Commands, addresses and versions stay
in Latin. Windows PowerShell 5.1's classic console garbles Arabic and doesn't lay it out right to
left, so there the tool stays in English with plain marks (`ok`, `x`) instead of ✓ and ✗ (WHIT-840).
The messages of the update, `new`, `dev` and `check` are English for now. All messages live in `packages/cli/src/messages.js`, the
Arabic in `messages-ar.js`.

## Troubleshooting

- **`denied` while pulling.** The images are public, so this usually means an old `ghcr.io` login in
  Docker. Run `docker logout ghcr.io`.
- **A port is in use.** Choose others with `--web-port` and `--api-port`.

## Planned

Later versions add commands under the same `whity` name, tracked as WHIT-841 and WHIT-842:

- `whity login`, then documents, agents, approvals and MCP setup. These go through the API, so
  permissions, tenant isolation and the audit log still apply.
- `whity plugin`: check a plugin's manifest against the SDK, and package it.
