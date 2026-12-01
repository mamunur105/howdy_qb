<?php
/**
 * PDO boolean binding for INSERT and UPDATE write values.
 *
 * @package CodesVault\Howdyqb
 */

namespace CodesVault\Howdyqb;

/**
 * Executes PDO write statements, binding PHP false by target column type.
 *
 * PDOStatement::execute(array) binds every value as a string, so false is
 * sent as ''. Text columns have always stored that '' and it is kept, but
 * MySQL strict mode rejects '' for numeric columns and a BIT column cannot
 * store it as 0. For those column types false is bound as the integer 0.
 *
 * Only write values (INSERT VALUES / UPDATE SET) are affected; WHERE values
 * keep the legacy string binding so filtering behavior does not change.
 * When a column type cannot be determined the legacy binding is used.
 */
final class PdoBooleanBinder
{
	/**
	 * MySQL DATA_TYPE values that store false as integer 0.
	 */
	private const INTEGER_FALSE_TYPES = [
		'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint',
		'decimal', 'numeric', 'float', 'double', 'real', 'bit',
	];

	/**
	 * Successful lookups per connection and table: [connection:table => [column => type]].
	 *
	 * An empty array is a cached lookup that found no columns (e.g. a temporary
	 * table); a missing key means the table has not been looked up yet.
	 *
	 * @var array<string, array<string, string>>
	 */
	private static $columnTypes = [];

	/**
	 * Execute a prepared write statement.
	 *
	 * @param \PDO          $pdo           Connection the statement was prepared on.
	 * @param \PDOStatement $statement     Prepared statement.
	 * @param array         $params        Bound parameters in placeholder order.
	 * @param string        $table         Unescaped, prefixed table name.
	 * @param array         $paramColumns  Target column for each leading write parameter.
	 * @return bool
	 */
	public static function execute(\PDO $pdo, \PDOStatement $statement, array $params, string $table, array $paramColumns): bool
	{
		$params = array_values($params);
		$integerFalse = self::integerFalseIndexes($pdo, $params, $table, $paramColumns);

		if (empty($integerFalse)) {
			return $statement->execute($params);
		}

		foreach ($params as $index => $value) {
			if (isset($integerFalse[$index])) {
				$statement->bindValue($index + 1, 0, \PDO::PARAM_INT);
				continue;
			}
			// PARAM_STR is what execute(array) uses for every value.
			$statement->bindValue($index + 1, $value, \PDO::PARAM_STR);
		}

		return $statement->execute();
	}

	/**
	 * Forget cached column types, e.g. after a schema change.
	 *
	 * @return void
	 */
	public static function flush()
	{
		self::$columnTypes = [];
	}

	/**
	 * Forget cached column types of one table on every connection.
	 *
	 * @param string $table Unescaped, prefixed table name.
	 * @return void
	 */
	public static function forget(string $table)
	{
		foreach (array_keys(self::$columnTypes) as $key) {
			if (substr($key, strpos($key, ':') + 1) === $table) {
				unset(self::$columnTypes[$key]);
			}
		}
	}

	/**
	 * Indexes of false write values whose target column stores them as 0.
	 *
	 * Column types are looked up at most once per statement, and only when a
	 * write value is false.
	 *
	 * @param \PDO   $pdo           Connection.
	 * @param array  $params        Bound parameters, zero-indexed.
	 * @param string $table         Unescaped, prefixed table name.
	 * @param array  $paramColumns  Target column for each leading write parameter.
	 * @return array<int, true>
	 */
	private static function integerFalseIndexes(\PDO $pdo, array $params, string $table, array $paramColumns): array
	{
		$indexes = [];
		$types = null;
		foreach ($paramColumns as $index => $column) {
			if (! is_string($column) || ! array_key_exists($index, $params) || false !== $params[$index]) {
				continue;
			}
			if (null === $types) {
				$types = self::columnTypes($pdo, $table);
			}

			$parts = explode('.', trim($column));
			$type = $types[strtolower(end($parts))] ?? null;
			if (in_array($type, self::INTEGER_FALSE_TYPES, true)) {
				$indexes[$index] = true;
			}
		}
		return $indexes;
	}

	/**
	 * Column types of a table, from cache when available.
	 *
	 * Successful lookups are cached, including ones that found no columns.
	 * A failed lookup is not cached, so the next statement retries it; the
	 * current statement falls back to the legacy binding.
	 *
	 * @param \PDO   $pdo   Connection.
	 * @param string $table Unescaped, prefixed table name.
	 * @return array<string, string> Lowercase column name => lowercase DATA_TYPE.
	 */
	private static function columnTypes(\PDO $pdo, string $table): array
	{
		$key = spl_object_hash($pdo) . ':' . $table;
		if (array_key_exists($key, self::$columnTypes)) {
			return self::$columnTypes[$key];
		}

		$types = self::loadColumnTypes($pdo, $table);
		if (null === $types) {
			return [];
		}
		return self::$columnTypes[$key] = $types;
	}

	/**
	 * Read column types of a table in the current database.
	 *
	 * @param \PDO   $pdo   Connection.
	 * @param string $table Unescaped, prefixed table name.
	 * @return array<string, string>|null Lowercase column name => lowercase DATA_TYPE, or null when the lookup failed.
	 */
	private static function loadColumnTypes(\PDO $pdo, string $table)
	{
		try {
			$statement = $pdo->prepare(
				'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
			);
			if (! $statement || ! $statement->execute([$table])) {
				return null;
			}

			$types = [];
			foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $row) {
				$types[strtolower((string) $row[0])] = strtolower((string) $row[1]);
			}
			return $types;
		} catch (\PDOException $exception) {
			return null;
		}
	}
}
