<?php
/**
 * Security regression tests for callable execution and identifier injection.
 *
 * @package CodesVault\Howdyqb\Tests
 */

declare(strict_types=1);

use CodesVault\Howdyqb\Clause\SubQuery;
use CodesVault\Howdyqb\Statement\Delete;
use CodesVault\Howdyqb\Statement\Select;
use CodesVault\Howdyqb\Statement\Update;

/**
 * Records invocations so tests can prove untrusted strings are never called.
 */
final class HowdyqbCallableProbe
{
	/**
	 * Number of times hit() was invoked.
	 *
	 * @var int
	 */
	public static $calls = 0;

	/**
	 * Callable target an attacker would reference by name.
	 *
	 * @return void
	 */
	public static function hit(): void
	{
		self::$calls++;
	}
}

beforeEach(function () {
	HowdyqbCallableProbe::$calls = 0;
	$this->select = new Select(new stdClass());
});

// ==================== Callable string/array values are data ====================

test('where treats callable string value as bound parameter', function () {
	ob_start();
	$sql = $this->select->columns('*')->from('posts')->where('title', '=', 'print_r')->getSql();
	$output = ob_get_clean();

	expect($output)->toBe('');
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `title` = ?');
	expect($sql['params'])->toBe(['print_r']);
});

test('where accepts values that collide with PHP function names', function () {
	foreach (['date', 'time', 'count', 'max', 'phpinfo'] as $value) {
		$sql = (new Select(new stdClass()))->columns('*')->from('posts')->where('title', '=', $value)->getSql();
		expect($sql['params'])->toBe([$value]);
	}
});

test('where never invokes static method string value', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where('title', '=', 'HowdyqbCallableProbe::hit')
		->getSql();

	expect(HowdyqbCallableProbe::$calls)->toBe(0);
	expect($sql['params'])->toBe(['HowdyqbCallableProbe::hit']);
});

test('where never invokes array callable value', function () {
	$this->select->columns('*')->from('posts')->where('title', '=', [HowdyqbCallableProbe::class, 'hit']);

	expect(HowdyqbCallableProbe::$calls)->toBe(0);
});

test('where rejects callable string as column without invoking it', function () {
	expect(fn () => $this->select->where('HowdyqbCallableProbe::hit'))
		->toThrow(InvalidArgumentException::class);
	expect(HowdyqbCallableProbe::$calls)->toBe(0);
});

test('whereIn never invokes callable string or array values', function () {
	$sql = $this->select->columns('*')->from('posts')
		->whereIn('id', 'HowdyqbCallableProbe::hit')
		->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `id` IN (?)');

	(new Select(new stdClass()))->columns('*')->from('posts')->whereIn('id', [HowdyqbCallableProbe::class, 'hit']);
	(new Select(new stdClass()))->columns('*')->from('posts')->whereIn('id', ...[HowdyqbCallableProbe::class, 'hit']);

	expect(HowdyqbCallableProbe::$calls)->toBe(0);
});

test('andIn never invokes variadic array callable', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where('status', '=', 'publish')
		->andIn('id', HowdyqbCallableProbe::class, 'hit')
		->getSql();

	expect(HowdyqbCallableProbe::$calls)->toBe(0);
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `status` = ? AND `id` IN (?, ?)');
});

test('columns rejects callable string without invoking it', function () {
	ob_start();
	expect(fn () => $this->select->columns('var_dump'))->not->toThrow(Throwable::class);
	$output = ob_get_clean();

	expect($output)->toBe('');
	expect(fn () => (new Select(new stdClass()))->columns('HowdyqbCallableProbe::hit'))
		->toThrow(InvalidArgumentException::class);
	expect(HowdyqbCallableProbe::$calls)->toBe(0);
});

// ==================== Closure subqueries still work ====================

test('where closure builds nested conditions', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where(function ($query) {
			$query->where('status', '=', 'publish')->orWhere('id', '>', 5);
		})
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `status` = ? OR `id` > ?');
	expect($sql['params'])->toBe(['publish', 5]);
});

test('where closure value builds subquery', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where('author', 'IN', function ($sub) {
			$sub->select('id')->from('users')->where('role', '=', 'editor');
		})
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `author` IN (SELECT `id` FROM `wp_users` WHERE `role` = ?)');
	expect($sql['params'])->toBe(['editor']);
});

test('whereIn closure builds subquery', function () {
	$sql = $this->select->columns('*')->from('posts')
		->whereIn('author', function ($sub) {
			$sub->select('id')->from('users');
		})
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `author` IN (SELECT `id` FROM `wp_users`)');
});

test('andIn closure builds subquery', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where('status', '=', 'publish')
		->andIn('author', function ($sub) {
			$sub->select('id')->from('users')->where('role', '=', 'editor');
		})
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `status` = ? AND `author` IN (SELECT `id` FROM `wp_users` WHERE `role` = ?)');
	expect($sql['params'])->toBe(['publish', 'editor']);
});

test('columns closure builds aliased subquery', function () {
	$sql = $this->select->columns('id', function (SubQuery $sub) {
		$sub->count('*', 'total')->from('posts')->alias('post_count');
	})->from('users')->getSql();

	expect($sql['query'])->toContain('(SELECT COUNT(*) `total` FROM `wp_posts` AS `post_count`)');
});

// ==================== ORDER BY / GROUP BY injection ====================

test('orderBy rejects injected sort direction', function () {
	expect(fn () => $this->select->orderBy('id', 'ASC, (SELECT SLEEP(5))'))
		->toThrow(InvalidArgumentException::class);
	expect(fn () => (new Select(new stdClass()))->orderBy(['id' => 'DESC; DROP TABLE wp_users']))
		->toThrow(InvalidArgumentException::class);
});

test('orderBy accepts and normalizes valid directions', function () {
	$sql = $this->select->columns('*')->from('posts')->orderBy('id', 'desc')->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` ORDER BY `id` DESC');

	$sql = (new Select(new stdClass()))->columns('*')->from('posts')->orderBy(['title' => 'asc', 'id' => 'DESC'])->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` ORDER BY `title` ASC, `id` DESC');
});

test('groupBy rejects injected string column', function () {
	expect(fn () => $this->select->groupBy('id UNION SELECT user_pass FROM wp_users'))
		->toThrow(InvalidArgumentException::class);
});

test('groupBy escapes valid string column', function () {
	$sql = $this->select->columns('*')->from('posts')->groupBy('author')->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` GROUP BY `author`');
});

// ==================== UPDATE / DELETE identifiers ====================

test('update rejects injected column keys', function () {
	expect(fn () => new Update(new stdClass(), 'posts', ['title=(SELECT user_pass FROM wp_users LIMIT 1), x' => 'a']))
		->toThrow(InvalidArgumentException::class);
});

test('update rejects injected table name', function () {
	expect(fn () => new Update(new stdClass(), 'posts SET x=1;--', ['title' => 'a']))
		->toThrow(InvalidArgumentException::class);
});

test('update escapes valid identifiers', function () {
	$sql = (new Update(new stdClass(), 'posts', ['title' => 'a', 'menu_order' => 2]))->where('id', '=', 1)->getSql();
	expect($sql['query'])->toBe('UPDATE `wp_posts` SET `title`=?, `menu_order`=? WHERE `id` = ?');
	expect($sql['params'])->toBe(['a', 2, 1]);
});

test('delete rejects injected table name', function () {
	expect(fn () => new Delete(new stdClass(), 'posts; DROP TABLE wp_users'))
		->toThrow(InvalidArgumentException::class);
});

test('delete escapes valid table name', function () {
	$sql = (new Delete(new stdClass(), 'posts'))->where('id', '=', 1)->getSql();
	expect($sql['query'])->toBe('DELETE FROM `wp_posts` WHERE `id` = ?');
});

// ==================== C2: ORDER BY direction compatibility ====================

test('orderBy string form normalizes every accepted direction', function () {
	$cases = [
		['ASC', 'ORDER BY `id` ASC'],
		['asc', 'ORDER BY `id` ASC'],
		['DESC', 'ORDER BY `id` DESC'],
		['desc', 'ORDER BY `id` DESC'],
		[' Desc ', 'ORDER BY `id` DESC'],
		['', 'ORDER BY `id`'],
		['   ', 'ORDER BY `id`'],
	];

	foreach ($cases as [$direction, $expected]) {
		$sql = (new Select(new stdClass()))->columns('*')->from('posts')->orderBy('id', $direction)->limit(5)->getSql();
		expect($sql['query'])->toBe('SELECT * FROM `wp_posts` ' . $expected . ' LIMIT 5');
	}
});

test('orderBy omitted direction keeps ASC default', function () {
	$sql = $this->select->columns('*')->from('posts')->orderBy('id')->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` ORDER BY `id` ASC');
});

test('orderBy string form still rejects null direction by signature', function () {
	expect(fn () => $this->select->orderBy('id', null))->toThrow(TypeError::class);
});

test('orderBy array form accepts valid, null and empty directions', function () {
	$sql = $this->select->columns('*')->from('posts')
		->orderBy(['title' => 'desc', 'id' => null, 'menu_order' => '', 'p.date' => 'ASC'])
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` ORDER BY `title` DESC, `id`, `menu_order`, `p`.`date` ASC');
});

test('orderBy rejects SQL fragments in direction for both forms', function () {
	$payloads = ['ASC; DROP TABLE wp_users', 'DESC, (SELECT SLEEP(5))', 'ASC--', 'RAND()', 'ASCENDING', '1', "ASC\nUNION SELECT 1"];

	foreach ($payloads as $payload) {
		expect(fn () => (new Select(new stdClass()))->orderBy('id', $payload))->toThrow(InvalidArgumentException::class);
		expect(fn () => (new Select(new stdClass()))->orderBy(['id' => $payload]))->toThrow(InvalidArgumentException::class);
	}
});

test('orderBy rejects invalid column names for both forms', function () {
	foreach (['id; DROP TABLE wp_users', 'RAND()', 'a.b.c', "id' OR '1'='1"] as $column) {
		expect(fn () => (new Select(new stdClass()))->orderBy($column, 'ASC'))->toThrow(InvalidArgumentException::class);
		expect(fn () => (new Select(new stdClass()))->orderBy([$column => 'ASC']))->toThrow(InvalidArgumentException::class);
	}
});

// ==================== C1 / C3 / C4: compatibility boundaries ====================

test('groupBy array form groups multiple validated columns', function () {
	$sql = $this->select->columns('*')->from('posts')->groupBy(['status', 'p.type'])->getSql();
	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` GROUP BY `status`, `p`.`type`');

	expect(fn () => (new Select(new stdClass()))->groupBy(['status', 'YEAR(created_at)']))
		->toThrow(InvalidArgumentException::class);
	expect(fn () => (new Select(new stdClass()))->groupBy('status WITH ROLLUP'))
		->toThrow(InvalidArgumentException::class);
});

test('raw remains available for trusted GROUP BY expressions', function () {
	$sql = $this->select->columns('status')->from('posts')->raw('GROUP BY status WITH ROLLUP')->getSql();
	expect($sql['query'])->toBe('SELECT `status` FROM `wp_posts` GROUP BY status WITH ROLLUP');
});

test('Closure::fromCallable and arrow functions work as subqueries', function () {
	$sql = $this->select->columns('*')->from('posts')
		->where(Closure::fromCallable(function ($query) {
			$query->where('status', '=', 'publish');
		}))
		->andIn('author', fn ($sub) => $sub->select('id')->from('users'))
		->getSql();

	expect($sql['query'])->toBe('SELECT * FROM `wp_posts` WHERE `status` = ? AND `author` IN (SELECT `id` FROM `wp_users`)');
});

test('invokable objects are never executed as subqueries', function () {
	$invokable = new class {
		public $calls = 0;
		public function __invoke($query): void
		{
			$this->calls++;
		}
	};

	expect(fn () => $this->select->where($invokable))->toThrow(TypeError::class);
	(new Select(new stdClass()))->columns('*')->from('posts')->whereIn('id', $invokable);

	expect($invokable->calls)->toBe(0);
});

test('identifiers containing 0x are accepted when otherwise valid', function () {
	$sql = (new Update(new stdClass(), 'posts', ['thumb_10x10' => 'a', 'max0xab' => 'b']))->getSql();
	expect($sql['query'])->toBe('UPDATE `wp_posts` SET `thumb_10x10`=?, `max0xab`=?');

	$sql = (new Select(new stdClass()))->columns('thumb_10x10')->from('posts')->getSql();
	expect($sql['query'])->toBe('SELECT `thumb_10x10` FROM `wp_posts`');
});

test('update accepts reserved words, underscores and qualified identifiers', function () {
	$sql = (new Update(new stdClass(), 'post_meta', ['order' => 1, '_private' => 2, 'p.status' => 'x']))->getSql();
	expect($sql['query'])->toBe('UPDATE `wp_post_meta` SET `order`=?, `_private`=?, `p`.`status`=?');
});

test('update and delete keep rejecting pre-quoted and blacklisted identifiers like select', function () {
	expect(fn () => new Update(new stdClass(), 'posts', ['`order`' => 1]))->toThrow(InvalidArgumentException::class);
	expect(fn () => new Update(new stdClass(), 'posts', ['delete' => 1]))->toThrow(InvalidArgumentException::class);
	expect(fn () => (new Select(new stdClass()))->columns('`order`'))->toThrow(InvalidArgumentException::class);
	expect(fn () => new Delete(new stdClass(), 'my$table'))->toThrow(InvalidArgumentException::class);
});
