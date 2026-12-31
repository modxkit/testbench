<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

/**
 * The sample of the clean database: the rows live in a neighbouring database of the same server, the
 * table definitions in memory.
 *
 * @internal
 */
final readonly class DatabaseSample
{
    /**
     * A table of this name marks the neighbouring database as created by the package. Without it the
     * database belongs to somebody else and is never dropped, whatever its name.
     *
     * It holds the names of the tables and views of the baseline: whatever else is found in the test
     * database after an interrupted run came from that run ({@see self::discardWithLeftovers()}).
     */
    public const OWNER_TABLE = 'testbench_sample_owner';

    /**
     * @param array<string, string> $columns     the columns to insert, for the tables that have rows; the other tables of the sample are empty
     * @param array<string, string> $definitions `SHOW CREATE TABLE`, `AUTO_INCREMENT` included
     */
    private function __construct(
        private Connection $db,
        private string $copy,
        private array $columns,
        private array $definitions,
    ) {
    }

    /** The neighbouring database of the test database `$database`. */
    public static function nameFor(string $database): string
    {
        return $database . '_base';
    }

    /** Why the neighbouring database cannot be taken; null — it is free or left over from an earlier run. */
    public static function refusal(Connection $db, string $copy): ?string
    {
        $exists = $db->value('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $db->text($copy)) !== '0';

        return $exists && !self::isOurs($db, $copy)
            ? "database {$copy} already exists and was not created by testbench; it is left alone. The sample needs that "
                . 'name: rename or drop the database, or give the tests another MODX_TESTBENCH_DB_NAME'
            : null;
    }

    /**
     * Creates the neighbouring database, empty so far. Called before the tables of the package are
     * created: from here on a run may be killed at any moment.
     *
     * @param list<string> $baseline the tables and views of the baseline
     */
    public static function open(Connection $db, string $copy, array $baseline): void
    {
        $owner = Connection::name($copy) . '.' . Connection::name(self::OWNER_TABLE);

        self::discard($db, $copy);
        // Without IF NOT EXISTS on purpose: a database that has appeared since the check is not ours.
        $db->exec('CREATE DATABASE ' . Connection::name($copy));
        $db->exec("CREATE TABLE {$owner} (name VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PRIMARY KEY)");

        if ($baseline !== []) {
            $db->exec("INSERT INTO {$owner} VALUES (" . implode('), (', array_map($db->text(...), $baseline)) . ')');
        }
    }

    /** @param list<string> $tables */
    public static function take(Connection $db, string $copy, array $tables): self
    {
        $quotedCopy = Connection::name($copy);
        $insertable = self::insertableColumns($db);
        $columns = [];
        $definitions = [];

        foreach ($tables as $table) {
            $quoted = Connection::name($table);
            $definitions[$table] = self::definition($db, $table);

            if ($db->value("SELECT EXISTS (SELECT 1 FROM {$quoted})") === '1') {
                $columns[$table] = implode(', ', $insertable[$table] ?? []);
                $db->exec("CREATE TABLE {$quotedCopy}.{$quoted} LIKE {$quoted}");
                $db->exec("INSERT INTO {$quotedCopy}.{$quoted} ({$columns[$table]}) SELECT {$columns[$table]} FROM {$quoted}");
            }
        }

        return new self($db, $copy, $columns, $definitions);
    }

    /**
     * Brings back the rows and the `AUTO_INCREMENT` of the listed tables.
     *
     * @param list<string> $tables
     * @param DatabaseMark $sample the mark of the clean database
     * @param DatabaseMark $now    the mark before the restore
     *
     * @return array<string, int> how many rows the restore wrote to each table — the server must count exactly as many
     */
    public function restore(array $tables, DatabaseMark $sample, DatabaseMark $now): array
    {
        $written = [];
        $this->db->exec('START TRANSACTION');

        foreach ($tables as $table) {
            $quoted = Connection::name($table);
            $written[$table] = $this->db->exec("DELETE FROM {$quoted}");

            if (isset($this->columns[$table])) {
                $source = Connection::name($this->copy) . '.' . $quoted;
                $written[$table] += $this->db->exec("INSERT INTO {$quoted} ({$this->columns[$table]}) SELECT {$this->columns[$table]} FROM {$source}");
            }
        }

        $this->db->exec('COMMIT');
        $time = null;

        foreach ($tables as $table) {
            $was = $sample->tables[$table];

            if ($now->tables[$table]->autoIncrement === $was->autoIncrement) {
                continue;
            }

            // `ALTER` sets the creation time, and it is kept to the second. Were it the current one,
            // an `ALTER` of the next test within the same second would leave the time unchanged and go
            // unnoticed; so the table keeps the time it had.
            if ($time !== $was->createdAt) {
                $time = $was->createdAt;
                $this->db->exec("SET timestamp = UNIX_TIMESTAMP('{$time}')");
            }

            $this->db->exec('ALTER TABLE ' . Connection::name($table) . " AUTO_INCREMENT = {$was->autoIncrement}");
        }

        if ($time !== null) {
            $this->db->exec('SET timestamp = DEFAULT');
        }

        return $written;
    }

    /**
     * Compares the whole database with the sample: the set of tables, triggers (the sample never has
     * any), definitions with their `AUTO_INCREMENT`, checksums of the rows.
     *
     * @return list<string>
     */
    public function mismatches(): array
    {
        $found = [];
        $present = array_map(static fn (array $row): string => (string) $row[0], $this->db->rows('SHOW TABLES'));

        foreach (array_diff($present, array_map(strval(...), array_keys($this->definitions))) as $table) {
            $found[] = "{$table}: extra";
        }

        foreach ($this->db->rows('SHOW TRIGGERS') as [$trigger]) {
            $found[] = "{$trigger}: extra trigger";
        }

        foreach ($this->definitions as $table => $definition) {
            if (!in_array($table, $present, true)) {
                $found[] = "{$table}: missing";

                continue;
            }

            if (self::definition($this->db, $table) !== $definition) {
                $found[] = "{$table}: definition or AUTO_INCREMENT";
            }

            $quoted = Connection::name($table);
            $expected = isset($this->columns[$table]) ? $this->checksum(Connection::name($this->copy) . '.' . $quoted) : '0';
            $actual = $this->checksum($quoted);

            if ($actual !== $expected) {
                $found[] = "{$table}: rows (checksum {$actual}, the sample has {$expected})";
            }
        }

        return $found;
    }

    /** Drops the neighbouring database if the package created it. */
    public static function discard(Connection $db, string $copy): void
    {
        if (self::isOurs($db, $copy)) {
            $db->exec('DROP DATABASE ' . Connection::name($copy));
        }
    }

    /**
     * After an interrupted run: drops the tables and views it has added to the baseline, and the
     * neighbouring database. Without that database there is nothing to tell them by, and nothing is
     * dropped.
     */
    public static function discardWithLeftovers(Connection $db, string $copy): void
    {
        if (!self::isOurs($db, $copy)) {
            return;
        }

        $baseline = array_map(
            static fn (array $row): string => (string) $row[0],
            $db->rows('SELECT name FROM ' . Connection::name($copy) . '.' . Connection::name(self::OWNER_TABLE))
        );

        foreach ($db->rows('SHOW FULL TABLES') as [$name, $type]) {
            if (!in_array((string) $name, $baseline, true)) {
                $db->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . Connection::name((string) $name));
            }
        }

        self::discard($db, $copy);
    }

    private static function isOurs(Connection $db, string $copy): bool
    {
        return $db->value(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $db->text($copy)
            . ' AND TABLE_NAME = ' . $db->text(self::OWNER_TABLE)
        ) === '1';
    }

    private function checksum(string $quoted): string
    {
        return (string) ($this->db->rows("CHECKSUM TABLE {$quoted}")[0][1] ?? 'no table');
    }

    private static function definition(Connection $db, string $table): string
    {
        return (string) ($db->rows('SHOW CREATE TABLE ' . Connection::name($table))[0][1] ?? '');
    }

    /** @return array<string, list<string>> */
    private static function insertableColumns(Connection $db): array
    {
        $columns = [];

        foreach ($db->rows(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS '
            . "WHERE TABLE_SCHEMA = DATABASE() AND GENERATION_EXPRESSION = '' ORDER BY TABLE_NAME, ORDINAL_POSITION"
        ) as [$table, $column]) {
            $columns[(string) $table][] = Connection::name((string) $column);
        }

        return $columns;
    }
}
