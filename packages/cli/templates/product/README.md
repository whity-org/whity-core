# {{name}}

A product built on [Whity](https://github.com/whity-org/whity-core).

```bash
whity dev          # run it on a real Whity, with live reload
whity dev --stop   # stop it; the data stays
whity dev --reset  # start again with an empty database
{{#skins}}whity skin preview # the brand in the browser: light, dark, Arabic and phone
{{/skins}}whity check        # build the images it ships as, and check it loads
```

| Where | What |
|---|---|
| `product.json` | The name, home page, hidden menu items, {{#skins}}skin{{/skins}}{{^skins}}theme{{/skins}} and settings |
| `plugin/{{plugin}}Plugin.php` | Routes, permissions and menu entries |
| `plugin/Api/` | What the routes do |
| `plugin/Migrations/` | Tables. Run `whity dev` again after adding one |
| `plugin/web/` | The screens, in React |
{{#skins}}| `plugin/skin/` | The brand: colours, fonts, logo, shapes, menu, sign-in, words |{{/skins}}{{^skins}}| `plugin/themes/brand.json` | Colours, font, shape |{{/skins}}
| `sample-data.json` | Example records `whity dev` adds to an empty list |
| `.github/workflows/` | Tests, the app and web images, and pull requests for new Whity releases |
| `tests/` | `composer install && composer test` |

The guide is [Build your product on Whity](https://github.com/whity-org/whity-core/blob/main/docs/wiki/Build-Your-Product.md).
