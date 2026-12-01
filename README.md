# WP Query Builder

<p>
Relational Database Query builder for WordPress.
WP Query Builder uses <code>PDO</code> for database queries. It has <strong>zero dependencies</strong> with third-party query builders or any other composer library.
</p>

<br/>

[![Total Downloads](https://img.shields.io/packagist/dt/codesvault/howdy-qb.svg)](https://packagist.org/packages/codesvault/howdy-qb)
[![Latest Version](https://img.shields.io/packagist/v/codesvault/howdy-qb.svg)](https://packagist.org/packages/codesvault/howdy-qb)

[![PHP Version](https://img.shields.io/packagist/php-v/codesvault/howdy-qb.svg)](https://packagist.org/packages/codesvault/howdy-qb)
[![Composer](https://img.shields.io/badge/composer-2.0%2B-blue.svg)](https://getcomposer.org/)
[![License](https://img.shields.io/packagist/l/codesvault/howdy-qb.svg)](LICENSE)

<br/>

# Documentation
Documentation website [here](https://wpqb.abmsourav.com/).

<br/>

## Roadmap

We have an active roadmap with planned features and improvements. Check out the full discussion and share your feedback:

[View Roadmap Discussion](https://github.com/CodesVault/howdy_qb/discussions/48)

<br>

### Installation:

```
composer require codesvault/howdy-qb
```

<br/>

## Examples

### Create Table
``` php
DB::create('querybuilder')
	->column('ID')->bigInt()->unsigned()->autoIncrement()->primary()->required()
	->column('user_id')->bigInt()->unsigned()->required()
	->column('name')->string(255)->required()
	->column('email')->string(255)->nullable()
	->column('settings')->enum(['active', 'inactive'])
	->column('created_at')->timestamp('now', 'current')
	->foreignKey('user_id', 'users.ID', 'cascade')
	->index(['ID'])
	->execute();
```

<br/>

### Insert Statement
``` php
DB::insert('querybuilder', [
    [
        'user_id' => 1,
        'name' => 'Keramot UL Islam',
        'email' => 'keramotul.@gmail.com',
    ]
])
->execute();
```

<br/>

### Update Statement

``` php
DB::update('querybuilders', [
    'name' => 'Keramot UL',
    'email' => 'keramotul.islam@gmail.com'
])
->where('ID', '=', 10)
->andWhere('name', '=', 'Abm Sourav')
->execute();
```

<br>

### Select Statement

``` php
$result =
DB::select('qb.ID', 'qb.name', 'qb.email')
    ->from('querybuilders')
    ->alias('qb')
    ->get();

// *** where clouse
$result =
DB::select('posts.ID', 'posts.post_title')
    ->distinct()
    ->from('posts posts')
    ->where('posts.post_status', '=', 'publish')
    ->orderBy('post_title', 'DESC')
	// ->orderBy(['post_title' => 'ASC', 'ID' => 'DESC'])
    ->limit(10)->offset(2)
    ->get();

// *** JOIN (join(), innerJoin(), leftJoin(), rightJoin())
// Give the joined table an alias ('posts posts') so the table prefix is added.
DB::select('users.display_name')
    ->count('posts.ID', 'posts')
    ->from('users users')
    ->join('posts posts', 'users.ID', 'posts.post_author')
    ->where('posts.post_status', '=', 'publish')
    ->andWhere('posts.post_type', '=', 'post')
    ->groupBy('users.display_name')
    ->get();

// raw sql
DB::select('posts.post_title')
    ->from('posts posts')
    ->raw("WHERE posts.post_type = 'post'")
    ->andWhere('posts.post_status', '=', 'publish')
    ->raw("LIMIT 10")
    ->get();

DB::select()
    ->columns('country')
    ->avg('age', 'avg_age')
    ->min('age', 'youngest')
    ->max('age', 'oldest')
    ->from('users')
    ->groupBy('country')
	// ->groupBy(['country', 'city'])
    ->get();

// groupBy() and orderBy() accept column names only. For trusted SQL
// expressions (e.g. YEAR(created_at), WITH ROLLUP) use raw() — never pass user input to raw().
DB::select('status')
    ->count('ID', 'total')
    ->from('posts')
    ->raw('GROUP BY status WITH ROLLUP')
    ->get();
```

<br>

#### Sub Query

``` php
DB::select('*')
	->from('querybuilder')
	->whereIn('user_id', function ($subQuery) {
		$subQuery->select('ID')
		->from('users')
		->where('user_status', '=', 0);
	})
	->andWhere('name', '<>', 'Keramot')
	->get();

// Arrow functions are closures too (PHP 7.4+)
DB::select('ID')
	->from('users')
	->whereIn('ID', fn ($q) => $q->select('post_author')->from('posts')->where('post_status', '=', 'publish'))
	->get();
```

Sub queries (`where()`, `whereIn()`, `andIn()`, `columns()`) only accept a `Closure`. Strings, arrays and invokable objects are never executed as callbacks; wrap other callables with `Closure::fromCallable()`.

<br>

### Delete Statement

``` php
// delete one row
DB::delete('posts')
    ->where('ID', '=', 3)
    ->execute();

// delete all records
DB::delete('posts')->execute();

// Recommended for deleting all records from a table
DB::truncate('test_table');
```

<br>

### Drop Statement

``` php
DB::drop('posts');
DB::dropIfExists('terms');
```

<br>

### Alter Statement

``` php
DB::alter('cv_users')
    ->add('nickname')->string(40)->nullable()
    ->execute();

// One modify() per alter() call; modify() changes a column's definition but cannot rename it.
DB::alter('cv_users')
    ->modify('settings')->json()
    ->execute();
```

<br>
<br>

### Single instence
<p>
Expressions also can be exicuted with one instence of <code>DB</code> class. By doing this database connection will be stablished only once.
</p>

``` php
$db = new DB();

$result =
$db::select('posts.ID', 'posts.post_title')
    ...

$db::create('meta')
    ...
```

<br>
<br>

### Database Connection
By default database connection will set out of the box, automaically. But you can also manually input database configurations. This way, you also can debug your database queries from terminal.

```php
$db = DB::setConnection(
	[
		"dbhost"        => 'mysql_host',
		"dbname"        => 'database_name',
		"dbuser"        => 'database_user',
		"dbpassword"    => 'database_password',
		"prefix"        => 'database_table_prefix'
	]
);
```

<br>
<br>

### Driver

The default driver is `pdo`. But if you want to use `wpdb` which uses Mysqli, you also can do that by changing the driver.
``` php
$db = new DB('wpdb');

$db::select('posts.post_title')
    ->from('posts posts')
    ->get();
```

<br>

## Security and Validation

- **Values are always bound.** Condition and write values go through `PDO` prepared statements or `$wpdb->prepare()`; they are never concatenated into SQL.
- **Identifiers are validated.** Table, column and alias names must match `^[a-zA-Z_][a-zA-Z0-9_]*$` (max 64 characters, table prefix included). Columns may be `table.column` or `*`. Names containing quotes, `;`, `\`, comments, hex literals, or equal to `OR`, `AND`, `UNION`, `SELECT`, `DROP`, `DELETE`, `INSERT`, `UPDATE` or `EXEC` throw `InvalidArgumentException`.
- **Operators** must be one of `=`, `!=`, `<>`, `<`, `>`, `<=`, `>=`, `LIKE`, `NOT LIKE`, `IN`, `NOT IN`, `BETWEEN`, `NOT BETWEEN`, `IS`, `IS NOT`, `REGEXP`, `NOT REGEXP`, `EXISTS`, `NOT EXISTS`.
- **Sort direction** in `orderBy()` must be `ASC` or `DESC` (case-insensitive) or empty for the MySQL default.
- **`groupBy()`** takes one column or an array of columns.
- **Subqueries** run only for `Closure` values (including arrow functions and `Closure::fromCallable()`). Any other value, such as the string `'date'`, is bound as a plain value.
- **`raw()` is trusted SQL.** It is inserted as written; never pass user input to it.
- **Schema builders** (`create()`, `alter()`) write column names, types and default values into SQL as given; only call them with developer-controlled values.

<br>

## NULL and Boolean Values

| Value | `pdo` driver | `wpdb` driver |
|---|---|---|
| `null` | bound as SQL `NULL` | written as the SQL literal `NULL` |
| `true` | bound as `'1'` | bound with `%s` as `'1'` |
| `false` in `getSql()` | reported as `false` in `params` | reported as `false` in `params` |
| `false` in a condition | bound as `''` | bound with `%s` as `''` |
| `false` written to a numeric or `BIT` column | stored as `0` (also under MySQL strict mode) | stored as `0` (WordPress disables strict mode; MySQL reports warning 1366) |
| `false` written to a text column | stored as `''` | stored as `''` |

Comparisons follow MySQL rules: on a text column `where('note', '=', false)` matches only empty strings, on a numeric column it matches `0`. Use `IS` / `IS NOT` with `null`; `= null` never matches.

With the `pdo` driver, numeric column types are read from `information_schema` the first time a `false` value is written to a table and cached per connection. Schema changes made with raw SQL are picked up after the next `create()`, `alter()`, `drop()`, `dropIfExists()` or `truncate()` call made through this library.

<br>

## Error Output

Database errors are rethrown as `Exception`. Outside the CLI, details are printed only when `WP_DEBUG` is `true` and `WP_DEBUG_DISPLAY` is not `false`; the message and stack trace are HTML-escaped and the trace contains no call arguments, so connection credentials are never shown. With `WP_DEBUG` and `WP_DEBUG_LOG` enabled, details are written to the PHP error log.

<br>

## Upgrading to 2.3

``` php
// Subqueries: pass a Closure. Strings, arrays and invokable objects are no longer called.
->whereIn('ID', 'my_subquery_function');                                       // before
->whereIn('ID', Closure::fromCallable('my_subquery_function'));               // after
->whereIn('ID', fn ($q) => $q->select('user_id')->from('orders'));            // or

// groupBy(): comma-separated strings throw InvalidArgumentException.
->groupBy('country, city');                                                    // before
->groupBy(['country', 'city']);                                                // after
->raw('GROUP BY YEAR(created_at)');                                            // trusted expressions only

// orderBy(): only ASC / DESC / empty are accepted.
->orderBy('ID', 'DESC');
->orderBy(['post_title' => 'ASC', 'ID' => 'DESC']);
```

- `wpdb` driver: `null` is now stored as SQL `NULL` instead of `''` (or `0` in numeric columns), and `update()` values or conditions containing `null` or booleans now run instead of failing. Review code that relied on those queries failing.
- `pdo` driver: under MySQL strict mode, `false` written to numeric and `BIT` columns is now stored as `0` instead of raising an error.

See [CHANGELOG.md](CHANGELOG.md) for the full list.

<br>

## Known Limitations

- `join()` adds the table prefix only when the joined table has an alias (`'posts posts'`).
- `alter()->modify()` cannot rename a column, and only the last `modify()` in one `alter()` call is applied.
- `select()` does not support column aliases such as `'users.display_name name'`; aggregate methods take an alias argument instead.
- `BIT` columns (unchanged since 2.2.3): with the `wpdb` driver an integer `0` is stored as `1`, so write `false` instead. With the `pdo` driver `true` and `1` are sent as the string `'1'`, which MySQL strict mode rejects (error 1406).
- With the `pdo` driver on PHP 7.4, failed queries raise an exception only if `PDO::ERRMODE_EXCEPTION` is enabled; PHP's default before 8.0 is silent.
- Tested on MySQL 8.0 and 8.4 with PHP 7.4, 8.3 and 8.5. MySQL 5.7 and MariaDB have not been tested for this release.

<br>

## Dev Envirenment Setup for Contributors
Want to contribute to this package? Please follow the steps below.

<ul>
    <li>Create a local WordPress envirenment setup.</li>
    <li>Create a basic plugin.</li>
    <li>Run <code>composer init</code> into the plugin.</li>
    <li>Clone <code>git@github.com:CodesVault/howdy_qb.git</code> into plugin folder.</li>
    <li>
        Add repository for local package in plugin's <code>composer.json</code>.
        <pre>
"repositories": [
	{
		"type": "path",
		"url": "./howdy_qb",
		"options": {
			"symlink": true
		}
	}
],
        </pre>
    </li>
    <li>Require this package. <code>composer require "codesvault/howdy-qb @dev"</code></li>
</ul>

Architecture, security and compatibility rules, and test setup are described in [AGENTS.md](AGENTS.md).
