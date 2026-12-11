# soflyy/wpai-phpspreadsheet

The PhpSpreadsheet that WP All Import, WP All Import Pro and WP All Export Pro
bundle: [PHPOffice/PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet)
1.30.9, the last 1.x release, with the fixes we backport to it kept as commits
on top of the upstream import, so the delta from upstream reads in `git log`.

## Why this exists

The plugins support PHP 7.4, and only PhpSpreadsheet 1.x runs there. Upstream
stopped maintaining 1.x with 1.30.9: its security work since then (3.10.10 and
5.12.0) was never backported, and it will not be. Until the plugins' PHP floor
lets them move to a maintained release, the 1.x they ship is ours to patch.

Before this package, each plugin carried the same fixes as
`patches/phpspreadsheet/*.patch` and applied them to its Strauss-prefixed copy
after every install. That kept three copies of each fix in step by hand, and
`composer.lock` named an upstream release the plugins did not actually ship.
Here the fixes are commits, and the plugins require this package by name.

The namespace stays upstream's `PhpOffice\PhpSpreadsheet`. Every plugin
prefixes this package with Strauss, so its classes never load under that name
in a WordPress site, and keeping it means a backport reads as upstream's diff.

The package does not declare `replace: phpoffice/phpspreadsheet`, so nothing
that requires upstream by name is silently satisfied by this tree, and
advisory scanners do not report upstream's 1.x advisories against fixes that
are already here.

## Versions

Tags are `<upstream version>-p<N>`: today `1.30.9-p1`. The upstream part is
the release imported in the first commit. N starts at 1 and goes up by one each
time the set of backports changes. Composer reads `1.30.9-p1` as a stable
version newer than `1.30.9`, so the plugins require `^1.30.9-p1`.

## What differs from upstream

Every commit after the import is one change, named for what it fixes and
citing the upstream commit or release it comes from. `git log --reverse` from
the import lists them. In summary:

| file | change |
|---|---|
| `Shared/StringHelper.php`, `Reader/Xls.php` | BIFF8 string lengths count UTF-16 code units (emoji), and the Xls reader stops on a shared string that runs past its record. Upstream fixed the cell-text half in 2.0.0 (#3696). |
| `Reader/Html.php` | rowspan/colspan clamped to the sheet and tracked as ranges, from upstream 3.10.10. |
| `Reader/Xml.php` | `<Column ss:Span>` and `ss:Index` bounded, from upstream 3.10.10. |
| `Reader/Xls.php` | shared string table and BIFF8 constant arrays stop at the end of their record, from upstream 3.10.10. |
| `Shared/File.php`, `Worksheet/Drawing.php` | paths with a protocol such as `ftp://` are not opened, from upstream 3.10.10. |
| `Reader/BaseReader.php`, `Reader/Csv.php` | encoding detection checks the file first, from upstream 3.10.10. |

## Porting an upstream advisory

1. Find the fix in the oldest maintained upstream branch that has it, and
   port it to this tree without native types or PHP 8 syntax: it must run on
   PHP 7.4.
2. New `use` lines are fine: the plugins prefix this tree with Strauss, which
   rewrites them with the rest. (The old patch files could not add them,
   because they were applied after prefixing.)
3. Bring upstream's regression test for it under `tests/` where one exists.
4. Commit it alone, with a message saying what it fixes and which upstream
   commit and release it comes from.
5. Run the suite on the droplet at PHP 7.4 and 8.4, then tag the next `-pN`.
6. In each plugin: `composer update soflyy/wpai-phpspreadsheet`, the
   prefixed-package verify gate, the plugin's droplet CI, and a
   `security improvement:` changelog fragment naming the new version.

## Tests

Upstream's PHPUnit suite comes with the import.

```
composer install
vendor/bin/phpunit
```

## Releasing

Tag from `master`, annotated. Never edit a plugin's `vendor/` or
`vendor-prefixed/` copy of this package; change it here and release.
