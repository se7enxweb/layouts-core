# Exponential Platform Layouts

This repository is the core/kernel of Exponential Platform Layouts. It is not to be installed
as a standalone package. Instead, read the [installation instructions](https://docs.netgen.io/projects/layouts/en/latest/getting_started/install_existing_project.html)
on how to install the complete Exponential Platform Layouts to your Symfony based app.

## Layouts made in Exponential

On a site which shares its database with Exponential, the layouts, blocks, collections and mappings made
in Exponential Layouts are read directly from its own tables (`explayouts_*`). Nothing is copied, so a change
made in Exponential is there on the next request which is not served from a cache.

The tables are selected with the `storage` option:

```yaml
netgen_layouts:
    storage: auto
```

* `auto` (default): `nglayouts_*` tables are used if they hold a layout. If they do not, or if they do not
  exist, `explayouts_*` tables are used if they hold a layout made for the site.
* `exponential`: always use `explayouts_*` tables.
* `platform`: always use `nglayouts_*` tables.

A change made in Exponential does not purge the HTTP cache in front of the platform by default. The pages whose layout is read
from `explayouts_*` tables are therefore kept in shared caches for at most a minute. The limit is in seconds, and
`null` turns it off:

```yaml
netgen_layouts:
    http_cache:
        exponential_max_age: 60
```

Exponential can purge these pages at once with its extension `exp_proxy_purge` (`[PlatformSettings] LayoutTags` in
`exp_proxy_purge.ini`). The limit can then be raised or turned off. Exponential purges the same tags as a change made
here (`ngl-layout-<uuid>` and `ngl-origin-layout-<uuid>`), and `ngl-rules` when its mappings change: every page whose
layout is selected with the mappings made in Exponential has this tag, also if no layout was found for it.

These layouts are read-only here for now. Every attempt to change one ends with
`Netgen\Layouts\Exception\Persistence\ReadOnlyStorageException`; edit them in Exponential. Blocks, query types
and layout types which the application does not define do not break the page: such a block renders nothing, such
a query finds nothing, and such a layout is shown with the `layout_2` layout type.

## For developers

If you intend to develop Exponential Platform Layouts, fix a bug, send a pull request and so
on, please read the following sections on how to run various test suites.

Running tests requires that you have complete vendors installed, so run
`composer install` before running the tests.

### Unit tests

Run the unit tests by calling `composer test` from the repo root:

```bash
$ composer test
```

This will use an in memory SQLite database.

You can also run unit tests on a real database. Create an empty MySQL database
and run the tests with:

```bash
$ DATABASE=mysql://root@localhost/nglayouts composer test
```

where `mysql://root@localhost/nglayouts` is a DSN to your MySQL database.

You can also use PostgreSQL:

```bash
$ DATABASE=pgsql://user:pass@localhost/nglayouts composer test
```

### Layout editing app REST API tests

Run the REST API tests for layout editing app by calling `composer test-api`
from the repo root:

```bash
$ composer test-api
```

Just as with unit tests, this will use a temporary SQLite database.

You can also use the `DATABASE` environment variable to run the tests
with a MySQL or PostgreSQL database:

```bash
$ DATABASE=mysql://root@localhost/nglayouts composer test-api
```

### Behat tests

Some parts of the administration interface are covered with Behat tests. These
tests use Chrome WebDriver to run. Before running tests, you need to install
the Chrome WebDriver and run it, together with the Symfony CLI used for testing.
There is a convenient shell script `tests/prepare_behat.sh`, which will download
the latest Chrome WebDriver and Symfony CLI and start the test web server.

To run the tests, just execute the following:

```bash
$ composer behat
```

This will run the tests with the Chrome UI visible.

To run the tests without the Chrome UI and save some seconds, you can use:

```bash
$ composer behat-headless
```

### Static analysis

All code is statically analysed with PHPStan. Make sure that it gives the OK for
the entire codebase after your changes. Run the following commands to run PHPStan
for the library/bundle code and for tests code, respectively:

```bash
$ composer phpstan
```

```bash
$ composer phpstan-tests
```

### Coding standards

This repo uses PHP CS Fixer and rules defined in `.php-cs-fixer.php` file to enforce coding
standards. Please check the code for any CS violations before submitting patches:

```bash
$ php-cs-fixer fix
```
