# Contributing

Thanks for taking the time to contribute!

## Development setup

```sh
git clone https://github.com/thanhan92f1/wp-autoload-audit.git
cd wp-autoload-audit
composer install
```

## Checks

All of these run in CI on PHP 8.2, 8.3 and 8.4 and must pass before a pull request is merged:

```sh
composer lint      # PHP_CodeSniffer (PSR-12)
composer analyse   # PHPStan
composer test      # PHPUnit unit tests
```

The integration job installs a real WordPress site with MySQL and runs the
commands end to end (see `tests/integration/run.sh`). You can run it locally
against a throwaway site:

```sh
WP_PATH=/path/to/throwaway/site tests/integration/run.sh
```

Never point it at a site you care about: it changes autoload flags.

## Pull requests

1. Keep changes focused; one topic per pull request.
2. Add or update tests for behaviour changes.
3. Add a line to the `Unreleased` section of `CHANGELOG.md`.
4. Pure logic (no WordPress calls) belongs in small classes under `src/` with
   unit tests; WordPress and database access stays in `OptionStore` and `Command`.
