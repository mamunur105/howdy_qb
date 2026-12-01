<?php
/**
 * Regression tests for NULL and boolean placeholder handling (wpdb and PDO).
 *
 * wpdb::prepare() cannot bind NULL and does not replace "?", so the wpdb
 * driver must render NULL as a literal and booleans as %s (the 2.2.3 binding:
 * false => '', true => '1') while keeping the remaining parameters aligned.
 * Requires a real wpdb connection to MySQL.
 *
 * @package CodesVault\Howdyqb\Tests
 */

declare(strict_types=1);

/**
 * Reads table state straight from $wpdb, independent of the query builder.
 */
final class NullBooleanPlaceholderFixture
{
	/**
	 * Unprefixed test table name.
	 */
	public const TABLE = 'qb_null_bool';

	/**
	 * Messages reported through _doing_it_wrong() during a test.
	 *
	 * @var string[]
	 */
	public static $doingItWrong = [];

	/**
	 * Whether the global $wpdb is a real connection rather than a PHPUnit mock.
	 *
	 * @return bool
	 */
	public static function hasRealWpdb(): bool
	{
		global $wpdb;
		return $wpdb instanceof wpdb && ! $wpdb instanceof \PHPUnit\Framework\MockObject\MockObject;
	}

	/**
	 * All rows keyed by id, values as returned by MySQL (strings or null).
	 *
	 * @return array<int, array<string, string|null>>
	 */
	public static function rows(): array
	{
		global $wpdb;
		$rows = $wpdb->get_results('SELECT * FROM ' . $wpdb->prefix . self::TABLE . ' ORDER BY id', ARRAY_A);
		return array_column($rows, null, 'id');
	}

	/**
	 * Ids returned by a builder SELECT, as integers.
	 *
	 * @param array $results Builder result set.
	 * @return int[]
	 */
	public static function ids(array $results): array
	{
		return array_map('intval', array_column($results, 'id'));
	}

	/**
	 * Record a _doing_it_wrong() notice.
	 *
	 * @param string $function Function name.
	 * @param string $message  Notice text.
	 * @return void
	 */
	public static function recordDoingItWrong($function, $message): void
	{
		self::$doingItWrong[] = $function . ': ' . $message;
	}
}

beforeEach(function () {
	if (! NullBooleanPlaceholderFixture::hasRealWpdb()) {
		$this->markTestSkipped('Requires a real wpdb connection (TEST_INTEGRATION=true).');
	}

	$this->db = $this->getQueryBuilder();
	$this->db->create(NullBooleanPlaceholderFixture::TABLE)
		->column('id')->bigInt()->unsigned()->autoIncrement()->primary()
		->column('label')->string(50)->required()
		->column('note')->string(50)
		->column('flag')->boolean()
		->column('flag2')->boolean()
		->column('score')->int()
		->execute();

	// Seeded through PDO with plain ints so the fixture does not depend on the code under test.
	$this->db->insert(NullBooleanPlaceholderFixture::TABLE, [
		['label' => 'one', 'note' => 'n1', 'flag' => 0, 'flag2' => 0, 'score' => 10],
		['label' => 'two', 'note' => 'n2', 'flag' => 1, 'flag2' => 0, 'score' => 20],
		['label' => 'three', 'note' => null, 'flag' => 1, 'flag2' => 1, 'score' => 30],
	])->execute();

	global $wpdb;
	$wpdb->last_error = '';
	NullBooleanPlaceholderFixture::$doingItWrong = [];
	add_action('doing_it_wrong_run', [NullBooleanPlaceholderFixture::class, 'recordDoingItWrong'], 10, 2);
	$this->before = NullBooleanPlaceholderFixture::rows();
});

afterEach(function () {
	if (! NullBooleanPlaceholderFixture::hasRealWpdb()) {
		return;
	}

	global $wpdb;
	remove_action('doing_it_wrong_run', [NullBooleanPlaceholderFixture::class, 'recordDoingItWrong'], 10);
	expect(NullBooleanPlaceholderFixture::$doingItWrong)->toBe([]);
	expect($wpdb->last_error)->toBe('');

	$this->getQueryBuilder()->drop(NullBooleanPlaceholderFixture::TABLE);
});

// ==================== UPDATE (wpdb) ====================

test('wpdb update stores NULL and keeps WHERE aligned (original reproduction)', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$update = $db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'label' => 'X'])->where('id', '=', 2);

	$sql = $update->getSql();
	expect($sql['query'])->toBe('UPDATE `wp_qb_null_bool` SET `note`=NULL, `label`=%s WHERE `id` = %d');
	expect($sql['params'])->toBe(['X', 2]);

	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'label' => 'X'])->where('id', '=', 2)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[2]['note'])->toBeNull();
	expect($rows[2]['label'])->toBe('X');
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[3])->toBe($this->before[3]);
});

test('wpdb update stores boolean followed by a normal value', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['flag' => true, 'label' => 'Y'])->where('id', '=', 1)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[1]['flag'])->toBe('1');
	expect($rows[1]['label'])->toBe('Y');
	expect($rows[2])->toBe($this->before[2]);
	expect($rows[3])->toBe($this->before[3]);
});

test('wpdb update stores multiple NULL values', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'score' => null, 'label' => 'nulls'])->where('id', '=', 1)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[1]['note'])->toBeNull();
	expect($rows[1]['score'])->toBeNull();
	expect($rows[1]['label'])->toBe('nulls');
	expect($rows[2])->toBe($this->before[2]);
});

test('wpdb update stores multiple boolean values', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$sql = $db->update(NullBooleanPlaceholderFixture::TABLE, ['flag' => false, 'flag2' => true])->where('id', '=', 2)->getSql();
	expect($sql['query'])->toBe('UPDATE `wp_qb_null_bool` SET `flag`=%s, `flag2`=%s WHERE `id` = %d');

	$db->update(NullBooleanPlaceholderFixture::TABLE, ['flag' => false, 'flag2' => true])->where('id', '=', 2)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[2]['flag'])->toBe('0');
	expect($rows[2]['flag2'])->toBe('1');
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[3])->toBe($this->before[3]);
});

test('wpdb update with mixed values and multiple WHERE conditions targets one row', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'flag' => false, 'score' => 99, 'label' => 'mixed'])
		->where('id', '=', 2)
		->andWhere('label', '=', 'two')
		->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[2])->toBe(['id' => '2', 'label' => 'mixed', 'note' => null, 'flag' => '0', 'flag2' => '0', 'score' => '99']);
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[3])->toBe($this->before[3]);
});

test('wpdb update with NULL in the WHERE condition', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['label' => 'had-null'])->where('note', 'IS', null)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[3]['label'])->toBe('had-null');
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[2])->toBe($this->before[2]);

	// "= NULL" is never true in SQL, so it must update nothing (same as PDO).
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['label' => 'never'])->where('note', '=', null)->execute();
	expect(NullBooleanPlaceholderFixture::rows()[3]['label'])->toBe('had-null');
});

test('wpdb update with only NULL values runs without placeholders', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$sql = $db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null])->where('note', 'IS NOT', null)->getSql();
	expect($sql)->toBe(['query' => 'UPDATE `wp_qb_null_bool` SET `note`=NULL WHERE `note` IS NOT NULL', 'params' => []]);

	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null])->where('note', 'IS NOT', null)->execute();
	expect(array_column(NullBooleanPlaceholderFixture::rows(), 'note'))->toBe([null, null, null]);
});

test('wpdb update with non-matching extra condition changes nothing', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'flag' => true])
		->where('id', '=', 2)
		->andWhere('label', '=', 'not-two')
		->execute();

	expect(NullBooleanPlaceholderFixture::rows())->toBe($this->before);
});

// ==================== SELECT (wpdb) ====================

test('wpdb select supports NULL comparison operators', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$ids = function (string $operator) use ($db): array {
		return NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', $operator, null)->get());
	};

	expect($ids('IS'))->toBe([3]);
	expect($ids('IS NOT'))->toBe([1, 2]);
	expect($ids('='))->toBe([]);
	expect($ids('!='))->toBe([]);
});

test('wpdb select supports boolean comparison', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');

	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('flag', '=', true)->get()))->toBe([2, 3]);
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('flag', '=', false)->get()))->toBe([1]);
});

test('wpdb select keeps parameter order with mixed NULL and regular conditions', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	// getSql() and get() each need a fresh Select instance.
	$query = function () use ($db) {
		return $db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)
			->where('flag', '=', true)
			->andWhere('note', 'IS NOT', null)
			->andWhere('score', '>', 5)
			->andWhere('label', '=', 'two');
	};

	expect($query()->getSql())->toBe([
		'query'  => 'SELECT `id` FROM `wp_qb_null_bool` WHERE `flag` = %s AND `note` IS NOT NULL AND `score` > %d AND `label` = %s',
		'params' => [true, 5, 'two'],
	]);
	expect(NullBooleanPlaceholderFixture::ids($query()->get()))->toBe([2]);

	$either = $db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', 'IS', null)->orWhere('id', '=', 1)->get();
	expect(NullBooleanPlaceholderFixture::ids($either))->toBe([1, 3]);

	$in = $db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->whereIn('id', 1, null, 3)->get();
	expect(NullBooleanPlaceholderFixture::ids($in))->toBe([1, 3]);
});

test('wpdb keeps SQL NULL distinct from the string NULL', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => 'NULL'])->where('id', '=', 1)->execute();

	expect(NullBooleanPlaceholderFixture::rows()[1]['note'])->toBe('NULL');
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', '=', 'NULL')->get()))->toBe([1]);
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', 'IS', null)->get()))->toBe([3]);
});

// ==================== INSERT (wpdb) ====================

test('wpdb insert stores NULL and booleans without shifting values', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$insert = $db->insert(NullBooleanPlaceholderFixture::TABLE, [
		['label' => 'four', 'note' => null, 'flag' => false, 'flag2' => true, 'score' => 7],
	]);
	expect($insert->getSql())->toBe([
		'query'  => 'INSERT INTO `wp_qb_null_bool` (`label`, `note`, `flag`, `flag2`, `score`) VALUES (%s,NULL,%s,%s,%s)',
		'params' => ['four', false, true, 7],
	]);
	$insert->execute();

	expect(NullBooleanPlaceholderFixture::rows()[4])->toBe(['id' => '4', 'label' => 'four', 'note' => null, 'flag' => '0', 'flag2' => '1', 'score' => '7']);
});

test('wpdb multi-row insert keeps NULLs in different positions aligned', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->insert(NullBooleanPlaceholderFixture::TABLE, [
		['label' => 'five', 'note' => null, 'flag' => true, 'flag2' => null, 'score' => 50],
		['label' => 'six', 'note' => 'n6', 'flag' => null, 'flag2' => false, 'score' => null],
	])->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[4])->toBe(['id' => '4', 'label' => 'five', 'note' => null, 'flag' => '1', 'flag2' => null, 'score' => '50']);
	expect($rows[5])->toBe(['id' => '5', 'label' => 'six', 'note' => 'n6', 'flag' => null, 'flag2' => '0', 'score' => null]);
	expect(array_slice($rows, 0, 3, true))->toBe($this->before);
});

// ==================== Text columns keep the 2.2.3 boolean binding (wpdb) ====================

test('wpdb insert stores false in a text column as an empty string', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->insert(NullBooleanPlaceholderFixture::TABLE, [['label' => false, 'note' => false, 'flag' => false]])->execute();
	$db->insert(NullBooleanPlaceholderFixture::TABLE, [['label' => true, 'note' => true, 'flag' => true]])->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[4])->toBe(['id' => '4', 'label' => '', 'note' => '', 'flag' => '0', 'flag2' => null, 'score' => null]);
	expect($rows[5])->toBe(['id' => '5', 'label' => '1', 'note' => '1', 'flag' => '1', 'flag2' => null, 'score' => null]);
});

test('wpdb false in a text condition matches only empty strings', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$db->insert(NullBooleanPlaceholderFixture::TABLE, [
		['label' => 'empty', 'note' => ''],
		['label' => 'zero', 'note' => '0'],
		['label' => 'abc', 'note' => 'abc'],
		['label' => 'zero-abc', 'note' => '0abc'],
	])->execute();

	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', '=', false)->get()))->toBe([4]);

	$db->delete(NullBooleanPlaceholderFixture::TABLE)->where('note', '=', false)->execute();
	expect(array_keys(NullBooleanPlaceholderFixture::rows()))->toBe([1, 2, 3, 5, 6, 7]);
});

// ==================== PDO behavior is unchanged ====================

test('pdo keeps binding NULL and booleans as parameters', function () {
	$db = $this->getQueryBuilder();

	$update = $db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'flag' => true, 'label' => 'X'])->where('id', '=', 2);
	expect($update->getSql())->toBe([
		'query'  => 'UPDATE `wp_qb_null_bool` SET `note`=?, `flag`=?, `label`=? WHERE `id` = ?',
		'params' => [null, true, 'X', 2],
	]);
	$update->execute();

	$db->insert(NullBooleanPlaceholderFixture::TABLE, [['label' => 'four', 'note' => null, 'flag' => true, 'flag2' => null, 'score' => 7]])->execute();
	$rows = NullBooleanPlaceholderFixture::rows();

	expect($rows[2])->toBe(['id' => '2', 'label' => 'X', 'note' => null, 'flag' => '1', 'flag2' => '0', 'score' => '20']);
	expect($rows[4])->toBe(['id' => '4', 'label' => 'four', 'note' => null, 'flag' => '1', 'flag2' => null, 'score' => '7']);
	expect($rows[1])->toBe($this->before[1]);

	$isNull = $db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', 'IS', null)->getSql();
	expect($isNull)->toBe(['query' => 'SELECT `id` FROM `wp_qb_null_bool` WHERE `note` IS ?', 'params' => [null]]);
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', 'IS', null)->get()))->toBe([2, 3, 4]);
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', '=', null)->get()))->toBe([]);
	expect(NullBooleanPlaceholderFixture::ids($db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('flag', '=', true)->get()))->toBe([2, 3, 4]);
});

// ==================== Security ====================

test('wpdb NULL handling does not enable injection or broad updates', function () {
	$db = $this->getQueryBuilderWithDriver('wpdb');
	$payload = "x' OR '1'='1";

	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'label' => $payload])->where('id', '=', 1)->execute();
	$rows = NullBooleanPlaceholderFixture::rows();
	expect($rows[1]['label'])->toBe($payload);
	expect($rows[1]['note'])->toBeNull();
	expect($rows[2])->toBe($this->before[2]);
	expect($rows[3])->toBe($this->before[3]);

	$db->update(NullBooleanPlaceholderFixture::TABLE, ['note' => null, 'label' => 'hit'])->where('id', '=', '2 OR 1=1')->execute();
	expect(NullBooleanPlaceholderFixture::rows()[3])->toBe($this->before[3]);

	$found = $db->select('id')->from(NullBooleanPlaceholderFixture::TABLE)->where('note', 'IS', null)->andWhere('label', '=', "' OR 1=1 -- ")->get();
	expect($found)->toBe([]);
});
