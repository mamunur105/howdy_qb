<?php

namespace CodesVault\Howdyqb\Statement;

use CodesVault\Howdyqb\Clause\SqlCore;
use CodesVault\Howdyqb\Clause\WhereClause;
use CodesVault\Howdyqb\PdoBooleanBinder;
use CodesVault\Howdyqb\SqlGenerator;
use CodesVault\Howdyqb\Utilities;
use CodesVault\Howdyqb\Validation\IdentifierValidator;

class Insert
{
	// bring all SQL Clause
	use SqlCore, WhereClause;

    protected $db;
    protected $data = [];
	protected $insert_sql = [];
    protected $sql = [];
    public $test = [];
    protected $params = [];
    private $table_name;

    public function __construct($db, string $table_name, array $data)
    {
        $this->db = $db;
        $this->data = $data;
        $this->table_name = $table_name;

        $this->start();
        $this->insert_sql['insert_table_name'] = $this->getTableName();
        $this->insert_sql['insert_columns'] = $this->getColumns();
        $this->insert_sql['value_placeholders'] = $this->getValuePlaceholders();
        $this->params = $this->getParams();
    }

    private function driverExecute($sql)
    {
        $driver = $this->db;
        if (class_exists('wpdb') && $driver instanceof \wpdb) {
			if (empty($this->params)) {
                return $driver->query($sql);
            }
            return $driver->query($driver->prepare($sql, $this->params));
        }

		try {
			$data = $driver->prepare($sql);
			return PdoBooleanBinder::execute($driver, $data, $this->params, Utilities::get_db_configs()->prefix . $this->table_name, $this->getParamColumns());
        } catch (\Exception $exception) {
            Utilities::throughException($exception);
        }
    }

    private function start()
    {
        $this->insert_sql['start'] = 'INSERT INTO';
    }

    private function getTableName()
    {
        $prefix = Utilities::get_db_configs()->prefix;
        return IdentifierValidator::validateTableName($prefix . $this->table_name);
    }

    private function getColumns()
    {
        if (empty($this->data)) return;

		if (! is_array($this->data[0])) {
			// Validate and escape column names for INSERT...SELECT
			$escapedColumns = array_map(function ($col) {
				return IdentifierValidator::validateColumnName($col);
			}, $this->data);
			return '(' . implode(', ', $escapedColumns) . ')';
		}

        $columns = IdentifierValidator::validateColumnNames(array_keys($this->data[0]));

        return '(' . implode(', ', $columns) . ')';
    }

    private function getValuePlaceholders()
    {
		if (empty($this->data) || ! is_array($this->data[0])) return;

        $placeholders = [];

        if (count($this->data) > 1) {
            foreach ($this->data as $row) {
                $placeholders[] = '(' . implode(',', $this->getRowPlaceholders($row)) . ')';
            }
        } else {
            $placeholders[] = '(' . implode(',', $this->getRowPlaceholders($this->data[0])) . ')';
        }
        return 'VALUES ' . implode(',', $placeholders);
    }

	/**
	 * Placeholders for one row of values.
	 *
	 * NULL and boolean values get their driver-specific placeholder (literal
	 * NULL / %d for wpdb); every other value keeps the existing row placeholder.
	 *
	 * @param array $row Column => value pairs.
	 * @return array
	 */
	private function getRowPlaceholders(array $row): array
	{
		$rowPlaceholder = Utilities::get_placeholder($this->db, $row);

		return array_map(function ($value) use ($rowPlaceholder) {
			return (null === $value || is_bool($value)) ? Utilities::get_placeholder($this->db, $value) : $rowPlaceholder;
		}, array_values($row));
	}

    private function getParams()
    {
		if (empty($this->data) || ! is_array($this->data[0])) return [];

        $params = [];
        foreach ($this->data as $value) {
            foreach ($value as $val) {
                Utilities::bind_placeholder($this->db, $val, $params);
            }
        }
        return $params;
    }

	/**
	 * Target column of each VALUES parameter, in parameter order.
	 *
	 * Row values map by position to the column list taken from the first row.
	 *
	 * @return array
	 */
	private function getParamColumns(): array
	{
		if (empty($this->data) || ! is_array($this->data[0])) return [];

		$columns = array_keys($this->data[0]);
		$paramColumns = [];
		foreach ($this->data as $row) {
			foreach (array_keys(array_values($row)) as $position) {
				$paramColumns[] = $columns[$position] ?? null;
			}
		}
		return $paramColumns;
	}

	public function ignoreDuplicates(): self
	{
		$this->insert_sql['start'] = 'INSERT IGNORE INTO';
		return $this;
	}

	public function select(...$columns): self
	{
		$this->sql['start']['select'] = 'SELECT';
		if (! empty($columns)) {
			$this->columns(...$columns);
			return $this;
		}

		return $this;
	}

	public function getSql()
	{
		$this->setStartExpression();
		return [
			'query'     => SqlGenerator::insert($this->insert_sql, $this->sql),
			'params'    => $this->params,
		];
	}

	public function execute()
	{
		$this->setStartExpression();
		$query = SqlGenerator::insert($this->insert_sql, $this->sql);
        return $this->driverExecute($query);
	}
}
