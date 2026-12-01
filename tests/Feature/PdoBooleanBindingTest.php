<?php
/**
 * Regression tests for PDO boolean parameter binding.
 *
 * PDOStatement::execute() binds every value as a string, so false became ''
 * and MySQL strict mode rejected it (error 1366). Booleans must be stored as
 * 1/0 in numeric columns while NULL and all other values keep their behavior.
 *
 * @package CodesVault\Howdyqb\Tests
 */

declare(strict_types=1);

use CodesVault\Howdyqb\Connect;
use CodesVault\Howdyqb\Utilities;

/**
 * Reads table state through a raw PDO query, independent of the query builder.
 */
final class PdoBooleanBindingFixture
{
	/**
	 * Unprefixed test table name.
	 */
	public const TABLE = 'qb_pdo_bool';

	/**
	 * Fully prefixed table name.
	 *
	 * @return string
	 */
	public static function fullName(): string
	{
		return Utilities::get_db_configs()->prefix . self::TABLE;
	}

	/**
	 * Whether the PDO session runs with a strict SQL mode.
	 *
	 * @return bool
	 */
	public static function isStrict(): bool
	{
		$mode = (string) Connect::pdo()->query('SELECT @@SESSION.sql_mode')->fetchColumn();
		return false !== strpos($mode, 'STRICT_TRANS_TABLES') || false !== strpos($mode, 'STRICT_ALL_TABLES');
	}

	/**
	 * All rows keyed by id, with non-null values normalized to strings
	 * (pdo_mysql returns native ints on PHP 8.1+ and strings before).
	 *
	 * @return array<int, array<string, string|null>>
	 */
	public static function rows(): array
	{
		$rows = Connect::pdo()->query('SELECT * FROM `' . self::fullName() . '` ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
		$normalized = [];
		foreach ($rows as $row) {
			$normalized[(int) $row['id']] = array_map(function ($value) {
				return null === $value ? null : (string) $value;
			}, $row);
		}
		return $normalized;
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
}

beforeEach(function () {
	$this->db = $this->getQueryBuilder();

	if (! PdoBooleanBindingFixture::isStrict()) {
		$this->markTestSkipped('Requires MySQL strict mode to reproduce the PDO boolean bug.');
	}

	$this->db->create(PdoBooleanBindingFixture::TABLE)
		->column('id')->bigInt()->unsigned()->autoIncrement()->primary()
		->column('label')->string(50)->required()
		->column('note')->string(50)
		->column('flag')->boolean()
		->column('flag2')->boolean()
		->column('score')->int()
		->execute();

	// Seeded with plain ints so the fixture does not depend on boolean binding.
	$this->db->insert(PdoBooleanBindingFixture::TABLE, [
		['label' => 'one', 'note' => 'n1', 'flag' => 0, 'flag2' => 0, 'score' => 10],
		['label' => 'two', 'note' => 'n2', 'flag' => 1, 'flag2' => 0, 'score' => 20],
		['label' => 'three', 'note' => null, 'flag' => 1, 'flag2' => 1, 'score' => 30],
	])->execute();

	$this->before = PdoBooleanBindingFixture::rows();
});

afterEach(function () {
	$this->getQueryBuilder()->drop(PdoBooleanBindingFixture::TABLE);
});

// ==================== INSERT ====================

test('pdo insert stores false as 0 under strict mode', function () {
	$this->db->insert(PdoBooleanBindingFixture::TABLE, [['label' => 'four', 'flag' => false, 'flag2' => false]])->execute();

	$row = PdoBooleanBindingFixture::rows()[4];
	expect($row['flag'])->toBe('0');
	expect($row['flag2'])->toBe('0');
});

test('pdo insert stores true as 1', function () {
	$this->db->insert(PdoBooleanBindingFixture::TABLE, [['label' => 'four', 'flag' => true, 'flag2' => true]])->execute();

	$row = PdoBooleanBindingFixture::rows()[4];
	expect($row['flag'])->toBe('1');
	expect($row['flag2'])->toBe('1');
});

test('pdo multi-row insert keeps every boolean in its position', function () {
	$this->db->insert(PdoBooleanBindingFixture::TABLE, [
		['label' => 'four', 'note' => null, 'flag' => false, 'flag2' => true, 'score' => 40],
		['label' => 'five', 'note' => 'n5', 'flag' => true, 'flag2' => false, 'score' => 0],
	])->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[4])->toBe(['id' => '4', 'label' => 'four', 'note' => null, 'flag' => '0', 'flag2' => '1', 'score' => '40']);
	expect($rows[5])->toBe(['id' => '5', 'label' => 'five', 'note' => 'n5', 'flag' => '1', 'flag2' => '0', 'score' => '0']);
	expect(array_slice($rows, 0, 3, true))->toBe($this->before);
});

// ==================== UPDATE ====================

test('pdo update stores false as 0 and leaves other rows unchanged', function () {
	$this->db->update(PdoBooleanBindingFixture::TABLE, ['flag' => false])->where('id', '=', 2)->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[2]['flag'])->toBe('0');
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[3])->toBe($this->before[3]);
});

test('pdo update stores true as 1 and leaves other rows unchanged', function () {
	$this->db->update(PdoBooleanBindingFixture::TABLE, ['flag' => true, 'flag2' => true])->where('id', '=', 1)->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[1]['flag'])->toBe('1');
	expect($rows[1]['flag2'])->toBe('1');
	expect($rows[2])->toBe($this->before[2]);
	expect($rows[3])->toBe($this->before[3]);
});

test('pdo update with mixed booleans, strings and integers keeps alignment', function () {
	$this->db->update(PdoBooleanBindingFixture::TABLE, ['flag' => false, 'label' => 'mixed', 'score' => 5, 'flag2' => true])
		->where('id', '=', 2)
		->andWhere('label', '=', 'two')
		->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[2])->toBe(['id' => '2', 'label' => 'mixed', 'note' => 'n2', 'flag' => '0', 'flag2' => '1', 'score' => '5']);
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[3])->toBe($this->before[3]);
});

// ==================== WHERE ====================

test('pdo where with false matches only false rows', function () {
	$ids = PdoBooleanBindingFixture::ids($this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->where('flag', '=', false)->get());
	expect($ids)->toBe([1]);

	$this->db->update(PdoBooleanBindingFixture::TABLE, ['label' => 'was-false'])->where('flag', '=', false)->execute();
	$rows = PdoBooleanBindingFixture::rows();
	expect($rows[1]['label'])->toBe('was-false');
	expect($rows[2])->toBe($this->before[2]);
	expect($rows[3])->toBe($this->before[3]);
});

test('pdo where with true matches only true rows', function () {
	$ids = PdoBooleanBindingFixture::ids($this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->where('flag', '=', true)->get());
	expect($ids)->toBe([2, 3]);

	$ids = PdoBooleanBindingFixture::ids(
		$this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->where('flag', '=', true)->andWhere('flag2', '=', false)->andWhere('score', '>', 15)->get()
	);
	expect($ids)->toBe([2]);

	$ids = PdoBooleanBindingFixture::ids($this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->whereIn('flag2', false)->get());
	expect($ids)->toBe([1, 2]);
});

test('pdo delete with boolean condition removes only matching rows', function () {
	$this->db->delete(PdoBooleanBindingFixture::TABLE)->where('flag', '=', true)->andWhere('flag2', '=', true)->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect(array_keys($rows))->toBe([1, 2]);
	expect($rows)->toBe(array_slice($this->before, 0, 2, true));
});

// ==================== NULL and getSql() unchanged ====================

test('pdo NULL binding is unchanged', function () {
	$this->db->update(PdoBooleanBindingFixture::TABLE, ['note' => null, 'flag' => false])->where('id', '=', 1)->execute();
	$this->db->insert(PdoBooleanBindingFixture::TABLE, [['label' => 'four', 'note' => null, 'flag' => null, 'flag2' => true, 'score' => null]])->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[1]['note'])->toBeNull();
	expect($rows[1]['flag'])->toBe('0');
	expect($rows[4])->toBe(['id' => '4', 'label' => 'four', 'note' => null, 'flag' => null, 'flag2' => '1', 'score' => null]);
	expect(PdoBooleanBindingFixture::ids($this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->where('note', 'IS', null)->get()))->toBe([1, 3, 4]);
});

test('pdo getSql still reports the original boolean values', function () {
	$sql = $this->db->update(PdoBooleanBindingFixture::TABLE, ['flag' => false, 'note' => null])->where('flag2', '=', true)->getSql();

	expect($sql)->toBe([
		'query'  => 'UPDATE `wp_qb_pdo_bool` SET `flag`=?, `note`=? WHERE `flag2` = ?',
		'params' => [false, null, true],
	]);
});

// ==================== Security ====================

test('pdo injection payloads next to booleans stay bound values', function () {
	$payload = "x' OR '1'='1";
	$this->db->update(PdoBooleanBindingFixture::TABLE, ['flag' => false, 'label' => $payload])->where('id', '=', 3)->execute();
	$rows = PdoBooleanBindingFixture::rows();

	expect($rows[3]['label'])->toBe($payload);
	expect($rows[3]['flag'])->toBe('0');
	expect($rows[1])->toBe($this->before[1]);
	expect($rows[2])->toBe($this->before[2]);

	$found = $this->db->select('id')->from(PdoBooleanBindingFixture::TABLE)->where('flag', '=', true)->andWhere('label', '=', "' OR 1=1 -- ")->get();
	expect($found)->toBe([]);
});
