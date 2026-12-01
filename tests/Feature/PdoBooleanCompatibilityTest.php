<?php
/**
 * Backward-compatibility tests for PDO boolean binding.
 *
 * Release 2.2.3 bound PHP false as '' through PDOStatement::execute(). That
 * value is kept for text columns and for every WHERE comparison, while
 * numeric and BIT(1) write values bind false as integer 0 so MySQL strict
 * mode accepts them and BIT(1) never stores false as 1.
 *
 * @package CodesVault\Howdyqb\Tests
 */

declare(strict_types=1);

use CodesVault\Howdyqb\Connect;
use CodesVault\Howdyqb\PdoBooleanBinder;
use CodesVault\Howdyqb\Statement\Delete;
use CodesVault\Howdyqb\Utilities;

/**
 * PDO connection that counts column-type metadata lookups.
 */
final class PdoBooleanCountingConnection extends \PDO
{
	/**
	 * Number of information_schema statements prepared.
	 *
	 * @var int
	 */
	public $metadataQueries = 0;

	/**
	 * Prepare a statement, counting metadata lookups.
	 *
	 * @param string $query   SQL statement.
	 * @param array  $options Driver options.
	 * @return \PDOStatement|false
	 */
	#[\ReturnTypeWillChange]
	public function prepare($query, $options = [])
	{
		if (false !== stripos($query, 'information_schema')) {
			$this->metadataQueries++;
		}
		return parent::prepare($query, $options);
	}
}

/**
 * Drives PdoBooleanBinder directly on a dedicated, counted connection.
 */
final class PdoBooleanBinderProbe
{
	/**
	 * Open a counted connection to the test database.
	 *
	 * Uses the same configuration source as Connect::pdo().
	 *
	 * @param bool $strict Whether to enable STRICT_TRANS_TABLES.
	 * @return PdoBooleanCountingConnection
	 */
	public static function mysql(bool $strict): PdoBooleanCountingConnection
	{
		$property = new \ReflectionProperty(Connect::class, 'configs');
		if (PHP_VERSION_ID < 80100) {
			$property->setAccessible(true);
		}
		$configs = (object) ($property->getValue() ?: $GLOBALS['wpdb']);

		$pdo = new PdoBooleanCountingConnection(
			"mysql:host={$configs->dbhost};dbname={$configs->dbname}",
			$configs->dbuser,
			$configs->dbpassword,
			[\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
		);
		$pdo->query($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");
		return $pdo;
	}

	/**
	 * Insert false into one column through the binder, once per row.
	 *
	 * @param \PDO   $pdo    Connection.
	 * @param string $table  Unescaped, prefixed table name.
	 * @param string $column Column name.
	 * @param int    $rows   Number of rows.
	 * @return bool
	 */
	public static function insertFalse(\PDO $pdo, string $table, string $column, int $rows = 1): bool
	{
		$sql = "INSERT INTO `$table` (`$column`) VALUES " . implode(',', array_fill(0, $rows, '(?)'));
		return PdoBooleanBinder::execute($pdo, $pdo->prepare($sql), array_fill(0, $rows, false), $table, array_fill(0, $rows, $column));
	}

	/**
	 * Distinct values stored in one column.
	 *
	 * @param \PDO   $pdo    Connection.
	 * @param string $table  Unescaped, prefixed table name.
	 * @param string $column Column name.
	 * @return string[]
	 */
	public static function values(\PDO $pdo, string $table, string $column): array
	{
		return array_map('strval', $pdo->query("SELECT DISTINCT `$column` FROM `$table`")->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * MySQL warning codes raised by the previous statement.
	 *
	 * @param \PDO $pdo Connection.
	 * @return int[]
	 */
	public static function warningCodes(\PDO $pdo): array
	{
		return array_map('intval', array_column($pdo->query('SHOW WARNINGS')->fetchAll(\PDO::FETCH_ASSOC), 'Code'));
	}
}

/**
 * Creates and reads the test tables through raw PDO, independent of the query builder.
 */
final class PdoBooleanCompatibilityFixture
{
	/**
	 * Unprefixed table used for write tests.
	 */
	public const WRITE_TABLE = 'qb_bool_compat_write';

	/**
	 * Unprefixed table used for WHERE / DELETE tests.
	 */
	public const FILTER_TABLE = 'qb_bool_compat_filter';

	/**
	 * Fully prefixed table name.
	 *
	 * @param string $table Unprefixed table name.
	 * @return string
	 */
	public static function fullName(string $table): string
	{
		return Utilities::get_db_configs()->prefix . $table;
	}

	/**
	 * Set the session SQL mode.
	 *
	 * @param bool $strict Whether to enable STRICT_TRANS_TABLES.
	 * @return void
	 */
	public static function setStrict(bool $strict): void
	{
		Connect::pdo()->query($strict ? "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'" : "SET SESSION sql_mode = ''");
	}

	/**
	 * Create the write table with one column per supported type.
	 *
	 * @return void
	 */
	public static function createWriteTable(): void
	{
		Connect::pdo()->query(
			'CREATE TABLE `' . self::fullName(self::WRITE_TABLE) . '` (
				id INT AUTO_INCREMENT PRIMARY KEY,
				i INT NOT NULL DEFAULT 7,
				ti TINYINT(1) NOT NULL DEFAULT 1,
				bo BOOLEAN NULL,
				d DECIMAL(5,2) NULL,
				bi BIT(1) NULL,
				v VARCHAR(20) NOT NULL DEFAULT \'x\',
				tx TEXT NULL,
				nv VARCHAR(20) NULL
			)'
		);
	}

	/**
	 * Create and seed the filter table with text and integer values.
	 *
	 * @return void
	 */
	public static function createFilterTable(): void
	{
		$table = self::fullName(self::FILTER_TABLE);
		Connect::pdo()->query("CREATE TABLE `$table` (id INT PRIMARY KEY, i INT NULL, v VARCHAR(20) NULL, tx TEXT NULL)");
		$rows = [
			1 => [0, "''"], 2 => [0, "'0'"], 3 => [1, "'1'"], 4 => [2, "'abc'"], 5 => [0, "'0abc'"],
			6 => [1, "'00'"], 7 => [0, "'false'"], 8 => ['NULL', 'NULL'], 9 => [1, "'true'"],
		];
		foreach ($rows as $id => list($int, $text)) {
			Connect::pdo()->query("INSERT INTO `$table` VALUES ($id, $int, $text, $text)");
		}
	}

	/**
	 * Write table rows keyed by id, with values normalized to strings.
	 *
	 * @return array<int, array<string, string|null>>
	 */
	public static function writeRows(): array
	{
		$rows = Connect::pdo()->query(
			'SELECT id, i, ti, bo, d, BIN(bi) AS bi, v, tx, nv FROM `' . self::fullName(self::WRITE_TABLE) . '` ORDER BY id'
		)->fetchAll(\PDO::FETCH_ASSOC);
		return self::normalize($rows);
	}

	/**
	 * Ids remaining in the filter table.
	 *
	 * @return int[]
	 */
	public static function filterIds(): array
	{
		$rows = Connect::pdo()->query('SELECT id FROM `' . self::fullName(self::FILTER_TABLE) . '` ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);
		return array_map('intval', $rows);
	}

	/**
	 * Ids of filter rows whose tx column was set to the given marker.
	 *
	 * @param string $marker Marker value.
	 * @return int[]
	 */
	public static function markedIds(string $marker): array
	{
		$statement = Connect::pdo()->prepare('SELECT id FROM `' . self::fullName(self::FILTER_TABLE) . '` WHERE tx = ? ORDER BY id');
		$statement->execute([$marker]);
		return array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
	}

	/**
	 * Ids returned by a builder SELECT.
	 *
	 * @param array $results Builder result set.
	 * @return int[]
	 */
	public static function ids(array $results): array
	{
		return array_map('intval', array_column($results, 'id'));
	}

	/**
	 * Normalize fetched rows: keyed by id, non-null values as strings.
	 *
	 * @param array $rows Fetched rows.
	 * @return array<int, array<string, string|null>>
	 */
	private static function normalize(array $rows): array
	{
		$normalized = [];
		foreach ($rows as $row) {
			$normalized[(int) $row['id']] = array_map(function ($value) {
				return null === $value ? null : (string) $value;
			}, $row);
		}
		return $normalized;
	}
}

beforeEach(function () {
	$this->db = $this->getQueryBuilder();
	// Counted connections are recreated per test; their object hashes may be reused.
	PdoBooleanBinder::flush();
	$this->sqlMode = (string) Connect::pdo()->query('SELECT @@SESSION.sql_mode')->fetchColumn();
	PdoBooleanCompatibilityFixture::setStrict(true);

	$this->db->dropIfExists(PdoBooleanCompatibilityFixture::WRITE_TABLE);
	$this->db->dropIfExists(PdoBooleanCompatibilityFixture::FILTER_TABLE);
	$this->db->dropIfExists('qb_bool_compat_drop');
	PdoBooleanCompatibilityFixture::createWriteTable();
	PdoBooleanCompatibilityFixture::createFilterTable();
});

afterEach(function () {
	$this->db->dropIfExists(PdoBooleanCompatibilityFixture::WRITE_TABLE);
	$this->db->dropIfExists(PdoBooleanCompatibilityFixture::FILTER_TABLE);
	$this->db->dropIfExists('qb_bool_compat_drop');
	Connect::pdo()->prepare('SET SESSION sql_mode = ?')->execute([$this->sqlMode]);
});

// ==================== A. Numeric and BIT writes ====================

test('pdo insert stores false as 0 in numeric and BIT columns under strict mode', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [
		['i' => false, 'ti' => false, 'bo' => false, 'd' => false, 'bi' => false],
	])->execute();

	$row = PdoBooleanCompatibilityFixture::writeRows()[1];
	expect([$row['i'], $row['ti'], $row['bo'], $row['d'], $row['bi']])->toBe(['0', '0', '0', '0.00', '0']);
});

test('pdo update stores false as 0 in numeric and BIT columns under strict mode', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['i' => 5, 'ti' => 1, 'bo' => 1, 'd' => 9.5]])->execute();
	// Non-false values are still bound as strings, so BIT is seeded with a literal.
	Connect::pdo()->query("UPDATE `" . PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE) . "` SET bi = b'1' WHERE id = 1");
	$this->db->update(PdoBooleanCompatibilityFixture::WRITE_TABLE, ['i' => false, 'ti' => false, 'bo' => false, 'd' => false, 'bi' => false])
		->where('id', '=', 1)
		->execute();

	$row = PdoBooleanCompatibilityFixture::writeRows()[1];
	expect([$row['i'], $row['ti'], $row['bo'], $row['d'], $row['bi']])->toBe(['0', '0', '0', '0.00', '0']);
});

test('pdo BIT(1) false never becomes 1 under non-strict mode', function () {
	PdoBooleanCompatibilityFixture::setStrict(false);

	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['bi' => false]])->execute();
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['bi' => null]])->execute();
	Connect::pdo()->query("UPDATE `" . PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE) . "` SET bi = b'1' WHERE id = 2");
	$this->db->update(PdoBooleanCompatibilityFixture::WRITE_TABLE, ['bi' => false])->where('id', '=', 2)->execute();

	$rows = PdoBooleanCompatibilityFixture::writeRows();
	expect($rows[1]['bi'])->toBe('0');
	expect($rows[2]['bi'])->toBe('0');
});

// ==================== B. Text compatibility ====================

test('pdo false written to text columns keeps the 2.2.3 empty string', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['v' => false, 'tx' => false, 'nv' => false]])->execute();
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['v' => 'keep', 'tx' => 'keep', 'nv' => 'keep']])->execute();
	$this->db->update(PdoBooleanCompatibilityFixture::WRITE_TABLE, ['v' => false, 'tx' => false, 'nv' => false])->where('id', '=', 2)->execute();

	$rows = PdoBooleanCompatibilityFixture::writeRows();
	foreach ([1, 2] as $id) {
		expect([$rows[$id]['v'], $rows[$id]['tx'], $rows[$id]['nv']])->toBe(['', '', '']);
	}
});

test('pdo text WHERE comparisons with booleans match 2.2.3', function () {
	$table = PdoBooleanCompatibilityFixture::FILTER_TABLE;
	$ids = function ($query) {
		return PdoBooleanCompatibilityFixture::ids($query->get());
	};

	foreach (['v', 'tx'] as $column) {
		expect($ids($this->db->select('id')->from($table)->where($column, '=', false)->orderBy('id')))->toBe([1]);
		expect($ids($this->db->select('id')->from($table)->where($column, '!=', false)->orderBy('id')))->toBe([2, 3, 4, 5, 6, 7, 9]);
		expect($ids($this->db->select('id')->from($table)->where($column, '=', true)->orderBy('id')))->toBe([3]);
		expect($ids($this->db->select('id')->from($table)->whereIn($column, false, true)->orderBy('id')))->toBe([1, 3]);
		expect($ids($this->db->select('id')->from($table)->where($column, 'LIKE', false)->orderBy('id')))->toBe([1]);
		expect($ids($this->db->select('id')->from($table)->where('id', '>', 0)->andWhere($column, '=', false)->orderBy('id')))->toBe([1]);
		expect($ids($this->db->select('id')->from($table)->where('id', '=', 999)->orWhere($column, '=', false)->orderBy('id')))->toBe([1]);
		expect($ids($this->db->select('id')->from($table)->where('id', '>', 0)->andIn($column, false)->orderBy('id')))->toBe([1]);
	}
});

test('pdo integer WHERE comparisons with booleans match 2.2.3', function () {
	$table = PdoBooleanCompatibilityFixture::FILTER_TABLE;

	expect(PdoBooleanCompatibilityFixture::ids($this->db->select('id')->from($table)->where('i', '=', false)->orderBy('id')->get()))->toBe([1, 2, 5, 7]);
	expect(PdoBooleanCompatibilityFixture::ids($this->db->select('id')->from($table)->where('i', '!=', false)->orderBy('id')->get()))->toBe([3, 4, 6, 9]);
	expect(PdoBooleanCompatibilityFixture::ids($this->db->select('id')->from($table)->whereIn('i', false, true)->orderBy('id')->get()))->toBe([1, 2, 3, 5, 6, 7, 9]);
	expect(PdoBooleanCompatibilityFixture::ids($this->db->select('id')->from($table)->where('i', 'LIKE', false)->orderBy('id')->get()))->toBe([]);
});

test('pdo empty-string rows written by 2.2.3 are still found with false', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['v' => false, 'tx' => false]])->execute();

	$found = $this->db->select('id')->from(PdoBooleanCompatibilityFixture::WRITE_TABLE)->where('v', '=', false)->andWhere('tx', '=', false)->get();
	expect(PdoBooleanCompatibilityFixture::ids($found))->toBe([1]);
});

// ==================== C. Mutation safety ====================

test('pdo DELETE with text = false removes the same rows as 2.2.3', function () {
	$this->db->delete(PdoBooleanCompatibilityFixture::FILTER_TABLE)->where('v', '=', false)->execute();
	expect(PdoBooleanCompatibilityFixture::filterIds())->toBe([2, 3, 4, 5, 6, 7, 8, 9]);
});

test('pdo DELETE with text != false removes the same rows as 2.2.3', function () {
	$this->db->delete(PdoBooleanCompatibilityFixture::FILTER_TABLE)->where('tx', '!=', false)->execute();
	expect(PdoBooleanCompatibilityFixture::filterIds())->toBe([1, 8]);
});

test('pdo DELETE with integer = false removes the same rows as 2.2.3', function () {
	$this->db->delete(PdoBooleanCompatibilityFixture::FILTER_TABLE)->where('i', '=', false)->execute();
	expect(PdoBooleanCompatibilityFixture::filterIds())->toBe([3, 4, 6, 8, 9]);
});

test('pdo UPDATE filtered by text = false modifies the same rows as 2.2.3', function () {
	$this->db->update(PdoBooleanCompatibilityFixture::FILTER_TABLE, ['tx' => 'HIT'])->where('v', '=', false)->execute();
	expect(PdoBooleanCompatibilityFixture::markedIds('HIT'))->toBe([1]);

	$this->db->update(PdoBooleanCompatibilityFixture::FILTER_TABLE, ['tx' => 'NOT'])->where('v', '!=', false)->andWhere('i', '=', true)->execute();
	expect(PdoBooleanCompatibilityFixture::markedIds('NOT'))->toBe([3, 6, 9]);
});

// ==================== D. Mixed operations ====================

test('pdo multi-row insert binds each false by its target column', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [
		['i' => false, 'ti' => true, 'd' => 1.5, 'bi' => false, 'v' => false, 'tx' => null, 'nv' => 'a'],
		['i' => 3, 'ti' => false, 'd' => false, 'bi' => null, 'v' => 'b', 'tx' => false, 'nv' => false],
	])->execute();

	expect(PdoBooleanCompatibilityFixture::writeRows())->toBe([
		1 => ['id' => '1', 'i' => '0', 'ti' => '1', 'bo' => null, 'd' => '1.50', 'bi' => '0', 'v' => '', 'tx' => null, 'nv' => 'a'],
		2 => ['id' => '2', 'i' => '3', 'ti' => '0', 'bo' => null, 'd' => '0.00', 'bi' => null, 'v' => 'b', 'tx' => '', 'nv' => ''],
	]);
});

test('pdo update with booleans in SET and WHERE keeps both behaviors', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [
		['i' => 1, 'ti' => 1, 'v' => '', 'tx' => 'a'],
		['i' => 1, 'ti' => 1, 'v' => '0', 'tx' => 'b'],
		['i' => 1, 'ti' => 0, 'v' => '', 'tx' => 'c'],
	])->execute();

	$this->db->update(PdoBooleanCompatibilityFixture::WRITE_TABLE, ['i' => false, 'v' => false, 'tx' => true, 'bi' => false])
		->where('v', '=', false)
		->andWhere('ti', '=', true)
		->execute();
	$rows = PdoBooleanCompatibilityFixture::writeRows();

	expect([$rows[1]['i'], $rows[1]['v'], $rows[1]['tx'], $rows[1]['bi']])->toBe(['0', '', '1', '0']);
	expect([$rows[2]['i'], $rows[2]['v'], $rows[2]['tx'], $rows[2]['bi']])->toBe(['1', '0', 'b', null]);
	expect([$rows[3]['i'], $rows[3]['v'], $rows[3]['tx'], $rows[3]['bi']])->toBe(['1', '', 'c', null]);
});

test('pdo column types are re-read after the table is recreated by the builder', function () {
	$name = 'qb_bool_compat_recreate';
	$this->db->dropIfExists($name);
	$this->db->create($name)->column('id')->int()->autoIncrement()->primary()->column('flag')->string(10)->execute();
	$this->db->insert($name, [['flag' => false]])->execute();

	$this->db->drop($name);
	$this->db->create($name)->column('id')->int()->autoIncrement()->primary()->column('flag')->int()->execute();
	$this->db->insert($name, [['flag' => false]])->execute();

	$values = Connect::pdo()->query('SELECT flag FROM `' . PdoBooleanCompatibilityFixture::fullName($name) . '`')->fetchAll(\PDO::FETCH_COLUMN);
	$this->db->drop($name);

	expect(array_map('strval', $values))->toBe(['0']);
});

test('pdo numeric column with unknown type keeps the legacy binding under strict mode', function () {
	$table = PdoBooleanCompatibilityFixture::fullName('qb_bool_compat_tmp');
	// Temporary tables are not listed in information_schema.COLUMNS, so the type is unknown.
	Connect::pdo()->query("CREATE TEMPORARY TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, n INT NOT NULL DEFAULT 7)");

	$error = null;
	try {
		$this->db->insert('qb_bool_compat_tmp', [['n' => false]])->execute();
	} catch (\Exception $exception) {
		$error = $exception->getMessage();
	}
	$rows = Connect::pdo()->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
	Connect::pdo()->query("DROP TEMPORARY TABLE `$table`");

	// Legacy '' is rejected by strict mode; a guessed integer 0 would have been stored.
	// PHP < 8 defaults to PDO::ERRMODE_SILENT, so the rejection may not throw.
	expect((int) $rows)->toBe(0);
	expect(null === $error || false !== strpos($error, '1366'))->toBeTrue();
});

test('pdo numeric column with unknown type sends the legacy empty string under non-strict mode', function () {
	$pdo = PdoBooleanBinderProbe::mysql(false);
	$table = PdoBooleanCompatibilityFixture::fullName('qb_bool_compat_tmp');
	$pdo->query("CREATE TEMPORARY TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, n INT NOT NULL DEFAULT 7)");

	PdoBooleanBinderProbe::insertFalse($pdo, $table, 'n');
	// Warning 1366 (Incorrect integer value: '') proves '' was sent rather than 0.
	$warnings = PdoBooleanBinderProbe::warningCodes($pdo);

	expect($pdo->metadataQueries)->toBe(1);
	expect($warnings)->toContain(1366);
	expect(PdoBooleanBinderProbe::values($pdo, $table, 'n'))->toBe(['0']);
});

// ==================== Metadata cache ====================

test('pdo statement without false values runs no metadata query', function () {
	$pdo = PdoBooleanBinderProbe::mysql(true);
	$table = PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE);

	$sql = "INSERT INTO `$table` (`i`, `v`, `nv`) VALUES (?,?,?)";
	PdoBooleanBinder::execute($pdo, $pdo->prepare($sql), [1, true, null], $table, ['i', 'v', 'nv']);

	expect($pdo->metadataQueries)->toBe(0);
});

test('pdo empty metadata lookup is cached across many false values and statements', function () {
	$pdo = PdoBooleanBinderProbe::mysql(false);
	$table = PdoBooleanCompatibilityFixture::fullName('qb_bool_compat_tmp');
	$pdo->query("CREATE TEMPORARY TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, n INT NOT NULL DEFAULT 7)");

	PdoBooleanBinderProbe::insertFalse($pdo, $table, 'n', 1000);
	expect($pdo->metadataQueries)->toBe(1);

	PdoBooleanBinderProbe::insertFalse($pdo, $table, 'n', 10);
	PdoBooleanBinder::execute($pdo, $pdo->prepare('SELECT ?'), [false], $table, ['missing_column']);
	expect($pdo->metadataQueries)->toBe(1);
});

test('pdo successful metadata lookup is cached and still binds by column type', function () {
	$pdo = PdoBooleanBinderProbe::mysql(true);
	$table = PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE);

	$sql = "INSERT INTO `$table` (`i`, `v`, `bi`) VALUES (?,?,?)";
	for ($statement = 0; $statement < 3; $statement++) {
		PdoBooleanBinder::execute($pdo, $pdo->prepare($sql), [false, false, false], $table, ['i', 'v', 'bi']);
	}
	$rows = PdoBooleanCompatibilityFixture::writeRows();

	expect($pdo->metadataQueries)->toBe(1);
	expect(count($rows))->toBe(3);
	foreach ($rows as $row) {
		expect([$row['i'], $row['v'], $row['bi']])->toBe(['0', '', '0']);
	}
});

test('pdo failed metadata lookup keeps legacy binding and is retried once per statement', function () {
	if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
		$this->markTestSkipped('pdo_sqlite is required to simulate a failing metadata lookup.');
	}
	// SQLite has no information_schema, so every lookup throws.
	$pdo = new PdoBooleanCountingConnection('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

	$statement = $pdo->prepare('SELECT ' . implode(',', array_fill(0, 1000, '?')));
	PdoBooleanBinder::execute($pdo, $statement, array_fill(0, 1000, false), 'qb_any', array_fill(0, 1000, 'n'));
	$values = array_unique($statement->fetch(\PDO::FETCH_NUM));
	expect($pdo->metadataQueries)->toBe(1);
	expect($values)->toBe(['']);

	PdoBooleanBinder::execute($pdo, $pdo->prepare('SELECT ?'), [false], 'qb_any', ['n']);
	expect($pdo->metadataQueries)->toBe(2);
});

// ==================== Delete invalidation ====================

test('pdo Delete drop and dropIfExists forget the dropped table', function () {
	$pdo = PdoBooleanBinderProbe::mysql(true);
	$name = 'qb_bool_compat_drop';
	$table = PdoBooleanCompatibilityFixture::fullName($name);

	foreach (['drop', 'dropIfExists'] as $method) {
		$pdo->query("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, flag VARCHAR(10) NULL)");
		PdoBooleanBinderProbe::insertFalse($pdo, $table, 'flag');
		$before = $pdo->metadataQueries;

		(new Delete($pdo, $name))->{$method}()->execute();
		// Recreated outside the library: only the Delete invalidation can refresh the type.
		$pdo->query("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, flag INT NOT NULL)");
		PdoBooleanBinderProbe::insertFalse($pdo, $table, 'flag');

		expect($pdo->metadataQueries)->toBe($before + 1);
		expect(PdoBooleanBinderProbe::values($pdo, $table, 'flag'))->toBe(['0']);
		(new Delete($pdo, $name))->drop()->execute();
	}
});

test('pdo Delete drop keeps cached types of other tables', function () {
	$pdo = PdoBooleanBinderProbe::mysql(true);
	$name = 'qb_bool_compat_drop';
	$table = PdoBooleanCompatibilityFixture::fullName($name);
	$other = PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE);

	$pdo->query("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, flag INT NOT NULL)");
	PdoBooleanBinderProbe::insertFalse($pdo, $table, 'flag');
	PdoBooleanBinderProbe::insertFalse($pdo, $other, 'i');
	expect($pdo->metadataQueries)->toBe(2);

	(new Delete($pdo, $name))->drop()->execute();
	PdoBooleanBinderProbe::insertFalse($pdo, $other, 'i');

	expect($pdo->metadataQueries)->toBe(2);
	expect(PdoBooleanBinderProbe::values($pdo, $other, 'i'))->toBe(['0']);
});

test('pdo failed Delete drop still forgets the table', function () {
	$pdo = PdoBooleanBinderProbe::mysql(true);
	$name = 'qb_bool_compat_missing';
	$table = PdoBooleanCompatibilityFixture::fullName($name);

	// A successful lookup of a missing table caches "no columns".
	PdoBooleanBinder::execute($pdo, $pdo->prepare('SELECT ?'), [false], $table, ['flag']);
	expect($pdo->metadataQueries)->toBe(1);

	expect(function () use ($pdo, $name) {
		(new Delete($pdo, $name))->drop()->execute();
	})->toThrow(\Exception::class);

	PdoBooleanBinder::execute($pdo, $pdo->prepare('SELECT ?'), [false], $table, ['flag']);
	expect($pdo->metadataQueries)->toBe(2);
});

test('pdo builder delete drop refreshes types for a table recreated outside the library', function () {
	$name = 'qb_bool_compat_drop';
	$table = PdoBooleanCompatibilityFixture::fullName($name);

	foreach (['drop', 'dropIfExists'] as $method) {
		Connect::pdo()->query("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, flag VARCHAR(10) NULL)");
		$this->db->insert($name, [['flag' => false]])->execute();

		$this->db->delete($name)->{$method}()->execute();
		Connect::pdo()->query("CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY, flag INT NOT NULL)");
		$this->db->insert($name, [['flag' => false]])->execute();

		expect(PdoBooleanBinderProbe::values(Connect::pdo(), $table, 'flag'))->toBe(['0']);
		$this->db->delete($name)->drop()->execute();
	}
});

// ==================== E. Unchanged behavior ====================

test('pdo true and NULL writes are unchanged', function () {
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [
		['i' => true, 'ti' => true, 'bo' => true, 'd' => true, 'bi' => null, 'v' => true, 'tx' => true, 'nv' => null],
	])->execute();

	expect(PdoBooleanCompatibilityFixture::writeRows()[1])->toBe(
		['id' => '1', 'i' => '1', 'ti' => '1', 'bo' => '1', 'd' => '1.00', 'bi' => null, 'v' => '1', 'tx' => '1', 'nv' => null]
	);
});

test('pdo getSql output is unchanged for boolean values', function () {
	$table = PdoBooleanCompatibilityFixture::fullName(PdoBooleanCompatibilityFixture::WRITE_TABLE);

	expect($this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['i' => false, 'v' => false, 'nv' => null]])->getSql())->toBe([
		'query'  => "INSERT INTO `$table` (`i`, `v`, `nv`) VALUES (?,?,?)",
		'params' => [false, false, null],
	]);
	expect($this->db->update(PdoBooleanCompatibilityFixture::WRITE_TABLE, ['bi' => false, 'v' => true])->where('v', '=', false)->getSql())->toBe([
		'query'  => "UPDATE `$table` SET `bi`=?, `v`=? WHERE `v` = ?",
		'params' => [false, true, false],
	]);
});

test('pdo injection payloads next to typed booleans stay bound values', function () {
	$payload = "x' OR '1'='1";
	$this->db->insert(PdoBooleanCompatibilityFixture::WRITE_TABLE, [['i' => false, 'bi' => false, 'v' => $payload]])->execute();
	$this->db->update(PdoBooleanCompatibilityFixture::FILTER_TABLE, ['tx' => $payload])->where('v', '=', false)->execute();

	expect(PdoBooleanCompatibilityFixture::writeRows()[1]['v'])->toBe($payload);
	expect(PdoBooleanCompatibilityFixture::markedIds($payload))->toBe([1]);
	expect(PdoBooleanCompatibilityFixture::filterIds())->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9]);
});
