# Product file

`product.json` holds what a product built on Whity decides for its
installation: its name, theme, home page and which menu items it leaves out.
It lives in the product's repository, so the brand is set by the code that
ships, not by clicking through Settings on every server.

```json
{
  "$schema": "https://whity.dev/schema/product/v1.json",
  "name": "Learnco",
  "home": "/admin/x/learnco-courses",
  "hide": ["boards", "inventory", "sales"],
  "theme": "learnco.brand",
  "settings": { "timezone": "Europe/Amsterdam" }
}
```

| Field | What it sets | Same as the setting |
|---|---|---|
| `name` | The product's name, in the menu, page titles, sign-in and emails | `site_name` |
| `home` | The page people land on after signing in ([Home page](Home-Page-And-Back-Link.md)) | `navigation.home_path` |
| `hide` | Menu ids to leave out ([Hiding pages](Hiding-Pages.md)) | `navigation.hidden_ids` |
| `theme` | The id of a theme the product's plugin ships | `branding_theme` |
| `skin` | The id of a skin the product's plugin ships: colours, fonts, logos, menu, sign-in and words in one ([Brand your product](Brand-Your-Product.md)). Use it instead of `theme` | `branding_skin` |
| `settings` | Any other instance setting, by its key | its own key |
| `plan` | What a workspace has when neither its plan nor an operator says, by plan feature or limit: `{ "brand.replace_product": false }` keeps your logo and name in every workspace that hasn't paid to replace them | Plans and prices |

`plugin` and `whity` in the same file are for the `whity` command, and the
server ignores them. Uploaded logos can't be set here; a skin brings its own.

## Where it goes

Put it at `/app/product.json` in the app image, and give the queue worker and
the scheduler the same file (they use the same image). To keep it somewhere
else, set `WHITY_PRODUCT_FILE` to its path on all of them.

## They are defaults

For each setting the first of these that has a value wins:

1. what a workspace saved, for settings a workspace can change;
2. what an administrator saved for the installation;
3. the environment variable, where the setting has one (`WHITY_HOME_PATH`);
4. the product file;
5. Whity's own default.

So nothing is written to the database. Starting again changes nothing, a new
version of the product moves its defaults, and a change an administrator made
is never overwritten. Clearing a saved setting brings the product's value back.
`WHITY_HIDDEN_NAV_IDS` is the exception: it adds to the list instead of
replacing it.

A value the setting would refuse is left out, with a line starting `[product]`
in the app's log, and the rest of the file still applies. The file is read when
the app starts; in development it is read again when it changes.
