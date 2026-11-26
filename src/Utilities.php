<?php

namespace CodesVault\Howdyqb;

class Utilities
{
    public static function throughException($exception)
    {
        if (php_sapi_name() !== 'cli') {
            if (self::isDebugLogEnabled()) {
                error_log(sprintf(
                    'Howdy QB error: %s in %s:%d%sTrace:%s%s',
                    $exception->getMessage(),
                    $exception->getFile(),
                    $exception->getLine(),
                    PHP_EOL,
                    PHP_EOL,
                    self::getTraceWithoutArgs($exception)
                ));
            }

            if (self::isDebugDisplayEnabled()) {
                printf("<div class='howdy-qb'>");
                $error_msg = sprintf(
                    "<strong style='color: #d60202;'>%s</strong>  <strong style='color: red;'>%s</strong>",
                    'ERROR Message:',
                    htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8')
                );
                echo $error_msg;
                printf(
                    "<br /><strong>In %s %s</strong><br /><br />",
                    htmlspecialchars($exception->getFile(), ENT_QUOTES, 'UTF-8'),
                    (int) $exception->getLine()
                );
                printf(
                    "<div style='max-height: 300px; overflow: scroll;'><strong>Trace:</strong> <pre>%s</pre> </div><br />",
                    htmlspecialchars(self::getTraceWithoutArgs($exception), ENT_QUOTES, 'UTF-8')
                );
                printf("</div>");
            }
        }

        throw new \Exception($exception->getMessage());
    }

	/**
	 * Whether exception details may be shown in the browser.
	 *
	 * Mirrors WordPress: requires WP_DEBUG, and honours WP_DEBUG_DISPLAY
	 * (null leaves the decision to WP_DEBUG, any other falsy value hides it).
	 * Outside WordPress the constants are undefined, so nothing is shown.
	 *
	 * @return bool
	 */
	private static function isDebugDisplayEnabled()
	{
		if (! defined('WP_DEBUG') || ! WP_DEBUG) {
			return false;
		}

		if (! defined('WP_DEBUG_DISPLAY') || null === WP_DEBUG_DISPLAY) {
			return true;
		}

		return (bool) WP_DEBUG_DISPLAY;
	}

	/**
	 * Whether exception details should be written to the server error log.
	 *
	 * @return bool
	 */
	private static function isDebugLogEnabled()
	{
		return defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG;
	}

	/**
	 * Build a stack trace string without call arguments.
	 *
	 * Arguments can hold credentials (e.g. PDO::__construct password on
	 * PHP < 8.2) or query values, so only frame locations are kept.
	 *
	 * @param \Throwable $exception Exception to describe.
	 * @return string
	 */
	private static function getTraceWithoutArgs($exception)
	{
		$lines = [];
		foreach ($exception->getTrace() as $index => $frame) {
			$location = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
			$function = ($frame['class'] ?? '') . ($frame['type'] ?? '') . ($frame['function'] ?? '');
			$lines[] = '#' . $index . ' ' . $location . ': ' . $function . '()';
		}
		$lines[] = '#' . count($lines) . ' {main}';

		return implode(PHP_EOL, $lines);
	}

    public static function get_placeholder($db, $value)
    {
        if ($db instanceof \wpdb) {
			// wpdb::prepare() cannot bind NULL (it becomes ''), so emit the SQL literal instead.
			if (null === $value) return 'NULL';
			if (is_bool($value)) return '%d';
			if (is_array($value)) return '%s';
            if (is_string($value)) return '%s';
            if (is_integer($value)) return '%d';
			if (is_float($value)) return '%f';
        }
        return "?";
    }

	/**
	 * Get the placeholder for a value and record the value as a bound parameter.
	 *
	 * Keeps SQL placeholders and parameters aligned: a value rendered as a
	 * literal NULL (wpdb driver) is not added to the parameter list.
	 *
	 * @param \wpdb|\PDO $db     Active driver.
	 * @param mixed      $value  Value to bind.
	 * @param array      $params Parameter list, appended to by reference.
	 * @return string Placeholder to insert into the SQL.
	 */
	public static function bind_placeholder($db, $value, array &$params)
	{
		$placeholder = self::get_placeholder($db, $value);
		if ('NULL' !== $placeholder) {
			$params[] = $value;
		}
		return $placeholder;
	}

	/**
	 * Prepare bound parameters for PDOStatement::execute().
	 *
	 * execute() binds every value as a string, which turns false into ''
	 * (rejected by MySQL strict mode for integer columns). Booleans are cast
	 * to 1/0; every other value, including NULL, is passed through unchanged.
	 *
	 * @param array $params Bound parameters in placeholder order.
	 * @return array
	 */
	public static function get_pdo_params(array $params)
	{
		return array_map(function ($value) {
			return is_bool($value) ? (int) $value : $value;
		}, $params);
	}

	public static function get_db_configs()
	{
        if (empty(QueryFactory::getConfig())) {
            global $wpdb;
            return $wpdb;
        }
		return QueryFactory::getConfig();
	}
}
