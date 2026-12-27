<?php

namespace Engine\Database\MySQL;

use Engine\Database\Contract\DataSourceInterface;
use Engine\Database\Exception\CoreDatabaseException;
use Engine\Database\Exception\InvalidConditionException;
use Engine\Database\MySQL\Exception\DuplicateKeyException;
use Engine\Database\MySQL\Exception\MissingReferencedRowException;
use Engine\Database\MySQL\Exception\ReferencedRowException;
use Engine\Logger\Contract\LoggerInterface;
use Engine\Logger\Enum\LogLevelEnum;
use Engine\Logger\Structure\LogMessage;
use mysqli;
use mysqli_sql_exception;
use mysqli_stmt;
use Stringable;

class MySQLClient implements DataSourceInterface
{
    private const FILTER_OPERATORS = [
        '=', '!=', '<>', '<', '<=', '>', '>=', '<=>', 'LIKE', 'NOT LIKE', 'REGEXP', 'NOT REGEXP', 'RLIKE', 'NOT RLIKE',
        'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN', 'IS', 'IS NOT',
    ];

    private const FILTER_FUNCTIONS = [
        'ABS', 'CHAR_LENGTH', 'CHARACTER_LENGTH', 'DATE', 'DAY', 'FROM_UNIXTIME', 'HEX', 'INET_ATON', 'INET6_ATON',
        'LCASE', 'LENGTH', 'LOWER', 'LTRIM', 'MD5', 'MONTH', 'ROUND', 'RTRIM', 'TIME', 'TRIM', 'UCASE', 'UNHEX',
        'UNIX_TIMESTAMP', 'UPPER', 'YEAR',
    ];

    private mysqli $connection;
    private ?string $sqlError = null;
    private LoggerInterface $logger;
    private bool $debug = true;

    /**
     * @throws CoreDatabaseException
     */
    public function __construct(
        string $host,
        int $port,
        string $dbName,
        LoggerInterface $logger,
        ?string $user = null,
        ?string $password = null,
        ?string $schema = null,
        string $charset = 'utf8mb4',
    )
    {
        $this->logger = $logger;

        $mysqli = new mysqli(
            $host,
            $user ?? '',
            $password ?? '',
            $dbName,
            $port
        );

        if ($mysqli->connect_errno) {
            $this->sqlError = $mysqli->connect_error;

            throw new CoreDatabaseException(
                message: 'Error connecting to MariaDB',
                sourceClass: self::class,
                context: [
                    'connectionError' => $this->sqlError
                ]

            );
        }

        if (!$mysqli->set_charset($charset)) {
            $this->sqlError = $mysqli->error;

            throw new CoreDatabaseException(
                message: 'Error while performing SET NAMES',
                context: [
                    'charset' => $charset,
                    'error' => $mysqli->error,
                ]
            );
        }

        if ($schema) {
            if (!$mysqli->query('USE `' . $this->escapeIdentifier($schema) . '`')) {
                $this->sqlError = $mysqli->error;

                throw new CoreDatabaseException(
                    message: 'Error occurred while performing USE schema',
                    sourceClass: self::class,
                    context: [
                        'schema' => $schema,
                        'error' => $mysqli->error,
                    ]
                );
            }
        }

        $this->connection = $mysqli;
    }

    /**
     * @param string $queryString
     *
     * @return array|null
     */
    public function query(string $queryString): ?array
    {
        $result = $this->connection->query($queryString);

        if ($result === false) {
            $this->sqlError = $this->connection->error;

            if ($this->debug) {
                echo $this->sqlError . ' ';
                echo $queryString;
            }

            return null;
        }

        if ($result === true) {
            return null;
        }

        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $result->free();

        return count($rows) > 0 ? iterator_to_array($rows) : null;
    }

    /**
     * @param string $dataStorageName
     * @param array $condition
     * @param array|null $fields
     * @param array|null $sort
     * @param int|null $limit
     * @param int|null $offset
     * @param array|string|null $additionalParams
     *
     * @return array|null
     *
     * @throws CoreDatabaseException
     */
    public function select(
        string $dataStorageName,
        array $condition,
        ?array $fields = null,
        ?array $sort = null,
        ?int $limit = null,
        array|string|null $additionalParams = null,
        ?int $offset = null,
    ): ?array
    {
        if ($offset < 0) {
            throw new InvalidConditionException('Offset must be non-negative.');
        }

        [$whereSql, $whereParams] = $this->buildWhere($condition);

        $fieldsSql = '*';
        if ($fields && count($fields) > 0) {
            $fieldsSql = implode(
                ', ',
                array_map(
                    fn (string $f) => $this->escapeField(str_replace(',', '.', $f)),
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
                        sourceClass: self::class,
                        context: get_defined_vars(),
                    );
                }

                $joinSql .= ' '
                    . strtoupper($type)
                    . ' `'
                    . $this->escapeIdentifier($table)
                    . '` ON '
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
        if ($offset > 0) {
            if ($limit === null) {
                $limitSql = ' LIMIT 18446744073709551615';
            }
            $limitSql .= ' OFFSET ' . $offset;
        }

        $sql = 'SELECT ' . $fieldsSql
            . ' FROM `' . $this->escapeIdentifier($dataStorageName) . '`'
            . $joinSql
            . $whereSql
            . $orderBySql
            . $limitSql
            . (($additionalParams['forUpdate'] ?? false) === true ? ' FOR UPDATE' : '');

        $stmt = $this->prepareAndExecute($sql, $whereParams);
        $result = $stmt->get_result();

        if ($result === false) {
            $this->fail($sql, get_defined_vars());
        }

        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return count($rows) > 0 ? $rows : null;
    }

    /**
     * @param string $sourceName
     * @param array $values
     * @param array|string|null $additionalParams
     *
     * @return int|string
     *
     * @throws CoreDatabaseException
     */
    public function insert(
        string $dataStorageName,
        array $values,
        array|string|null $additionalParams = null,
    ): int|string {
        if (count($values) === 0) {
            throw new CoreDatabaseException(
                message: 'Empty INSERT data bag',
                sourceClass: self::class,
                context: get_defined_vars()
            );
        }

        $columns = array_keys($values);
        $placeholders = implode(',', array_fill(0, count($columns), '?'));

        $columnsSql = implode(
            ',',
            array_map(
                fn (string $c): string => '`' . $this->escapeIdentifier($c) . '`',
                $columns
            )
        );

        $insertSql = is_array($additionalParams) && ($additionalParams['ignore'] ?? false)
            ? 'INSERT IGNORE'
            : 'INSERT';

        $sql = $insertSql . ' INTO `' . $this->escapeIdentifier($dataStorageName) . '`'
            . ' (' . $columnsSql . ') VALUES (' . $placeholders . ')'
            . (is_string($additionalParams) ? ' ' . $additionalParams : '');

        $stmt = $this->prepareAndExecute($sql, array_values($values));
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($affected < 1 && $this->connection->errno) {
            $this->fail($sql, get_defined_vars());
        }

        return $this->connection->insert_id;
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
            throw new CoreDatabaseException('Empty UPDATE data');
        }

        $setParts = [];
        $setParams = [];

        foreach ($values as $key => $value) {
            if ($value === '') {
                $setParts[] = '`' . $this->escapeIdentifier((string) $key) . '` = NULL';
                continue;
            }

            $setParts[] = '`' . $this->escapeIdentifier((string) $key) . '` = ?';
            $setParams[] = $value;
        }

        [$whereSql, $whereParams] = $this->buildWhere($condition);

        $sql = 'UPDATE `' . $this->escapeIdentifier($dataStorageName) . '`'
            . ' SET ' . implode(', ', $setParts)
            . $whereSql
            . ($additionalParams ? ' ' . (string) $additionalParams : '');

        $stmt = $this->prepareAndExecute($sql, array_merge($setParams, $whereParams));
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($this->connection->errno) {
            $this->fail($sql, get_defined_vars());
        }

        if ($affected > 0) {
            return true;
        }

        return $trackChange === false;
    }

    /**
     * @param string $destinationName
     * @param array $condition
     * @param array|string|null $additionalParams
     *
     * @return bool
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
            . ' FROM `' . $this->escapeIdentifier($dataStorageName) . '`'
            . $whereSql
            . ($additionalParams ? ' ' . (string) $additionalParams : '')
            . ' LIMIT 1';

        $stmt = $this->prepareAndExecute($sql, $params);
        $result = $stmt->get_result();

        if ($result === false) {
            $this->fail($sql, get_defined_vars());
        }

        $row = $result->fetch_assoc();
        $stmt->close();

        return $row !== null;
    }

    /**
     * @param string $destinationName
     * @param array $condition
     * @param array|string|null $additionalParams
     *
     * @return int
     *
     * @throws CoreDatabaseException
     */
    public function count(
        string $dataStorageName,
        array $condition,
        array|string|null $additionalParams = null,
    ): int {
        [$whereSql, $params] = $this->buildWhere($condition);

        $sql = 'SELECT COUNT(`id`) AS `count`'
            . ' FROM `' . $this->escapeIdentifier($dataStorageName) . '`'
            . $whereSql
            . ($additionalParams ? ' ' . (string) $additionalParams : '');

        $stmt = $this->prepareAndExecute($sql, $params);
        $result = $stmt->get_result();

        if ($result === false) {
            $this->fail($sql, get_defined_vars());
        }

        $row = $result->fetch_assoc();
        $stmt->close();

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
            . ' FROM `' . $this->escapeIdentifier($dataStorageName) . '`'
            . $whereSql;

        $stmt = $this->prepareAndExecute($sql, $params);
        $affected = $stmt->affected_rows;
        $stmt->close();

        if ($this->connection->errno) {
            $this->fail($sql, get_defined_vars());
        }

        return $affected > 0;
    }

    /**
     * @return void
     *
     * @throws CoreDatabaseException
     */
    public function beginTransaction(): void
    {
        if (!$this->connection->begin_transaction()) {
            $this->fail('BEGIN TRANSACTION');
        }
    }

    /**
     * @return void
     *
     * @throws CoreDatabaseException
     */
    public function commitTransaction(): void
    {
        if (!$this->connection->commit()) {
            $this->fail('COMMIT');
        }
    }

    /**
     * @return void
     *
     * @throws CoreDatabaseException
     */
    public function rollbackTransaction(): void
    {
        if (!$this->connection->rollback()) {
            $this->fail('ROLLBACK');
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createIndex(
        string $dataStorageName,
        array $keys,
        array $options = [],
    ): void
    {
        if (count($keys) === 0) {
            throw new CoreDatabaseException(
                message: 'Empty index keys bag',
                sourceClass: self::class,
                context: get_defined_vars()
            );
        }

        $columns = [];

        foreach ($keys as $key => $direction) {
            $columns[] = '`'
                . $this->escapeIdentifier(is_string($key) ? $key : (string) $direction)
                . '`';
        }

        $sql = 'CREATE '
            . (!empty($options['unique']) ? 'UNIQUE ' : '')
            . 'INDEX `'
            . $this->escapeIdentifier((string) ($options['name'] ?? implode('_', array_map(
                fn (string $column): string => trim($column, '`'),
                $columns
            ))))
            . '` ON `'
            . $this->escapeIdentifier($dataStorageName)
            . '` ('
            . implode(', ', $columns)
            . ')';

        $stmt = $this->prepareAndExecute($sql, []);
        $stmt->close();

        if ($this->connection->errno) {
            $this->fail($sql, get_defined_vars());
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function createDataStorage(string $dataStorageName): void
    {
        $sql = 'CREATE TABLE `'
            . $this->escapeIdentifier($dataStorageName)
            . '` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY)';

        $stmt = $this->prepareAndExecute($sql, []);
        $stmt->close();

        if ($this->connection->errno) {
            $this->fail($sql, get_defined_vars());
        }
    }

    /**
     * @throws CoreDatabaseException
     */
    public function isDataStorageExists(string $dataStorageName): bool
    {
        $sql = 'SELECT 1'
            . ' FROM information_schema.tables'
            . ' WHERE table_schema = DATABASE()'
            . ' AND table_name = ?'
            . ' LIMIT 1';

        $stmt = $this->prepareAndExecute($sql, [$dataStorageName]);
        $result = $stmt->get_result();

        if ($result === false) {
            $this->fail($sql, get_defined_vars());
        }

        $row = $result->fetch_assoc();
        $stmt->close();

        return $row !== null;
    }

    /**
     * @throws InvalidConditionException
     */
    private function buildWhere(?array $conditionParam, bool $nested = false): array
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
            if ($key === '$and' || $key === '$or') {
                if (!is_array($value) || !array_is_list($value) || $value === []) {
                    throw new InvalidConditionException('A logical group must contain a non-empty list of conditions.');
                }

                $groupParts = [];
                foreach ($value as $condition) {
                    if (!is_array($condition) || $condition === []) {
                        throw new InvalidConditionException('A logical group condition must be a non-empty map.');
                    }

                    [$groupSql, $groupParams] = $this->buildWhere($condition, nested: true);
                    $groupParts[] = '(' . $groupSql . ')';
                    $params = array_merge($params, $groupParams);
                }

                $parts[] = '(' . implode($key === '$and' ? ' AND ' : ' OR ', $groupParts) . ')';
                continue;
            }

            $column = $this->escapeIdentifier((string) $key, qualified: true);
            $operator = is_array($value) ? 'IN' : '=';
            $placeholder = '?';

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

                if (isset($value['function'])) {
                    $function = is_string($value['function']) ? strtoupper($value['function']) : '';
                    if (!in_array(
                        needle: $function,
                        haystack: self::FILTER_FUNCTIONS,
                        strict: true,
                    )) {
                        throw new InvalidConditionException('Unsupported SQL filter function.');
                    }

                    $placeholder = $function . '(?)';
                }

                $value = $value['value'];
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
                        value: $placeholder,
                    ),
                ) . ')',
                'BETWEEN', 'NOT BETWEEN' => $placeholder . ' AND ' . $placeholder,
                default => $placeholder,
            };
        }

        return [($nested ? '' : ' WHERE ') . implode(' AND ', $parts), $params];
    }

    /**
     * @param string $sql
     * @param array $params
     *
     * @return mysqli_stmt
     *
     * @throws CoreDatabaseException
     */
    private function prepareAndExecute(string $sql, array $params): mysqli_stmt
    {
        $stmt = null;
        $executed = false;

        try {
            $stmt = $this->connection->prepare($sql);
            if ($stmt === false) {
                $this->fail($sql, $params);
            }

            if ($params !== []) {
                $types = '';
                $bind = [];

                foreach ($params as $value) {
                    if ($value === null) {
                        $types .= 's';
                        $bind[] = null;
                        continue;
                    }

                    if (is_int($value)) {
                        $types .= 'i';
                        $bind[] = $value;
                        continue;
                    }

                    if (is_float($value)) {
                        $types .= 'd';
                        $bind[] = $value;
                        continue;
                    }

                    $types .= 's';
                    $bind[] = (string) $value;
                }

                if (!$stmt->bind_param($types, ...$bind)) {
                    $this->fail($sql, $params);
                }
            }

            $start = microtime(true);
            $executed = $stmt->execute();
            if (!$executed) {
                $this->fail(
                    sql: $sql,
                    params: $params,
                    statement: $stmt,
                );
            }
        } catch (mysqli_sql_exception $exception) {
            $this->fail(
                sql: $sql,
                params: $params,
                previous: $exception,
            );
        } finally {
            if (!$executed && $stmt instanceof mysqli_stmt) {
                $stmt->close();
            }
        }

        $timeMs = (microtime(true) - $start) * 1000;
        $this->logQuery(
            sql: $sql,
            params: $params,
            timeMs: $timeMs,
        );

        return $stmt;
    }

    /**
     * @throws InvalidConditionException
     */
    private function escapeIdentifier(string $identifier, bool $qualified = false): string
    {
        if (!$qualified) {
            return str_replace('`', '``', $identifier);
        }

        $parts = explode('.', $identifier);
        foreach ($parts as $index => $part) {
            if (!preg_match('/\A(?:[\p{L}_][\p{L}\p{M}\p{N}_$]*|`[\p{L}\p{M}\p{N}_$ -]+`)\z/u', $part)) {
                throw new InvalidConditionException('Invalid SQL filter or sort identifier.');
            }

            $parts[$index] = '`' . trim($part, '`') . '`';
        }

        return implode('.', $parts);
    }

    private function escapeField(string $field): string
    {
        $field = trim($field);

        if ($field === '*') {
            return '*';
        }

        // --- AS ---
        if (stripos($field, ' as ') !== false) {
            [$left, $alias] = preg_split('/\s+as\s+/i', $field);

            return $this->escapeField($left)
                . ' AS `'
                . $this->escapeIdentifier($alias)
                . '`';
        }

        // --- table.column ---
        if (str_contains($field, '.')) {
            [$table, $column] = explode('.', $field, 2);

            if ($column === '*') {
                return '`' . $this->escapeIdentifier($table) . '`.*';
            }

            return '`'
                . $this->escapeIdentifier($table)
                . '`.`'
                . $this->escapeIdentifier($column)
                . '`';
        }

        return '`' . $this->escapeIdentifier($field) . '`';
    }

    /**
     * @throws CoreDatabaseException
     */
    private function fail(
        string $sql,
        ?array $params = null,
        ?mysqli_sql_exception $previous = null,
        ?mysqli_stmt $statement = null,
    ): never
    {
        $this->sqlError = $previous?->getMessage() ?? $statement?->error ?? $this->connection->error;

        if ($this->debug) {
            echo $this->sqlError . ' ';
            echo $sql;
        }

        $exceptionClass = match ($previous?->getCode() ?? $statement?->errno ?? $this->connection->errno) {
            1062 => DuplicateKeyException::class,
            1451 => ReferencedRowException::class,
            1452 => MissingReferencedRowException::class,
            default => CoreDatabaseException::class,
        };

        throw new $exceptionClass(
            message: 'MariaDB error occurred',
            sourceClass: self::class,
            previous: $previous,
            context: [
                'error' => $this->sqlError,
                'sql' => $sql,
                'params' => $params,
            ],
        );
    }

    /**
     * @param mixed $value
     *
     * @return string|array
     */
    public function escapeValue(mixed $value): string|array
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            return array_map(fn($v) => $this->escapeValue($v), $value);
        }

        return "'" . $this->connection->real_escape_string((string) $value) . "'";
    }

    /**
     * @param string $sql
     * @param array $params
     *
     * @return string
     */
    private function interpolateQuery(string $sql, array $params): string
    {
        if (empty($params)) {
            return $sql;
        }

        $escapedParams = array_map(
            fn($v) => $this->escapeValue($v),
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

    /**
     * @param string $sql
     * @param array $params
     * @param float $timeMs
     *
     * @return void
     */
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
