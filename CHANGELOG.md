# Changelog


## [2.3.0] - 2026-12-01

### Security
- Subqueries in `where()`, `whereIn()`, `andIn()` and `columns()` only run `Closure` values. Strings, arrays and invokable objects are no longer executed as callbacks (wrap other callables with `Closure::fromCallable()`)
- `orderBy()` sort directions, `groupBy()` columns, and `update()`/`delete()` table and column names are validated before they reach SQL; invalid values throw `InvalidArgumentException`
- Exception details are escaped and shown in the browser only when `WP_DEBUG` is enabled (honouring `WP_DEBUG_DISPLAY`), logged with `WP_DEBUG_LOG`, and traces no longer include call arguments. CLI behavior is unchanged

### Changed
- `groupBy()` accepts a single column name or an array of column names. A comma-separated string such as `'country, city'` now throws `InvalidArgumentException`; use `groupBy(['country', 'city'])` or `raw()` for trusted expressions
- `orderBy()` accepts only `ASC` or `DESC` (case-insensitive, surrounding spaces ignored) or an empty direction; any other value now throws `InvalidArgumentException`
- `wpdb` driver: `NULL` is written as SQL `NULL`. Previously an inserted `NULL` was stored as `''` (or `0` in numeric columns), and `NULL` in `update()` values or `WHERE` conditions produced a query that failed
- `wpdb` driver: booleans are bound as strings (`false` => `''`, `true` => `'1'`), the same as 2.2.3 inserts. Booleans in `update()` values and `WHERE` conditions, which previously produced a query that failed, now run: text columns compare as strings, so `where('note', '=', false)` matches only empty strings, and numeric columns compare as `0`/`1`

### Fixed
- `pdo` driver: `false` written to numeric and `BIT` columns is stored as `0` under MySQL strict mode instead of being rejected. Text columns still store `''`, and `WHERE` comparisons with booleans are unchanged. Column types are cached per connection; schema changes made with raw SQL outside the library are picked up after the next library `create`, `alter`, `drop` or `truncate`
- Condition values that matched a PHP function name (for example `'date'` or `'current'`) were run as subquery callbacks instead of being bound; they are now bound as plain values
- `wpdb` driver: `NULL` and boolean values no longer leave an unreplaced `?` placeholder in the SQL, which broke the query or shifted the following values to the wrong placeholders
- `andIn()` with a closure subquery
- Identifiers containing hex-like segments, such as `thumb_10x10`, are no longer rejected

### Internal
- Added `PdoBooleanBinder` for PDO `INSERT`/`UPDATE` values, `Utilities::bind_placeholder()` and `IdentifierValidator::validateSortDirection()`
- Dev dependency `wp-coding-standards/wpcs` `^2.3` → `^3.4.1`; `dealerdirect/phpcodesniffer-composer-installer` disallowed in `allow-plugins`
- Added security, exception-disclosure, wpdb NULL/boolean and PDO boolean regression tests

## [2.2.3] - 2026-08-16

### Added
- `SUM()` aggregate function for SELECT queries, with optional alias and `GROUP BY` support
- `DB::hasTable(<tableName>)` method for checking whether a table exists

### Internal
- Added `sum()` to `SelectInterface` and `hasTable()` to `TableInterface`
- `hasTable()` resolves against `information_schema.TABLES` with the database and table name bound as parameters, scoped by `TABLE_SCHEMA` and matched exactly, so prefixes containing `_` cannot produce false positives
- `hasTable()` supports both the `pdo` and `wpdb` drivers
- Added feature tests for `SUM` with and without `GROUP BY`, and for `hasTable()` against existing, missing, dropped, truncated, and invalid-wildcard table names

## [2.2.1] - 2026-03-04

### Added
- `DB::truncate(<tableName>)` method for clearing all data from a table

### Fixed
- `wpdb` driver failing on DELETE without WHERE clause
- Exception handler printing HTML in CLI/terminal environments

### Internal
- Consolidated `Statement\Drop` into `Statement\Table` class for better extensibility
- Added `TableInterface` for consistent table operation API
- Renamed `QueryFactory::dropQuery()` to `tableQuery()`
- Added feature tests for truncate, drop, dropIfExists, delete-all, and update-all
- Added wpdb driver test coverage for delete and update operations

## [2.2.0] - 2026-02-18

### Added
- `AVG()`, `MIN()`, `MAX()` aggregate functions for SELECT queries
- SQL operator validation via `IdentifierValidator::validateOperator()`
- INSERT...SELECT support with aggregate functions

### Changed
- All WHERE methods now validate operators against a strict whitelist

### Internal
- Extracted WHERE clause logic into dedicated `WhereClause` trait
- Extracted JOIN clause logic into dedicated `JoinClause` trait
- Renamed `src/Expression/` to `src/Clause/`
- Added `WhereClauseInterface` for consistent WHERE API across statements
- Added `addAggregate()` shared helper for aggregate function building
- Comprehensive test coverage for aggregates and operator validation
