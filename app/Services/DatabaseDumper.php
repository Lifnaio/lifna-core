<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Writes a MySQL or MariaDB database out as SQL over Lifna's own connection, for hosts where
 * mariadb-dump can't be installed. Covers what Lifna's schema uses, which is tables only.
 */
class DatabaseDumper
{
    // Well under the server's default max_allowed_packet, so the import accepts every statement.
    private const int INSERT_BYTES = 1024 * 1024;

    private const array BINARY_TYPES = [
        'binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob',
        'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geomcollection', 'geometrycollection',
    ];

    public function __construct(private readonly ConnectionFactory $connections) {}

    /**
     * @param  array<mixed>  $config  a connection from config/database.php
     * @param  callable(string): mixed  $write
     */
    public function dump(array $config, callable $write): void
    {
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        // Rows are streamed, so a large table never has to fit in memory. Values stay exactly as the
        // server printed them: turned into PHP floats, some would come back changed.
        $config['options'] = [
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
            PDO::ATTR_EMULATE_PREPARES => true,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ] + $options;

        $connection = $this->connections->make($config, 'database-dump');
        try {
            $this->write($connection->getPdo(), $connection->getDatabaseName(), $write);
        } finally {
            $connection->disconnect();
        }
    }

    /** @param  callable(string): mixed  $write */
    private function write(PDO $pdo, string $database, callable $write): void
    {
        // Timestamps are written and read back in UTC, whatever the two servers are set to.
        $pdo->exec("SET SESSION time_zone = '+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        // Every table is read as it was at this moment, without locking anyone out.
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $this->refuseWhatWouldBeLeftOut($pdo);

        $name = $this->identifier($database);
        $write("-- Lifna database backup\n"
            . "SET NAMES utf8mb4;\n"
            . "SET TIME_ZONE='+00:00';\n"
            . "SET FOREIGN_KEY_CHECKS=0;\n"
            . "SET UNIQUE_CHECKS=0;\n"
            . "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n"
            . "CREATE DATABASE IF NOT EXISTS {$name} DEFAULT CHARACTER SET utf8mb4;\n"
            . "USE {$name};\n");

        foreach ($this->rows($pdo, "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'") as [$table]) {
            $this->writeTable($pdo, (string) $table, $write);
        }

        $write("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- Dump completed\n");
        $pdo->exec('COMMIT');
    }

    /** A backup that silently misses part of the database is worse than one that fails. */
    private function refuseWhatWouldBeLeftOut(PDO $pdo): void
    {
        $found = $this->rows($pdo, <<<'SQL'
            SELECT CONCAT('view ', TABLE_NAME) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE()
            UNION ALL SELECT CONCAT('trigger ', TRIGGER_NAME) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
            UNION ALL SELECT CONCAT('routine ', ROUTINE_NAME) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()
            UNION ALL SELECT CONCAT('event ', EVENT_NAME) FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()
            SQL);
        if ($found !== []) {
            throw new RuntimeException('Backing up this database needs mariadb-dump, because it has more than tables: ' . implode(', ', array_column($found, 0)) . '.');
        }
    }

    /** @param  callable(string): mixed  $write */
    private function writeTable(PDO $pdo, string $table, callable $write): void
    {
        $name = $this->identifier($table);
        $create = $this->rows($pdo, "SHOW CREATE TABLE {$name}")[0][1] ?? null;
        if ($create === null) {
            throw new RuntimeException("Could not read the structure of the {$table} table.");
        }
        $write("\nDROP TABLE IF EXISTS {$name};\n{$create};\n");

        $columns = [];
        $selects = [];
        $types = [];
        foreach ($this->rows($pdo, "SHOW COLUMNS FROM {$name}") as $column) {
            // The server works these out itself and refuses a value for them.
            if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT) GENERATED\b/i', (string) $column[5]) === 1) {
                continue;
            }
            $type = strtolower((string) preg_replace('/\W.*$/s', '', (string) $column[1]));
            $columns[] = $field = $this->identifier((string) $column[0]);
            // A bit column is read and written as a number, because as text its digits would be taken for bytes.
            $selects[] = $type === 'bit' ? "{$field} + 0" : $field;
            $types[] = match (true) {
                $type === 'bit' => 'number',
                in_array($type, self::BINARY_TYPES, true) => 'binary',
                default => 'text',
            };
        }
        $list = implode(',', $columns);

        $statement = '';
        $result = $this->query($pdo, 'SELECT ' . implode(',', $selects) . " FROM {$name}");
        while (is_array($row = $result->fetch(PDO::FETCH_NUM))) {
            $values = [];
            foreach ($row as $index => $value) {
                $values[] = match (true) {
                    ! is_string($value) => 'NULL',
                    $types[$index] === 'number' => $value,
                    $types[$index] === 'binary' => $value === '' ? "''" : '0x' . bin2hex($value),
                    default => $pdo->quote($value),
                };
            }
            $statement .= ($statement === '' ? "INSERT INTO {$name} ({$list}) VALUES\n" : ",\n") . '(' . implode(',', $values) . ')';
            if (strlen($statement) >= self::INSERT_BYTES) {
                $write($statement . ";\n");
                $statement = '';
            }
        }
        if ($statement !== '') {
            $write($statement . ";\n");
        }
    }

    /** @return list<list<string|null>> */
    private function rows(PDO $pdo, string $sql): array
    {
        /** @var list<list<string|null>> */
        return $this->query($pdo, $sql)->fetchAll(PDO::FETCH_NUM);
    }

    private function query(PDO $pdo, string $sql): PDOStatement
    {
        $result = $pdo->query($sql);
        if ($result === false) {
            throw new RuntimeException('Could not read the database.');
        }

        return $result;
    }

    private function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }
}
