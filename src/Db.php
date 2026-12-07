<?php

declare(strict_types=1);

namespace Leaf;

use Leaf\Db\Builder;
use Leaf\Db\Utils;

/**
 * Leaf Db
 * -----
 * Simple database interactions
 *
 * @version 3.0
 * @since v2.1.0
 */
class Db extends Db\Core
{
    /**
     * Column names of tables checked by first() and last()
     */
    protected $tableColumns = [];

    /**
     * Create a database if it doesn't exist
     *
     * @param string $db The name of the database to create
     */
    public function create(string $db): self
    {
        $this->query("CREATE DATABASE $db");

        return $this;
    }

    /**
     * Drop a database if it exists
     *
     * @param string $db The name of the database to drop
     */
    public function drop(string $db): self
    {
        $this->query("DROP DATABASE $db");

        return $this;
    }

    /**
     * Check if a database table exists
     *
     * @return bool true if the table exists
     */
    public function tableExists(string $table)
    {
        $this->connection($this->currentConnection);

        switch ($this->config['dbtype']) {
            case 'sqlite':
                $schema = $this->select('sqlite_master')->where(['type' => 'table', 'name' => $table])->all();

                break;

            case 'mysql':
                $schema = $this->select('INFORMATION_SCHEMA.TABLES')->where(['TABLE_SCHEMA' => $this->config['dbname'], 'TABLE_NAME' => $table])->all();

                break;

            case 'pgsql':
                $schema = $this->select('pg_catalog.pg_tables')->where(['schemaname' => 'public', 'tablename' => $table])->all();

                break;

            case 'sqlsrv':
                $schema = $this->select('information_schema.tables')->where(['table_schema' => 'dbo', 'table_name' => $table])->all();

                break;

            default:
                $schema = $this->select('INFORMATION_SCHEMA.SCHEMATA')->where('SCHEMA_NAME', $table)->all();

                break;
        }

        return count($schema) > 0;
    }

    /**
     * Create database table
     *
     * @param string $table The name of the database table to create
     * @param array $fields The fields to create
     */
    public function createTable(string $table, array $fields = [])
    {
        $parsed = '';

        if (count($fields) > 0) {
            foreach ($fields as $k => $v) {
                $parsed .= "$k $v, ";
            }

            $parsed = rtrim($parsed, ', ');
        }

        $this->query("CREATE TABLE $table ($parsed);");

        return $this;
    }

    /**
     * Create database table
     *
     * @param string $table The name of the database table to create
     * @param array $fields The fields to create
     */
    public function createTableIfNotExists(string $table, array $fields = [])
    {
        $this->createTable($table, $fields);
        $this->query(str_replace('CREATE TABLE', 'CREATE TABLE IF NOT EXISTS', $this->query));

        return $this;
    }

    /**
     * Drop a database table
     *
     * @params string $table The name of the table to drop
     */
    public function dropTable(string $table)
    {
        return $this->query("DROP TABLE $table")->execute();
    }

    /**
     * Backup a database
     *
     * @param string $dbName The name of the database to backup
     * @param string $destination The path to backup database to
     * @param string $withDifferential Whether to use differential backups or not
     */
    public function backup(string $dbName, string $destination, bool $withDifferential = false)
    {
        return $this->query("BACKUP DATABASE $dbName TO DISK = '$destination' " .
            ($withDifferential ? 'WITH DIFFERENTIAL' : ''))->execute();
    }

    /**
     * Add a find by id clause to query
     *
     * @param string|int $id The id of the row to find
     */
    public function find($id)
    {
        $this->where('id', $id);

        return $this->first();
    }

    /**
     * Find the first matching item for current query
     *
     * @param string|null $key The column to order by if the query has no order (defaults to id if the table has it)
     */
    public function first(?string $key = null)
    {
        [$query, $offset] = $this->stripTrailingLimit((string) $this->query);

        if ($this->findTopLevel($query, 'LIMIT') !== null) {
            // a limit we can't rewrite (like LIMIT ?), so run the query as written
            return $this->fetchAssoc();
        }

        if ($this->findTopLevel($query, 'ORDER BY') === null) {
            $key = $key ?? ($this->tableHasColumn('id') ? 'id' : null);

            if ($key !== null) {
                $query .= " ORDER BY $key ASC";
            }
        }

        $this->query = $this->withLimitOne($query, $offset);

        return $this->fetchAssoc();
    }

    /**
     * Find the last matching item for current query
     *
     * @param string|null $key The column to order by if the query has no order (defaults to id if the table has it)
     *
     * @throws \LogicException If the query has no order and no key column
     */
    public function last(?string $key = null)
    {
        [$query, $offset] = $this->stripTrailingLimit((string) $this->query);
        $orderBy = $this->findTopLevel($query, 'ORDER BY');

        if ($orderBy !== null) {
            $query = substr($query, 0, $orderBy) . 'ORDER BY '
                . $this->reverseOrder(substr($query, $orderBy + strlen('ORDER BY')));
        } else {
            $key = $key ?? ($this->tableHasColumn('id') ? 'id' : null);

            if ($key === null) {
                $this->clearState();

                throw new \LogicException('last() needs an orderBy() or an id column');
            }

            $query .= " ORDER BY $key DESC";
        }

        if ($this->findTopLevel($query, 'LIMIT') !== null) {
            $this->clearState();

            throw new \LogicException('last() cannot rewrite this query\'s LIMIT; use limit() with a number');
        }

        $this->query = $this->withLimitOne($query, $offset);

        return $this->fetchAssoc();
    }

    /**
     * Check if the current table has exactly one column with a name
     *
     * @param string $column The name of the column to look for
     *
     * @return bool true if the column exists and is not ambiguous
     */
    protected function tableHasColumn(string $column): bool
    {
        if (!$this->table) {
            return false;
        }

        $cacheKey = $this->currentConnection . '|' . $this->table;

        if (!isset($this->tableColumns[$cacheKey])) {
            $columns = [];

            try {
                $statement = $this->connection($this->currentConnection)
                    ->query("SELECT * FROM {$this->table} LIMIT 0");

                for ($i = 0; $i < $statement->columnCount(); $i++) {
                    $columns[] = $statement->getColumnMeta($i)['name'] ?? null;
                }
            } catch (\Throwable $e) {
                // can't inspect the table, so treat the column as missing
            }

            $this->tableColumns[$cacheKey] = $columns;
        }

        return count(array_keys($this->tableColumns[$cacheKey], $column, true)) === 1;
    }

    /**
     * Remove numeric limit and offset clauses from the end of a query
     *
     * @param string $query The query to modify
     *
     * @return array The query without the clauses, and the offset it had
     */
    protected function stripTrailingLimit(string $query): array
    {
        $offset = null;

        while (true) {
            if (preg_match('/\s+LIMIT\s+(\d+)\s*,\s*\d+\s*$/i', $query, $match, PREG_OFFSET_CAPTURE)) {
                $offset = $match[1][0];
            } elseif (preg_match('/\s+OFFSET\s+(\d+)\s*$/i', $query, $match, PREG_OFFSET_CAPTURE)) {
                $offset = $match[1][0];
            } elseif (!preg_match('/\s+LIMIT\s+\d+\s*$/i', $query, $match, PREG_OFFSET_CAPTURE)) {
                return [$query, $offset];
            }

            $query = substr($query, 0, $match[0][1]);
        }
    }

    /**
     * Limit a query to one row
     *
     * @param string $query The query to modify
     * @param string|null $offset The offset to keep
     */
    protected function withLimitOne(string $query, ?string $offset): string
    {
        return $query . ' LIMIT 1' . ($offset !== null ? " OFFSET $offset" : '');
    }

    /**
     * Reverse the direction of each column in an order clause
     *
     * @param string $clause The columns after ORDER BY
     */
    protected function reverseOrder(string $clause): string
    {
        $items = [];

        foreach ($this->splitTopLevel($clause, ',') as $item) {
            $item = trim($item);

            if (preg_match('/^(.*?)\s+(ASC|DESC)$/is', $item, $match)) {
                $items[] = $match[1] . (strtoupper($match[2]) === 'ASC' ? ' DESC' : ' ASC');
            } else {
                $items[] = "$item DESC";
            }
        }

        return implode(', ', $items);
    }

    /**
     * Find the last keyword in a query that is outside quotes and brackets
     *
     * @param string $query The query to search
     * @param string $keyword The keyword to find
     *
     * @return int|null The position of the keyword, or null if not found
     */
    protected function findTopLevel(string $query, string $keyword): ?int
    {
        $found = null;
        $length = strlen($keyword);

        $this->scanTopLevel($query, function (int $i) use ($query, $keyword, $length, &$found) {
            if (
                strncasecmp(substr($query, $i, $length), $keyword, $length) === 0
                && ($i === 0 || ctype_space($query[$i - 1]))
                && ($i + $length === strlen($query) || ctype_space($query[$i + $length]))
            ) {
                $found = $i;
            }
        });

        return $found;
    }

    /**
     * Split a string on a character that is outside quotes and brackets
     *
     * @param string $value The string to split
     * @param string $separator The character to split on
     */
    protected function splitTopLevel(string $value, string $separator): array
    {
        $parts = [];
        $start = 0;

        $this->scanTopLevel($value, function (int $i) use ($value, $separator, &$parts, &$start) {
            if ($value[$i] === $separator) {
                $parts[] = substr($value, $start, $i - $start);
                $start = $i + 1;
            }
        });

        $parts[] = substr($value, $start);

        return $parts;
    }

    /**
     * Visit each position in a string that is outside quotes and brackets
     *
     * @param string $value The string to scan
     * @param callable $visit The function to call with each position
     */
    protected function scanTopLevel(string $value, callable $visit): void
    {
        $depth = 0;
        $quote = null;

        for ($i = 0, $length = strlen($value); $i < $length; $i++) {
            $char = $value[$i];

            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($depth === 0) {
                $visit($i);
            }
        }
    }

    /**
     * Order query items by a specific
     *
     * @param string $column The column to order results by
     * @param string|\SortDirection $direction The direction to order [DESC, ASC], or a PHP 8.6 SortDirection
     */
    public function orderBy(string $column, string|\SortDirection $direction = 'desc')
    {
        // SortDirection only exists on PHP 8.6+. On older versions the class
        // is never loaded, so this check is simply false.
        if ($direction instanceof \SortDirection) {
            $direction = $direction->name === 'Ascending' ? 'asc' : 'desc';
        }

        $this->query = Builder::orderBy($this->query, $column, $direction);

        return $this;
    }

    /**
     * Group query results by a column
     *
     * @param string $column The column to group results by
     * @author Milos Lukic <https://github.com/iammiloslukic>
     */
    public function groupBy($column)
    {
        $this->query = Builder::groupBy($this->query, $column);

        return $this;
    }

    /**
     * Limit query items by a specific number
     *
     * @param string|number $limit The number to limit by
     */
    public function limit($limit)
    {
        $this->query = Builder::limit($this->query, $limit);

        return $this;
    }

    /**
     * Offset query items by a specific number
     *
     * @param string|number $offset The number to offset by
     */
    public function offset($offset)
    {
        $this->query = Builder::offset($this->query, $offset);

        return $this;
    }

    /**
     * Retrieve a row from table
     *
     * @param string $table Db Table
     * @param string $items Specific table columns to fetch
     */
    public function select(string $table, string $items = '*')
    {
        $this->query("SELECT $items FROM $table");
        $this->table = $table;

        return $this;
    }

    /**
     * Add a new row in a db table
     *
     * @param string $table Db Table
     */
    public function insert(string $table): self
    {
        $this->query("INSERT INTO $table");
        $this->table = $table;

        return $this;
    }

    /**
     * Update a row in a db table
     *
     * @param string $table Db Table
     */
    public function update(string $table): self
    {
        $this->query("UPDATE $table");
        $this->table = $table;

        return $this;
    }

    /**
     * Delete a table's records
     *
     * @param string $table: Db Table
     */
    public function delete(string $table): self
    {
        $this->query("DELETE FROM $table");
        $this->table = $table;

        return $this;
    }

    /**
     * Pass in parameters into your query
     *
     * @param array|string $params Key or params to pass into query
     * @param string|null $value Value for key
     */
    public function params($params): self
    {
        $this->query = Builder::params($this->query, $params);
        $this->bind(...(Builder::$bindings));
        $this->params = $params;

        return $this;
    }

    /**
     * Add a where clause to db query
     *
     * @param string|array $condition The condition to evaluate
     * @param mixed $comparator Condition value or comparator
     * @param mixed $value The value of condition if comparator is passed
     */
    public function where($condition, $comparator = null, $value = null): self
    {
        if (
            is_string($comparator) &&
            in_array(strtolower($comparator), ['in', 'notin', 'not in', 'between'], true) &&
            is_array($value)
        ) {
            $this->query = Builder::whereAdvanced(
                $this->query,
                $condition,
                strtolower($comparator),
                $value,
            );
        } else {
            $this->query = Builder::where(
                $this->query,
                $condition,
                $value === null ? $comparator : $value,
                $value === null ? '=' : $comparator
            );
        }

        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Add a where clause with OR comparator to db query
     *
     * @param string|array $condition The condition to evaluate
     * @param mixed $comparator Condition value or comparator
     * @param mixed $value The value of condition if comparator is passed
     */
    public function orWhere($condition, $comparator = null, $value = null): self
    {
        if (
            is_string($comparator) &&
            in_array(strtolower($comparator), ['in', 'notin', 'not in', 'between'], true) &&
            is_array($value)
        ) {
            $this->query = Builder::whereAdvanced(
                $this->query,
                $condition,
                strtolower($comparator),
                $value,
                'OR'
            );
        } else {
            $this->query = Builder::where(
                $this->query,
                $condition,
                $value === null ? $comparator : $value,
                $value === null ? '=' : $comparator,
                'OR'
            );
        }

        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Add a JSON where clause to the query
     *
     * @param string $column The JSON column
     * @param string $jsonKey The key within the JSON structure
     * @param mixed $value The value to compare against
     * @param string $comparator The comparison operator (default '=')
     */
    public function whereJson(string $column, string $jsonKey, $value, string $comparator = '='): self
    {
        // cast the extracted value to a number when comparing against one
        $jsonExpression = is_int($value)
            ? "JSON_EXTRACT($column, '$.$jsonKey') + 0"
            : "JSON_EXTRACT($column, '$.$jsonKey')";

        $this->query = Builder::where($this->query, $jsonExpression, $value, $comparator);
        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Add a JSON where clause with OR comparator to the query
     *
     * @param string $column The JSON column
     * @param string $jsonKey The key within the JSON structure
     * @param mixed $value The value to compare against
     * @param string $comparator The comparison operator (default '=')
     */
    public function orWhereJson(string $column, string $jsonKey, $value, string $comparator = '='): self
    {
        $jsonExpression = is_int($value)
            ? "JSON_EXTRACT($column, '$.$jsonKey') + 0"
            : "JSON_EXTRACT($column, '$.$jsonKey')";

        $this->query = Builder::where($this->query, $jsonExpression, $value, $comparator, 'OR');
        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Add a JSON contains clause to the query
     *
     * @param string $column The JSON column
     * @param mixed $value The value to check for
     * @param string|null $jsonKey The key within the JSON structure (optional)
     */
    public function whereJsonContains(string $column, $value, ?string $jsonKey = null): self
    {
        $jsonValue = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $jsonExpression = $jsonKey
            ? "JSON_CONTAINS($column, ?, '$.$jsonKey')"
            : "JSON_CONTAINS($column, ?)";

        Builder::$bindings[] = $jsonValue;
        $this->query = Builder::where($this->query, $jsonExpression, 1, '=');
        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Add a JSON contains clause with OR comparator to the query
     *
     * @param string $column The JSON column
     * @param mixed $value The value to check for
     * @param string|null $jsonKey The key within the JSON structure (optional)
     */
    public function orWhereJsonContains(string $column, $value, ?string $jsonKey = null): self
    {
        $jsonValue = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $jsonExpression = $jsonKey
            ? "JSON_CONTAINS($column, ?, '$.$jsonKey')"
            : "JSON_CONTAINS($column, ?)";

        Builder::$bindings[] = $jsonValue;
        $this->query = Builder::where($this->query, $jsonExpression, 1, '=', 'OR');
        $this->bind(...(Builder::$bindings));

        return $this;
    }

    /**
     * Fetch current query with all related data
     *
     * @param string $table The table to join
     * @param string $foreignKey The foreign key to use
     *
     * @return self
     */
    public function with(string $table, ?string $foreignKey = null)
    {
        $foreignKey ??= Utils::basicSingularize($table) . '_id';

        $this->eager[] = [
            'table' => $table,
            'foreignKey' => $foreignKey,
        ];

        return $this;
    }

    /**
     * Hide particular fields from the final value returned
     *
     * @param mixed $values The value(s) to hide
     */
    public function hidden(...$values): self
    {
        $this->hidden = Utils::flatten($values);

        return $this;
    }

    /**
     * Make sure a value doesn't already exist in a table to avoid duplicates.
     *
     * @param mixed $uniques Items to check for
     */
    public function unique(...$uniques)
    {
        $this->uniques = Utils::flatten($uniques);

        return $this;
    }

    /**
     * Add particular fields to the final value returned
     *
     * @param string|array $name What to add
     * @param string $value The value to add
     */
    public function add($name, $value = null): self
    {
        if (is_array($name)) {
            $this->added = $name;
        } else {
            $this->added[$name] = $value;
        }

        return $this;
    }

    /**
     * Search a db table for a value
     *
     * @param string $row The item to search for in table
     * @param string $value The keyword to search for
     * @param array|null $hidden The items to hide from returned result
     */
    public function search(string $row, string $value, ?array $hidden = []): ?array
    {
        return $this->select($this->table)->where($row, 'LIKE', Utils::includes($value))->hidden($hidden)->all();
    }

    /**
     * Begin a database transaction
     *
     * @return self
     */
    public function beginTransaction(): self
    {
        // PDO's own transaction handling works across mysql, sqlite,
        // postgres and sqlsrv — raw START TRANSACTION is mysql-only
        $this->connection($this->currentConnection)->beginTransaction();

        return $this;
    }

    /**
     * Commit the current transaction
     *
     * @return self
     */
    public function commit(): self
    {
        $this->connection($this->currentConnection)->commit();

        return $this;
    }

    /**
     * Rollback the current transaction
     *
     * @return self
     */
    public function rollback(): self
    {
        $this->connection($this->currentConnection)->rollBack();

        return $this;
    }

    /**
     * Short Hand database transaction
     *
     * @param callable $callback The callback to run
     *
     * @return bool Whether the transaction completed successfully
     */
    public function transaction($callback): bool
    {
        try {
            $this->beginTransaction();
            $callback($this);
            $this->commit();

            return true;
        } catch (\Exception $e) {
            $this->rollback();
            $this->errors['transaction'] = $e->getMessage();

            return false;
        } catch (\Throwable $e) {
            // an Error, or Leaf ending the request early from inside the callback:
            // not ours to swallow, but never leave the transaction open behind it
            $this->rollback();

            throw $e;
        }
    }
}
