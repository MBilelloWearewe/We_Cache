# `plugin/vendor-prefixed` — the minifier, without Composer at runtime

A WordPress site has no Composer. The plugin minifies CSS and JS (G7.1) with
[`matthiasmullie/minify`](https://github.com/matthiasmullie/minify) and its only
dependency, [`matthiasmullie/path-converter`](https://github.com/matthiasmullie/path-converter),
so both are **shipped here**, namespaced under `WeCache\Vendor\`:

| Upstream | Where it lives here |
|---|---|
| `MatthiasMullie\Minify\CSS` | `WeCache\Vendor\MatthiasMullie\Minify\CSS` |
| `MatthiasMullie\Minify\JS` | `WeCache\Vendor\MatthiasMullie\Minify\JS` |
| `MatthiasMullie\PathConverter\Converter` | `WeCache\Vendor\MatthiasMullie\PathConverter\Converter` |

The prefix is not cosmetic: another plugin can load the original
`MatthiasMullie\Minify\CSS` at the same time, and two declarations of the same
class in one request are a fatal error.

## Regenerating it

```bash
composer install                                        # the sources come from vendor/
php scripts/build-vendor-prefixed.php                    # write the tree
php scripts/build-vendor-prefixed.php --check             # verify it is in sync
```

`--check` is what the test suite runs
(`tests/unit/Optimizer/Minify/PrefixedVendorTest.php`): it exits 1 when the
committed tree differs from what the script would generate, so this copy cannot
drift from `vendor/` without a red test. The script only writes inside this
directory.

After upgrading either package, run the script and commit the result together
with `manifest.json`.

## Rules this copy follows

- **The code is upstream.** The build script only prepends the namespace
  (`MatthiasMullie\` → `WeCache\Vendor\MatthiasMullie\`, in namespace
  declarations, `use` statements, docblocks and the one string literal in
  `JS::__construct`). Nothing is reformatted, patched or trimmed. If a fix is
  needed, it goes upstream or into `WeCache\Optimizer\Minify\MatthiasmullieMinifier`.
- **The sources ship as `.inc`.** The project lints `*.php` with WordPress-Extra
  and analyses it with PHPStan level 6. Pushing third-party code through those
  rules would mean rewriting it — which is exactly what this copy must not do.
  With `.inc`, `composer lint` and `composer stan` keep applying to the
  project's own code, and the vendored code is exercised by its own tests
  instead (minification, isolation, manifest hashes). `autoload.php` is the only
  `.php` file here and it is analysed normally.
- **Only what runs is copied.** `bin/`, the packages' own `composer.json` and
  their tests stay out. `data/js/*.txt` is in: `JS::execute()` reads those files
  at runtime.
- **Licences travel with the code.** Both packages are MIT; the full texts are in
  `licenses/`, and `manifest.json` records the version, the licence and the
  copyright line of each one.
- **Nothing here reads the network, WordPress or the database.** The classes are
  pure PHP; the only I/O is `JS` reading its own data files next to itself.

## Files

| Path | What |
|---|---|
| `autoload.php` | The only entry point: a 30-line autoloader for the two prefixed namespaces. `WeCache\Optimizer\Minify\MatthiasmullieMinifier` requires it on first use. |
| `matthiasmullie/minify/src/*.inc` | CSS, JS, the shared `Minify` base class and the exception classes. |
| `matthiasmullie/minify/data/js/*.txt` | The keyword and operator tables `JS` tokenises with. |
| `matthiasmullie/path-converter/src/*.inc` | `Converter`, used by `CSS` to reconcile relative `url()`s. |
| `manifest.json` | Versions, licences, the sha256 of every file. `--check` and the tests read it. |
| `licenses/*-LICENSE` | The upstream MIT licences, verbatim. |

This README is not generated; `build-vendor-prefixed.php` leaves it alone and
never deletes it.
