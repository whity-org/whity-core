# @whity/cli

The `whity` command installs and updates a self-hosted [Whity](https://github.com/whity-org/whity-core)
on Docker. It works on Windows (PowerShell 5.1 and newer), Linux and macOS.

You need Node 20 or newer, and Docker with Compose v2.

```bash
npm install -g @whity/cli
whity install
```

That installs the latest release into `./whity`, starts it and prints how to sign in.

```bash
whity update
```

That backs up the database and proves the backup restores, moves all three images to the latest
release, runs migrations, restarts and checks the result. If a step fails, it stops and prints the
exact commands to go back.

To build your own product on Whity:

```bash
whity new Learnco
cd learnco
whity dev
```

That makes a repository with a plugin, a screen, a skin and tests, and runs it on a real Whity on
your computer, reloading as you save. See
[Build your product on Whity](https://github.com/whity-org/whity-core/blob/main/docs/wiki/Build-Your-Product.md).

Run `whity --help` for the options. The full guide is in
[English](https://github.com/whity-org/whity-core/blob/main/docs/wiki/Whity-CLI.md) and
[العربية](https://github.com/whity-org/whity-core/blob/main/docs/wiki/Whity-CLI-ar.md).

`whity install` speaks Arabic when the system language is Arabic and the console can show it: Linux,
macOS and Windows Terminal. The other commands' messages are English for now, and so is everything in
Windows PowerShell 5.1's classic console, which garbles Arabic.
