# {{name}}

A product built on [Whity](https://github.com/whity-org/whity-core).

```bash
whity dev          # run it on a real Whity, with live reload
whity dev --stop   # stop it; the data stays
whity dev --reset  # start again with an empty database
whity check        # build the images it ships as, and check it loads
```

| Where | What |
|---|---|
| `product.json` | The name, home page, hidden menu items, theme and settings |
| `plugin/{{plugin}}Plugin.php` | Routes, permissions and menu entries |
| `plugin/Api/` | What the routes do |
| `plugin/Migrations/` | Tables. Run `whity dev` again after adding one |
| `plugin/web/` | The screens, in React |
| `plugin/themes/brand.json` | Colours, font, shape |
| `sample-data.json` | Example records `whity dev` adds to an empty list |
| `.github/workflows/` | Tests, the app and web images, and pull requests for new Whity releases |
| `tests/` | `composer install && composer test` |

The guide is [Build your product on Whity](https://github.com/whity-org/whity-core/blob/main/docs/wiki/Build-Your-Product.md).
