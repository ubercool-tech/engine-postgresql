<?php

namespace Engine\Database\PostgreSQL;

use Engine\Database\Contract\DataSourceInterface;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\Exception\InvalidConditionException;
use Engine\Logger\Contract\LoggerInterface;
use Engine\Logger\Enum\LogLevelEnum;
use Engine\Logger\Structure\LogMessage;
use PgSql\Connection;
use Stringable;

class PostgreSQLClient implements DataSourceInterface
{
    private const FILTER_OPERATORS = [
        '=', '!=', '<>', '<', '<=', '>', '>=', 'LIKE', 'NOT LIKE', 'ILIKE', 'NOT ILIKE', '~', '~*', '!~', '!~*',
        'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN', 'IS', 'IS NOT',
        'IS DISTINCT FROM', 'IS NOT DISTINCT FROM', 'SIMILAR TO', 'NOT SIMILAR TO',
    ];

    private ?Connection $connection = null;
    private ?string $sqlError = null;

    public function __construct(
        private string $host,
        private int $port,
        private string $dbName,
        private LoggerInterface $logger,
        private ?string $user = null,
        private ?string $password = null,
        private ?string $schema = null,
        private ?string $charset = 'UTF8',
        private bool $debug = true,
    )
    {
    }

    /**
     * @throws CoreDatabaseException
     */
    private function getConnection(): Connection
    {
        if ($this->connection instanceof Connection) {
            return $this->connection;
        }

        $connString = sprintf(
            "host=%s port=%d dbname=%s user=%s password=%s options='--client_encoding=%s'",
            $this->host,
            $this->port,
            $this->dbName,
            $this->user ?? '',
            $this->password ?? '',
            $this->charset,
        );

        $conn = pg_connect($connString);

        if (!$conn) {
            $this->sqlError = 'PostgreSQL connect error';

            throw new CoreDatabaseException(
                message: 'PostgreSQL Connection Error',
                sourceClass: self::class,
                context: [
                    'connectionError' => $this->sqlError,
                    'connectionString' => $connString
                ]
            );
        }

        if ($this->schema) {
            $res = pg_query(
                $conn,
                'SET search_path TO "' . $this->escapeIdentifier($this->schema) . '"'
            );

            if (!$res) {
                throw new CoreDatabaseException(
                    message: 'Error while setting search_path for database',
                    context: [
                        'query' => 'SET search_path TO "' . $this->escapeIdentifier($this->schema),
                    ]
                );
            }
        }

        $this->connection = $conn;

        return $this->connection;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function query(string $queryString): ?array
    {
        $result = pg_query($this->getConnection(), $queryString);

        if ($result === false) {
            $this->sqlError = pg_last_error($this->getConnection());

            if ($this->debug) {
                echo $this->sqlError . ' ';
                echo $queryString;
            }

            return null;
        }

        if (pg_num_rows($result) === 0) {
            return null;
        }

        return pg_fetch_all($result) ?: null;
    }

    public function sqlExpression(string $expression): SqlExpression
    {
        return new SqlExpression($expression);
    }

    /**
     * @throws CoreDatabaseException|CoreDatabaseException
     */
    public function select(
        string $dataStorageName,
        array $condition,
        ?array $fields = null,
        ?array $sort = null,
        ?int $limit = null,
        array|string|null $additionalParams = null,
    ): ?array
    {
        [$whereSql, $whereParams] = $this->buildWhere($condition);

        $fieldsSql = '*';

        if ($fields && count($fields) > 0) {
            $fieldsSql = implode(
                ', ',
                array_map(
                    function (string|SqlExpression $f): string {

                        if ($f instanceof SqlExpression) {
                            return $f->expression;
                        }

                        if ($f === '*') {
                            return '*';
                        }

                        if (str_contains($f, '.')) {
                            [$table, $column] = explode('.', $f, 2);

                            if ($column === '*') {
                                return '"' . $this->escapeIdentifier($table) . '".*';
                            }

                            return '"'
                                . $this->escapeIdentifier($table)
                                . '"."'
                                . $this->escapeIdentifier($column)
                                . '"';
                        }

                        return '"' . $this->escapeIdentifier($f) . '"';
                    },
                    $fields
                )
            );
        }

        $joinSql = '';

        if (
            is_array($additionalParams)
            && array_key_exists('join', $additionalParams)
        ) {
            foreach ($additionalParams['join'] as $join) {
                [$type, $table, $on] = $join;

                if ($type === null) {
                    throw new CoreDatabaseException(
                        message: 'Incorrect element structure passed to JOIN array',
                        context: [
                            'method' => __METHOD__,
                            'params'=> get_defined_vars()
                        ]
                    );
                }

                $joinSql .= ' '
                    . strtoupper($type)
                    . ' "'
                    . $this->escapeIdentifier($table)
                    . '" ON '
                    . $on;
            }
        }

        $orderBySql = '';

        if ($sort && count($sort) > 0) {
            $parts = [];

            foreach ($sort as $key => $dir) {
                if (!is_string($dir) && !is_int($dir)) {
                    throw new InvalidConditionException('Invalid SQL sort direction.');
                }

                $direction = match (strtoupper((string) $dir)) {
                    'ASC', '1' => 'ASC',
                    'DESC', '-1' => 'DESC',
                    default => throw new InvalidConditionException('Invalid SQL sort direction.'),
                };
                $parts[] = $this->escapeIdentifier((string) $key, qualified: true) . ' ' . $direction;
            }

            $orderBySql = ' ORDER BY ' . implode(', ', $parts);
        }

        $limitSql = $limit !== null ? ' LIMIT ' . $limit : '';

        $sql = 'SELECT ' . $fieldsSql
            . ' FROM "' . $this->escapeIdentifier($dataStorageName) . '"'
            . $joinSql
            . $whereSql
            . $orderBySql
            . $limitSql;

        $result = $this->prepareAndExecute($sql, $whereParams);

        $rows = pg_fetch_all($result);

        return $rows ?: null;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function insert(
        string $dataStorageName,
        array $values,
        array|string|null $additionalParams = null,
    ): int|string {
        if (count($values) === 0) {
            throw new CoreDatabaseException(
                message: 'Empty INSERT values bag',
                context: [
                    'method' => __METHOD__,
                    'params'=> get_defined_vars()
                ]
            );
        }

        $columns = array_keys($values);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));

        $columnsSql = implode(
            ',',
            array_map(
                fn (string $c): string => '"' . $this->escapeIdentifier($c) . '"',
                $columns
            )
        );

        $sql = 'INSERT INTO "' . $this->escapeIdentifier($dataStorageName) . '"'
            . ' (' . $columnsSql . ') VALUES (' . $placeholders . ')'
            . ' RETURNING id';

        $result = $this->prepareAndExecute($sql, array_values($values));

        $row = pg_fetch_assoc($result);

        return $row['id'] ?? 0;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function update(
        string $dataStorageName,
        array $values,
        ?array $condition,
        array|string|null $additionalParams = null,
        ?bool $trackChange = true,
    ): bool|int {
        if (count($values) === 0) {
            throw new CoreDatabaseException(
                message: 'Empty UPDATE values bag',
                context: [
                    'method' => __METHOD__,
                    'params'=> get_defined_vars()
                ]
            );
        }

        $setParts = [];
        $setParams = [];

        foreach ($values as $key => $value) {
            if ($value === '') {
                $setParts[] = '"' . $this->escapeIdentifier((string) $key) . '" = NULL';
                continue;
            }

            $setParts[] = '"' . $this->escapeIdentifier((string) $key) . '" = ?';
            $setParams[] = $value;
        }

        [$whereSql, $whereParams] = $this->buildWhere($condition);

        $sql = 'UPDATE "' . $this->escapeIdentifier($dataStorageName) . '"'
            . ' SET ' . implode(', ', $setParts)
            . $whereSql
            . ($additionalParams ? ' ' . (string) $additionalParams : '');

        $result = $this->prepareAndExecute(
            $sql,
            array_merge($setParams, $whereParams)
        );

        $affected = pg_affected_rows($result);

        if ($affected > 0) {
            return true;
        }

        return $trackChange === false;
    }

    /**bool
     *
     * @throws CoreDatabaseException
     */
    public function exists(
        string $dataStorageName,
        array $condition,
        array|string|null $additionalParams = null,
    ): bool {
        [$whereSql, $params] = $this->buildWhere($condition);

        $sql = 'SELECT 1'
            . ' FROM "' . $this->escapeIdentifier($dataStorageName) . '"'
            . $whereSql
            . ($additionalParams ? ' ' . (string)$additionalParams : '')
            . ' LIMIT 1';

        $result = $this->prepareAndExecute($sql, $params);

        return pg_num_rows($result) > 0;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function count(
        string $dataStorageName,
        array $condition,
        array|string|null $additionalParams = null,
    ): int {
        [$whereSql, $params] = $this->buildWhere($condition);

        $sql = 'SELECT COUNT(*) AS count'
            . ' FROM "' . $this->escapeIdentifier($dataStorageName) . '"'
            . $whereSql
            . ($additionalParams ? ' ' . (string) $additionalParams : '');

        $result = $this->prepareAndExecute($sql, $params);

        $row = pg_fetch_assoc($result);

        return (int) ($row['count'] ?? 0);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function delete(
        string $dataStorageName,
        array $condition,
    ): bool
    {
        [$whereSql, $params] = $this->buildWhere($condition);

        $sql = 'DELETE'
            . ' FROM "' . $this->escapeIdentifier($dataStorageName) . '"'
            . $whereSql;

        $result = $this->prepareAndExecute($sql, $params);

        return pg_affected_rows($result) > 0;
    }

    /**
     * @throws CoreDatabaseException
     */
    public function beginTransaction(): void
    {
        if (!pg_query($this->getConnection(), 'BEGIN')) {
            $this->fail(__METHOD__, 'BEGIN');
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function commitTransaction(): void
    {
        if (!pg_query($this->getConnection(), 'COMMIT')) {
            $this->fail(__METHOD__, 'COMMIT');
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function rollbackTransaction(): void
    {
        if (!pg_query($this->getConnection(), 'ROLLBACK')) {
            $this->fail(__METHOD__, 'ROLLBACK');
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createIndex(
        string $dataStorageName,
        array $keys,
        array $options = []
    ): void
    {
        if (count($keys) === 0) {
            throw new CoreDatabaseException(
                message: 'Empty index keys bag',
                sourceClass: self::class,
                context: [
                    'method' => __METHOD__,
                    'params' => get_defined_vars()
                ]
            );
        }

        $columns = [];

        foreach ($keys as $key => $direction) {
            $column = is_string($key) ? $key : (string) $direction;
            $order = (
                strtoupper((string) $direction) === 'DESC'
                || $direction === -1
            ) ? ' DESC' : '';
            $columns[] = '"' . $this->escapeIdentifier($column) . '"' . $order;
        }

        $indexName = (string) ($options['name'] ?? implode('_', array_map(
            fn (string $column): string => str_replace(
                search: ['"', ' DESC'],
                replace: '',
                subject: $column
            ),
            $columns
        )));

        $sql = 'CREATE '
            . (!empty($options['unique']) ? 'UNIQUE ' : '')
            . 'INDEX "'
            . $this->escapeIdentifier($indexName)
            . '" ON "'
            . $this->escapeIdentifier($dataStorageName)
            . '" ('
            . implode(', ', $columns)
            . ')';

        $this->prepareAndExecute($sql, []);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createDataStorage(string $dataStorageName): void
    {
        $sql = 'CREATE TABLE "'
            . $this->escapeIdentifier($dataStorageName)
            . '" ("id" SERIAL PRIMARY KEY)';

        $this->prepareAndExecute($sql, []);
    }

    /**
     * @throws CoreDatabaseException
     */
    public function isDataStorageExists(string $dataStorageName): bool
    {
        $sql = 'SELECT 1'
            . ' FROM information_schema.tables'
            . ' WHERE table_schema = current_schema()'
            . ' AND table_name = ?'
            . ' LIMIT 1';

        $result = $this->prepareAndExecute($sql, [$dataStorageName]);

        return pg_num_rows($result) > 0;
    }

    /**
     * @throws InvalidConditionException
     */
    private function buildWhere(?array $conditionParam): array
    {
        if ($conditionParam === null) {
            throw new InvalidConditionException('Pass an empty array to apply no SQL filter.');
        }

        if ($conditionParam === []) {
            return ['', []];
        }

        $parts = [];
        $params = [];

        foreach ($conditionParam as $key => $value) {
            $column = $this->escapeIdentifier((string) $key, qualified: true);
            $operator = is_array($value) ? 'IN' : '=';

            if (is_array($value) && !array_is_list($value)) {
                if (!is_string($value['operator'] ?? null) || !array_key_exists('value', $value)) {
                    throw new InvalidConditionException('A SQL filter must provide an operator and a value.');
                }

                $operator = strtoupper($value['operator']);
                if (!in_array(
                    needle: $operator,
                    haystack: self::FILTER_OPERATORS,
                    strict: true,
                )) {
                    throw new InvalidConditionException('Unsupported SQL filter operator.');
                }

                $value = $value['value'];
            }

            if ($value instanceof SqlExpression) {
                $parts[] = $column . ' ' . $operator . ' ' . $value->expression;
                continue;
            }

            if ($operator === 'IS' || $operator === 'IS NOT') {
                $literal = match ($value) {
                    null => 'NULL',
                    true => 'TRUE',
                    false => 'FALSE',
                    default => throw new InvalidConditionException('IS and IS NOT require NULL or a boolean.'),
                };
                $parts[] = $column . ' ' . $operator . ' ' . $literal;
                continue;
            }

            $values = match ($operator) {
                'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN' => is_array($value) ? $value : [$value],
                default => [$value],
            };

            if ($operator === 'IN' && $values === []) {
                $parts[] = '1 = 0';
                continue;
            }

            if (
                !array_is_list($values)
                || $values === []
                || (($operator === 'BETWEEN' || $operator === 'NOT BETWEEN') && count($values) !== 2)
            ) {
                throw new InvalidConditionException('Invalid SQL filter value list.');
            }

            foreach ($values as $parameter) {
                if (!is_scalar($parameter) && !$parameter instanceof Stringable) {
                    throw new InvalidConditionException('SQL filter values must be scalar or stringable.');
                }

                $params[] = $parameter;
            }

            $parts[] = $column . ' ' . $operator . ' ' . match ($operator) {
                'IN', 'NOT IN' => '(' . implode(
                    ', ',
                    array_fill(
                        start_index: 0,
                        count: count($values),
                        value: '?',
                    ),
                ) . ')',
                'BETWEEN', 'NOT BETWEEN' => '? AND ?',
                default => '?',
            };
        }

        return [' WHERE ' . implode(' AND ', $parts), $params];
    }

    /**
     * @throws CoreDatabaseException
     */
    private function prepareAndExecute(string $sql, array $params): mixed
    {
        $start = microtime(true);

        $sql = $this->convertPlaceholders($sql);

        $result = pg_query_params(
            $this->getConnection(),
            $sql,
            $params
        );

        if ($result === false) {
            $this->fail(__METHOD__, $sql);
        }

        $timeMs = (microtime(true) - $start) * 1000;

        $this->logQuery($sql, $params, $timeMs);

        return $result;
    }

    private function convertPlaceholders(string $sql): string
    {
        $i = 1;

        return preg_replace_callback(
            '/\?/',
            function () use (&$i) {
                return '$' . $i++;
            },
            $sql
        );
    }

    /**
     * @throws InvalidConditionException
     */
    private function escapeIdentifier(string $identifier, bool $qualified = false): string
    {
        if (!$qualified) {
            return str_replace('"', '""', $identifier);
        }

        $parts = explode('.', $identifier);
        foreach ($parts as $index => $part) {
            if (!preg_match('/\A(?:[\p{L}_][\p{L}\p{M}\p{N}_$]*|"[\p{L}\p{M}\p{N}_$ -]+")\z/u', $part)) {
                throw new InvalidConditionException('Invalid SQL filter or sort identifier.');
            }

            $parts[$index] = str_starts_with($part, '"') ? $part : '"' . strtolower($part) . '"';
        }

        return implode('.', $parts);
    }

    /**
     * @throws CoreDatabaseException
     */
    private function fail(string $method, string $sql): void
    {
        $this->sqlError = pg_last_error($this->getConnection());

        if ($this->debug) {
            echo $this->sqlError . ' ';
            echo $sql;
        }

        throw new CoreDatabaseException(
            message: 'Error occurred while executing query',
            sourceClass: self::class,
            context: [
                'method' => $method,
                'sql' => $sql,
                'error' => $this->sqlError,
            ]
        );
    }

    private function interpolateQuery(string $sql, array $params): string
    {
        if (empty($params)) {
            return $sql;
        }

        $escapedParams = array_map(
            fn($v) => $this->escapeIdentifier($v),
            $params
        );

        $segments = explode('?', $sql);
        $result = '';

        foreach ($segments as $i => $segment) {
            $result .= $segment;

            if (array_key_exists($i, $escapedParams)) {
                $result .= $escapedParams[$i];
            }
        }

        return $result;
    }

    private function logQuery(string $sql, array $params, float $timeMs): void
    {
        if (!$this->debug) {
            return;
        }

        $this->logger->log(
            new LogMessage(
                message: 'SQL query',
                sourceClass: self::class,
                level: LogLevelEnum::INFO,
                dataBag: [
                    'durationMs' => round($timeMs, 3),
                    'sql' => $this->interpolateQuery($sql, $params),
                ],
            )
        );
    }
}
