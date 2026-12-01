# AGENTS.md

Guidance for contributors and AI coding agents working on `codesvault/howdy-qb`, a MySQL query builder for WordPress with two drivers: `pdo` (default) and `wpdb`.

## Architecture

```
src/
  DB.php                  Static facade: select(), insert(), update(), delete(), create(), alter(), drop(), dropIfExists(), truncate(), hasTable()
  QueryFactory.php        Driver selection ('pdo' | 'wpdb') and manual connection config (setConnection())
  Connect.php             Shared PDO connection (DSN mysql:host=...;dbname=...)
  SqlGenerator.php        Assembles the final SQL string from each statement's $sql parts
  Utilities.php           Placeholders (get_placeholder(), bind_placeholder()), exception output, config lookup
  PdoBooleanBinder.php    PDO execution of INSERT/UPDATE write values; binds false by target column type
  Statement/              Select, Insert, Update, Delete, Create, Alter, Table (drop/truncate/hasTable)
  Clause/                 WhereClause, SqlCore (columns, from, orderBy, groupBy, aggregates, raw), JoinClause traits; SubQuery
  Validation/             IdentifierValidator: identifiers, operators, sort directions
  Api/                    Public interfaces implemented by the statements
tests/
  Unit/                   Validation, security regression, exception disclosure, driver wiring
  Feature/                Statement behaviour against a real MySQL database; real-wpdb placeholder tests
```

Flow: `DB::<statement>()` builds a statement object; clause methods append SQL fragments to `$this->sql` and bound values to `$this->params`; `get()` / `execute()` assemble the SQL with `SqlGenerator` and run it through the driver. `getSql()` returns `['query' => ..., 'params' => ...]` without executing.

### Placeholders and parameters

- Every bound value goes through `Utilities::bind_placeholder()`, which returns the placeholder and appends the value to `$params`.
- PDO uses `?` for every value. wpdb uses `%s` (strings, arrays, booleans), `%d` (integers), `%f` (floats) and the SQL literal `NULL` for `null`. A wpdb `NULL` is the only value not added to `$params`, which keeps placeholders and parameters aligned.
- Parameter order is the SQL order. In `Update`, the SET values are bound in the constructor, so they always come before WHERE values. In `Insert`, values are bound row by row in the order of the first row's columns.

### Driver differences

| | `pdo` | `wpdb` |
|---|---|---|
| Execution | `PDOStatement::execute($params)`; INSERT/UPDATE via `PdoBooleanBinder::execute()` | `$wpdb->prepare()` + `query()` / `get_results()`; no `prepare()` when there are no parameters |
| SQL mode | Server default (usually strict) | WordPress removes strict modes |
| `false` write | Integer `0` for numeric/BIT columns, `''` otherwise | `''` via `%s` |
| `false` condition | `''` (legacy string binding) | `''` via `%s` |
| `null` | Bound parameter | `NULL` literal |
| Errors | `PDOException` → `Utilities::throughException()` | `$wpdb->last_error` |

## Security invariants

Do not weaken these. Each is covered by `tests/Unit/SecurityRegressionTest.php` or `tests/Unit/ExceptionDisclosureTest.php`.

1. Only `\Closure` instances run as subqueries (`where()`, `whereIn()`, `andIn()`, `columns()`). Never call `is_callable()` values, strings, arrays or invokable objects.
2. Every identifier (table, column, alias) passes through `IdentifierValidator` before it reaches SQL, and is backtick-quoted by it.
3. Operators come from `IdentifierValidator::validateOperator()`'s whitelist.
4. `orderBy()` directions go through `validateSortDirection()`; `groupBy()` columns through `validateColumnName()`.
5. `raw()` is the only trusted-SQL entry point. Never route user input into it, and never add new raw-SQL paths without an explicit trusted-input contract.
6. Values are always bound, never interpolated.
7. `Utilities::throughException()` escapes output, prints only with `WP_DEBUG` (honouring `WP_DEBUG_DISPLAY`), logs only with `WP_DEBUG_LOG`, prints nothing in CLI, and never includes trace arguments (they can hold credentials).
8. `PdoBooleanBinder` metadata queries bind the table name and are scoped with `TABLE_SCHEMA = DATABASE()`.

Known exception: `Create` and `Alter` write column names, types and defaults into SQL as given; treat them as developer-only APIs.

## Compatibility invariants

- PHP `>=7.4` (`composer.json`). Do not use syntax or functions newer than PHP 7.4. `phpcs.xml` runs PHPCompatibility from PHP 7.1, so it also flags functions added after 7.1 (for example `spl_object_id()`; `PdoBooleanBinder` uses `spl_object_hash()` for that reason).
- Behaviour must stay compatible with the latest release for existing users. 2.2.3 is the baseline for boolean and NULL handling:
  - PDO: `false` in a condition binds as `''`; `false` written to a text column stores `''`; only numeric/BIT write targets get `0`.
  - wpdb: booleans bind with `%s` (`false` => `''`, `true` => `'1'`). Never switch to `%d`: text columns would store `'0'` and text conditions would compare numerically and match non-numeric rows.
  - wpdb `null` stays the SQL `NULL` literal with no parameter.
- `PdoBooleanBinder` cache:
  - Lookups run only when a write value is exactly `false`, at most once per statement.
  - Successful lookups (including empty ones, e.g. temporary tables) are cached per connection (`spl_object_hash`) and table; failed lookups are not cached and fall back to the legacy binding.
  - `flush()` runs before PDO `Create`, `Alter` and `Table` (drop/truncate) execution; `forget($table)` runs before `Delete::drop()` / `dropIfExists()`. Any new library DDL path must clear the cache the same way.
  - Raw DDL outside the library is not detected until the next library DDL call.
- Do not change public method signatures or the generated SQL of existing calls without approval.

## Development and testing

```bash
composer install
composer test                                   # full Pest suite (./vendor/bin/pest)
./vendor/bin/pest tests/Feature/InsertTest.php  # one file
./vendor/bin/pest --filter="wpdb insert"        # by name
composer phpcs                                  # project ruleset (src/; tests excluded)
```

Environment the suite expects:

- `tests/bootstrap.php` loads `.env` with `vlucas/phpdotenv`, so a `.env` file must exist (it can contain only `TEST_INTEGRATION=false`).
- `tests/TestCase.php` connects to MySQL at host `mysql`, database `wp`, user `wp`, password `secret`, prefix `wp_` (a disposable container setup). Feature tests create and drop their own tables.
- Real-wpdb tests (`tests/Feature/NullBooleanPlaceholderTest.php`) need `TEST_INTEGRATION=true` and a disposable WordPress install loaded by `tests/bootstrap.php`; otherwise they are skipped and must be reported as skipped, not passed.
- `tests/Unit/ExceptionDisclosureTest.php` runs browser cases through `php-cgi` found next to the PHP binary or via the `HOWDYQB_PHP_CGI` environment variable; without it those cases are skipped.
- `tests/Feature/PdoBooleanBindingTest.php` requires MySQL strict mode.

Baseline failures seen when 2.3.0 was verified (MySQL 8.0/8.4, PHP 7.4/8.3/8.5), which are not regressions:

- `MultiDriverUnitTest > mock wpdb is properly configured` fails when a real `wpdb` is loaded (it expects the mock).
- PHP 7.4 only: `TableTest` drop tests (PDO error mode is silent before PHP 8) and two `IdentifierValidatorTest` cases (reflection without `setAccessible()`).

To tell a regression from a baseline failure, run the same suite on the base commit in the same environment and compare failing test names.

## Rules for AI agents

- Investigate before implementing: read the affected statement, clause and `Utilities` code and the related tests first.
- Keep changes scoped to the request. No unrelated refactoring, renames or directory changes.
- Preserve public APIs unless a change is explicitly approved.
- When shared query code changes, test both the `pdo` and `wpdb` paths, and check generated SQL and parameter order with `getSql()`.
- For compatibility-sensitive changes, compare behaviour (generated SQL, parameters, returned rows, stored values, warnings) against the latest release tag on a disposable database.
- Use only disposable databases and WordPress installs. Never use production or customer data.
- Never commit, push, tag or rewrite history without explicit authorization. Never use `git stash`.
- Add a short doc comment to every new PHP file, class, method and function.
- Report results honestly: say which tests ran, which were skipped, and which environments (e.g. MariaDB, MySQL 5.7) were not tested.
