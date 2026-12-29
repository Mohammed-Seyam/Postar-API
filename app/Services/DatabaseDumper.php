<?php

namespace App\Services;

use Illuminate\Database\Connection;
use PDO;
use RuntimeException;

/**
 * SQL dump written through PDO, because production disables exec and proc_open
 * and mysqldump cannot be started. Covers tables, rows and views (the app has no
 * triggers or stored routines). SQLite is supported for the tests.
 */
class DatabaseDumper
{
    private const ROWS_PER_INSERT = 200;

    private const BYTES_PER_INSERT = 1048576;

    private PDO $pdo;

    private bool $mysql;

    /** @var resource */
    private $handle;

    private bool $compress;

    public function __construct(private Connection $connection)
    {
        $this->pdo = $connection->getPdo();
        $this->mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);

        if (! $this->mysql && $connection->getDriverName() !== 'sqlite') {
            throw new RuntimeException("Backups are not supported for the {$connection->getDriverName()} driver.");
        }
    }

    /**
     * Write the dump to $path, gzipped when $compress is set. A failed dump
     * leaves no file behind.
     */
    public function dump(string $path, bool $compress = false): void
    {
        $partial = $path.'.part';
        $this->compress = $compress;
        $handle = $compress ? gzopen($partial, 'wb9') : fopen($partial, 'wb');

        if ($handle === false) {
            throw new RuntimeException("Cannot write to {$partial}");
        }

        $this->handle = $handle;
        @chmod($partial, 0600);

        try {
            $this->inSnapshot(fn () => $this->writeDump());
            $this->close();

            if (! rename($partial, $path)) {
                throw new RuntimeException("Cannot move the backup to {$path}");
            }
        } catch (\Throwable $e) {
            $this->close();
            @unlink($partial);

            throw $e;
        }
    }

    /**
     * Read every table as of one moment, with timestamps in UTC.
     */
    private function inSnapshot(callable $callback): void
    {
        if (! $this->mysql) {
            $callback();

            return;
        }

        $timeZone = $this->pdo->query('SELECT @@session.time_zone')->fetchColumn();
        $buffered = defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? PDO::MYSQL_ATTR_USE_BUFFERED_QUERY : null;

        $this->pdo->exec("SET SESSION time_zone = '+00:00'");
        $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        try {
            $callback();
        } finally {
            if ($buffered !== null) {
                $this->pdo->setAttribute($buffered, true);
            }

            $this->pdo->exec('COMMIT');
            $this->pdo->exec('SET SESSION time_zone = '.$this->pdo->quote($timeZone));
        }
    }

    private function writeDump(): void
    {
        [$tables, $views] = $this->tablesAndViews();

        $this->write('-- Database backup, '.gmdate('Y-m-d H:i:s')." UTC\n");

        if ($this->mysql) {
            $this->write("SET NAMES utf8mb4;\nSET TIME_ZONE='+00:00';\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n");
        }

        foreach ($tables as $table) {
            $this->write("\nDROP TABLE IF EXISTS {$this->identifier($table)};\n");
            $this->write($this->createStatement($table).";\n");
            $this->writeRows($table);
        }

        foreach ($views as $view) {
            $this->writeView($view);
        }

        if ($this->mysql) {
            $this->write("\nSET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n");
        }

        // Lets a restore tell a complete dump from a cut-off one.
        $this->write("\n-- Dump completed\n");
    }

    /**
     * @return array{0: list<string>, 1: list<string>}
     */
    private function tablesAndViews(): array
    {
        $sql = $this->mysql
            ? 'SHOW FULL TABLES'
            : "SELECT name, type FROM sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite_%'";

        $tables = $views = [];

        foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
            if (strtolower($type) === 'view') {
                $views[] = $name;
            } else {
                $tables[] = $name;
            }
        }

        return [$tables, $views];
    }

    private function createStatement(string $name): string
    {
        if ($this->mysql) {
            return $this->pdo->query("SHOW CREATE TABLE {$this->identifier($name)}")->fetch(PDO::FETCH_NUM)[1];
        }

        $statement = $this->pdo->prepare('SELECT sql FROM sqlite_master WHERE name = ?');
        $statement->execute([$name]);

        return $statement->fetchColumn();
    }

    private function writeView(string $view): void
    {
        try {
            // MySQL still prints the definition of a view whose table was dropped,
            // and that statement would abort a restore, so query the view first.
            $this->pdo->query("SELECT * FROM {$this->identifier($view)} LIMIT 0")->closeCursor();
            $create = $this->createStatement($view);
        } catch (\PDOException $e) {
            $this->write("\n-- Skipped unreadable view {$this->identifier($view)}\n");

            return;
        }

        // The definer is a server account that may not exist where this is restored.
        $create = preg_replace('/\sDEFINER=`(?:[^`]|``)*`@`(?:[^`]|``)*`/', '', $create);

        $this->write("\nDROP VIEW IF EXISTS {$this->identifier($view)};\n{$create};\n");
    }

    private function writeRows(string $table): void
    {
        $columns = $this->insertableColumns($table);
        $list = implode(', ', array_map($this->identifier(...), $columns));
        $prefix = "INSERT INTO {$this->identifier($table)} ({$list}) VALUES\n";

        // Stream the rows instead of loading the whole table into memory.
        if ($this->mysql && defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }

        $statement = $this->pdo->query("SELECT {$list} FROM {$this->identifier($table)}");
        $rows = [];
        $bytes = 0;

        while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
            $rows[] = $value = '('.implode(', ', array_map($this->literal(...), $row)).')';
            $bytes += strlen($value);

            if (count($rows) >= self::ROWS_PER_INSERT || $bytes >= self::BYTES_PER_INSERT) {
                $this->write($prefix.implode(",\n", $rows).";\n");
                $rows = [];
                $bytes = 0;
            }
        }

        if ($rows !== []) {
            $this->write($prefix.implode(",\n", $rows).";\n");
        }

        $statement->closeCursor();

        if ($this->mysql && defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            $this->pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    /**
     * Generated columns are computed by the server and reject inserted values.
     *
     * @return list<string>
     */
    private function insertableColumns(string $table): array
    {
        if (! $this->mysql) {
            return $this->connection->getSchemaBuilder()->getColumnListing($table);
        }

        $columns = $this->pdo->query("SHOW COLUMNS FROM {$this->identifier($table)}")->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_column(array_filter(
            $columns,
            fn (array $column) => ! preg_match('/(VIRTUAL|STORED|PERSISTENT) GENERATED|^(VIRTUAL|PERSISTENT)$/i', $column['Extra'])
        ), 'Field'));
    }

    private function literal(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return var_export($value, true);
        }

        // Binary data is written as hex so the file stays valid text.
        if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
            return "X'".bin2hex($value)."'";
        }

        return $this->pdo->quote($value);
    }

    private function identifier(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    private function write(string $sql): void
    {
        $written = $this->compress ? gzwrite($this->handle, $sql) : fwrite($this->handle, $sql);

        if ($written !== strlen($sql)) {
            throw new RuntimeException('Writing the backup failed (is the disk full?)');
        }
    }

    private function close(): void
    {
        if (is_resource($this->handle)) {
            $this->compress ? gzclose($this->handle) : fclose($this->handle);
        }
    }
}
