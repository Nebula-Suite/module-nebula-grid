# nebula/module-grid
![Nebula Admin](https://img.shields.io/badge/Nebula-Admin-0E6B68) ![Free](https://img.shields.io/badge/Edition-Free-1C6B45) ![Included in Pro](https://img.shields.io/badge/Also%20in-Pro-B4560F)

> Read-only mirror of [admin/src/module-nebula-grid](https://github.com/Nebula-Suite/admin/tree/main/src/module-nebula-grid). Open issues and pull requests there.

Nebula_Grid. Part of the Nebula admin theme for Magento Open Source and MageOS.

```sh
composer require nebula/module-grid:^1.0
php bin/magento setup:upgrade
```

Version 1.0.0 is the initial Nebula release. The licence is not decided yet (see [LICENSE.md](LICENSE.md)). Original author and third-party notices are retained.

All shared grids alternate the background of odd data rows, including their
mobile card representation. The selected skin supplies the stripe colour in
light and dark modes; hover keeps the skin's hover colour.

Declare a boolean column using the shared renderer:

```json
"is_required": {
  "label": "Required",
  "type": "boolean",
  "filter": "select",
  "filterOptionsSource": "magento.config.yesno"
}
```

`"renderer": "snippet.boolean_badge"` uses the same renderer. Both display
translated Yes/No labels, a check or minus icon, and skin colours. No is a
neutral state. Numeric identifiers and multi-state values remain their own
column types; filtering and export continue using the underlying values.

Snippets declaring a registered column type can delegate to that renderer
without a PHTML template. An explicit snippet template takes precedence.
