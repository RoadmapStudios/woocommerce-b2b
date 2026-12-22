# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

WooCommerce B2B (Composer package `commercebird/woocommerce-b2b`): a WordPress/WooCommerce plugin that adds customer groups, group pricing, quotations, invoice and purchase-order gateways, and other wholesale features. It runs in one of two modes:

- **plugin mode**: installed as the standalone plugin `woocommerce-b2b/woocommerce-b2b.php`.
- **package mode**: bundled through Composer inside a host plugin, which calls `WCB2B_Package::boot( __FILE__ )`. See README.md for the host-side contract.

## Commands

```sh
composer install                         # dev deps: PHPUnit 9.6 + Brain Monkey
composer test                            # = vendor/bin/phpunit (unit suite in tests/Unit)
vendor/bin/phpunit tests/Unit/PackageBootTest.php
vendor/bin/phpunit --filter test_boot_defines_package_constants
```

There is no build step, linter or JS toolchain. `assets/` holds only minified `.min.js`/`.min.css`, with no sources in the repo. The tests are pure unit tests, and no WordPress install is needed: `tests/bootstrap.php` defines `ABSPATH` and loads the Composer autoloader.

## Boot architecture

`includes/class-wcb2b-package.php` (`WCB2B_Package`) is the only entry point, and the only class Composer autoloads. Everything else is loaded with `include_once` relative to `WCB2B_ABSPATH`.

1. `woocommerce-b2b.php` calls `boot_standalone()`. A host calls `boot()`. Both reach `start()`, which defines `WCB2B_MODE`, `WCB2B_PLUGIN_FILE`, `WCB2B_PACKAGE_DIR` and `WCB2B_PLUGIN_URI` (always with a trailing slash; filter `wcb2b_package_url`), then includes `includes/classes/class-wcb2b.php` and sets `$GLOBALS['wcb2b'] = WCB2B()`.
2. Boot guards: the active standalone plugin always wins over a bundled copy. A second boot, or a boot after `WooCommerceB2B` is already declared, is refused with an admin notice. Booting during or after `plugins_loaded` calls `_doing_it_wrong`, except in the activation sandbox (`WP_SANDBOX_SCRAPING`).
3. In package mode, `WCB2B_PLUGIN_FILE` is the **host's** main file, so HPOS/blocks compatibility declarations and `plugin_basename()` point at the host. Plugin mode uses its own directory even when a host autoloaded the loader class from `vendor/`.
4. `WooCommerceB2B` (`class-wcb2b.php`, singleton via `WCB2B()`) returns early with a notice if WooCommerce is inactive. It deactivates itself only in plugin mode and never deactivates a host. Use `WCB2B()->is_package()` for mode branches. In package mode the core skips activation/deactivation hooks and plugin-row links, and loads the text domain with `load_textdomain()`, not `load_plugin_textdomain()`.
5. Request-scoped loading: common classes always; `class-wcb2b-admin.php` on `is_admin()`; `class-wcb2b-frontend.php` on frontend/AJAX; `class-wcb2b-rest_api.php` on REST requests. `class-wcb2b-hooks.php` (most cross-cutting WooCommerce hooks: gateways, order statuses, emails, quotations, tax) and `class-wcb2b-compatibility.php` load on `plugins_loaded`. `includes/wcb2b-pluggable-functions.php` loads on `after_setup_theme`. Each of its functions is wrapped in `if ( ! function_exists() )`, so themes and plugins can override it.
6. Checkout-block payment integrations (`src/Blocks/Payments/Integrations/`, JS in `assets/client/blocks/`) register on `woocommerce_blocks_loaded`.

Data model: customer groups are the `wcb2b_group` post type (`class-wcb2b-post_types.php`), with settings in `wcb2b_group_*` post meta. Users point to a group through the `wcb2b_group` user meta. Settings live under WooCommerce → Settings → B2B (`includes/classes/settings/`).

DB migrations: `WCB2B_Install::$db_updates` maps a version to callbacks in `includes/wcb2b-update-functions.php`. They run through the WC action queue after an admin confirms the update notice.

Uninstall: `includes/wcb2b-uninstall.php` (`wcb2b_uninstall()`) is shared by the standalone `uninstall.php` and by hosts through `WCB2B_Package::uninstall()`. Both skip the wipe when `WCB2B_MODE` is defined, because then another copy still runs B2B. When you add a new option or meta key, add it to `wcb2b_uninstall()` too.

Templates are rendered with `wc_get_template( $name, $args, WCB2B_OVERRIDES, WCB2B_ABSPATH . 'templates/' )`, so themes can override them in a `woocommerce-b2b/` folder.

## Constraints

- PHP ≥ 7.4 in shipped code: no `match`, `str_contains`, `?->`, typed properties or constructor promotion. Tests may use 7.4 syntax.
- Code style: WordPress spacing `( $x )`, `array()` not `[]`, a docblock on every method, and `defined( 'ABSPATH' ) || exit;` at the top of every PHP file.
- Build asset URLs as `WCB2B_PLUGIN_URI . 'assets/...'`, with no leading slash and never `plugins_url( ..., WCB2B_PLUGIN_FILE )`, which breaks in package mode.
- Don't rename options, meta keys, hook names, the `woocommerce-b2b` text domain, `WCB2B_OVERRIDES`, the block checkout field IDs (`woocommerce-b2b/vat-number`, `woocommerce-b2b/invoice-email`), or the public API (`WCB2B()`, `$GLOBALS['wcb2b']`, the `WooCommerceB2B`/`WCB2B_*` class names, the `WCB2B_*` constants). Sites move data between the standalone plugin and hosts unchanged.
- The standalone plugin must work with no `vendor/` folder.
- The version string appears in the plugin header (`woocommerce-b2b.php`), in `WooCommerceB2B::$version`, and in the `@version` docblocks of changed files.
- `.gitattributes` export-ignores `tests/`, `docs/` and `phpunit.xml.dist` from dist archives.

## Tests

- Extend `WCB2B_TestCase` (`tests/Unit/`). It sets up Brain Monkey and stubs the WP functions the boot path touches: `get_option()` reads `$this->options`. Helpers: `activate_woocommerce()`, `set_active_plugins()`, `stub_plugins_url()`, `define_plugins_dir()`, `package_dir()`.
- Boot defines constants and static state, so test classes that boot use `@runTestsInSeparateProcesses` and `@preserveGlobalState disabled`.
- `tests/stubs/` fakes WooCommerce's `OrderUtil` and `FeaturesUtil` classes, plus a `FakeWpdb` that records queries.
- `tests/fixtures/wcb2b-host/` is a throwaway host plugin for manual smoke tests of package mode. It is not part of the PHPUnit suite.
- `docs/superpowers/plans/` holds implementation plans. `2026-10-15-composer-package.md` records the rationale for package mode, for example why the Envato update checker was removed and replaced with an `Update URI` header.
