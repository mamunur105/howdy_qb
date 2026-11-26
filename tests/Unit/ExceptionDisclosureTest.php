<?php
/**
 * Regression tests for exception detail disclosure in Utilities::throughException().
 *
 * Browser behavior depends on the PHP SAPI, so non-CLI cases run a small
 * fixture script through php-cgi in a subprocess.
 *
 * @package CodesVault\Howdyqb\Tests
 */

declare(strict_types=1);

use CodesVault\Howdyqb\Utilities;

/**
 * Runs throughException() in an isolated PHP process with given WP constants.
 */
final class HowdyqbExceptionFixture
{
	/**
	 * Secret passed as a call argument; must never appear in output or logs.
	 */
	public const SECRET_ARG = 'pw_SECRET_1';

	/**
	 * Locate the php-cgi binary, or null when unavailable.
	 *
	 * @return string|null
	 */
	public static function cgiBinary(): ?string
	{
		$candidates = [getenv('HOWDYQB_PHP_CGI') ?: '', dirname(PHP_BINARY) . '/php-cgi'];
		foreach ($candidates as $candidate) {
			if ('' !== $candidate && is_executable($candidate)) {
				return $candidate;
			}
		}
		return null;
	}

	/**
	 * Execute the fixture and collect browser output, log contents and rethrow details.
	 *
	 * @param string $binary    PHP binary (php-cgi or the CLI binary).
	 * @param array  $constants WP constants to define before the call.
	 * @return array{output: string, log: string, class: string, message: string, previous: string}
	 */
	public static function run(string $binary, array $constants): array
	{
		// Directory name carries an HTML payload so the displayed file path is attacker-shaped.
		$dir = sys_get_temp_dir() . '/hqb-<img src=x onerror=alert(1)>-' . uniqid('', true);
		mkdir($dir);
		$script = $dir . '/fixture.php';
		$log = $dir . '/error.log';
		$markerFile = $dir . '/result.json';

		$defines = '';
		foreach ($constants as $name => $value) {
			$defines .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
		}

		file_put_contents($script, "<?php\n" . $defines
			. 'require ' . var_export(dirname(__DIR__, 2) . '/src/Utilities.php', true) . ";\n"
			. "function howdyqb_connect(\$password) { throw new RuntimeException('<script>alert(1)</script> SQLSTATE near wp_secret_table %s %d'); }\n"
			. "try { howdyqb_connect(" . var_export(self::SECRET_ARG, true) . "); } catch (Exception \$e) {\n"
			. "  try { CodesVault\\Howdyqb\\Utilities::throughException(\$e); }\n"
			. "  catch (Throwable \$r) { file_put_contents(" . var_export($markerFile, true) . ", json_encode(['class' => get_class(\$r), 'message' => \$r->getMessage(), 'previous' => \$r->getPrevious() ? get_class(\$r->getPrevious()) : ''])); }\n"
			. "}\n");

		$command = escapeshellarg($binary) . (false !== strpos(basename($binary), 'cgi') ? ' -q' : '')
			. ' -d display_errors=0 -d log_errors=1 -d zend.exception_ignore_args=0'
			. ' -d error_log=' . escapeshellarg($log) . ' ' . escapeshellarg($script) . ' 2>&1';
		$output = (string) shell_exec($command);

		$result = is_file($markerFile) ? json_decode((string) file_get_contents($markerFile), true) : [];
		$logContents = is_file($log) ? (string) file_get_contents($log) : '';

		array_map('unlink', glob($dir . '/*') ?: []);
		rmdir($dir);

		return [
			'output'   => $output,
			'log'      => $logContents,
			'class'    => $result['class'] ?? '',
			'message'  => $result['message'] ?? '',
			'previous' => $result['previous'] ?? '',
		];
	}
	/**
	 * Shared expectations: the exception is rethrown as before and the secret never leaks.
	 *
	 * @param array $result Fixture result.
	 * @return void
	 */
	public static function expectRethrownWithoutSecret(array $result): void
	{
		expect($result['class'])->toBe('Exception');
		expect($result['message'])->toBe('<script>alert(1)</script> SQLSTATE near wp_secret_table %s %d');
		expect($result['previous'])->toBe('');
		expect($result['output'])->not->toContain(self::SECRET_ARG);
		expect($result['log'])->not->toContain(self::SECRET_ARG);
	}
}


beforeEach(function () {
	$this->cgi = HowdyqbExceptionFixture::cgiBinary();
});

test('cli rethrows a plain Exception without output in-process', function () {
	ob_start();
	try {
		Utilities::throughException(new RuntimeException('cli failure'));
		$thrown = null;
	} catch (Exception $exception) {
		$thrown = $exception;
	}
	$output = ob_get_clean();

	expect($output)->toBe('');
	expect(get_class($thrown))->toBe('Exception');
	expect($thrown->getMessage())->toBe('cli failure');
	expect($thrown->getPrevious())->toBeNull();
});

test('cli prints nothing even with WP_DEBUG display and log enabled', function () {
	$result = HowdyqbExceptionFixture::run(PHP_BINARY, ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => true, 'WP_DEBUG_LOG' => true]);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
	expect($result['log'])->toBe('');
});

test('browser shows nothing when WordPress constants are undefined', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	$result = HowdyqbExceptionFixture::run($this->cgi, []);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
	expect($result['log'])->toBe('');
});

test('browser shows nothing when WP_DEBUG is disabled', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	$result = HowdyqbExceptionFixture::run($this->cgi, ['WP_DEBUG' => false, 'WP_DEBUG_DISPLAY' => true]);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
});

test('browser shows escaped details when WP_DEBUG and display are enabled', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	foreach ([['WP_DEBUG' => true], ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => true], ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => null]] as $constants) {
		$result = HowdyqbExceptionFixture::run($this->cgi, $constants);

		HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
		expect($result['output'])->toContain('&lt;script&gt;alert(1)&lt;/script&gt; SQLSTATE near wp_secret_table %s %d');
		expect($result['output'])->toContain('hqb-&lt;img src=x onerror=alert(1)&gt;');
		expect($result['output'])->toContain('howdyqb_connect()');
		expect($result['output'])->not->toContain('<script>');
		expect($result['output'])->not->toContain('<img');
	}
});

test('browser shows nothing when WP_DEBUG_DISPLAY is false', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	$result = HowdyqbExceptionFixture::run($this->cgi, ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => false]);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
});

test('WP_DEBUG_LOG logs server-side without enabling browser output', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	$result = HowdyqbExceptionFixture::run($this->cgi, ['WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => false, 'WP_DEBUG_LOG' => true]);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
	expect($result['log'])->toContain('Howdy QB error: <script>alert(1)</script> SQLSTATE near wp_secret_table');
	expect($result['log'])->toContain('howdyqb_connect()');
});

test('WP_DEBUG_LOG is ignored when WP_DEBUG is disabled', function () {
	if (! $this->cgi) {
		$this->markTestSkipped('php-cgi not available');
	}
	$result = HowdyqbExceptionFixture::run($this->cgi, ['WP_DEBUG' => false, 'WP_DEBUG_LOG' => true]);

	HowdyqbExceptionFixture::expectRethrownWithoutSecret($result);
	expect($result['output'])->toBe('');
	expect($result['log'])->toBe('');
});
