<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

/**
 * Takes the marks of the database: from the data dictionary, from InnoDB and from the counters of
 * `performance_schema`.
 *
 * @internal
 */
final readonly class MarkReader
{
    public function __construct(private Connection $db)
    {
        // Otherwise `AUTO_INCREMENT` comes from a cache up to a day old.
        $db->exec('SET SESSION information_schema_stats_expiry = 0');
    }

    public function read(): DatabaseMark
    {
        $writes = [];
        $spaces = [];
        $tables = [];
        $views = [];

        foreach ($this->db->rows(
            'SELECT OBJECT_NAME, COUNT_WRITE, SUM_TIMER_WRITE FROM performance_schema.table_io_waits_summary_by_table '
            // The type is here for the index: without it the server walks the tables of every database.
            . "WHERE OBJECT_TYPE = 'TABLE' AND OBJECT_SCHEMA = DATABASE()"
        ) as [$name, $count, $time]) {
            $writes[(string) $name] = [(int) $count, (string) $time];
        }

        foreach ($this->db->rows(
            // Not `INNODB_TABLES` with its `TABLE_ID`: after an `ALTER` it reopens the tables of the
            // whole server, up to 0.7 s against 2 ms here.
            "SELECT SUBSTRING_INDEX(NAME, '/', -1), SPACE FROM information_schema.INNODB_TABLESPACES_BRIEF "
            . "WHERE SUBSTRING_INDEX(NAME, '/', 1) = DATABASE()"
        ) as [$name, $space]) {
            $spaces[(string) $name] = (string) $space;
        }

        foreach ($this->db->rows(
            'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, CREATE_TIME, AUTO_INCREMENT FROM information_schema.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
        ) as [$name, $type, $engine, $createdAt, $autoIncrement]) {
            $name = (string) $name;

            if ($type !== 'BASE TABLE') {
                $views[] = $name;

                continue;
            }

            [$count, $time] = $writes[$name] ?? [0, '0'];
            $tables[$name] = new TableMark(
                (string) $engine,
                (string) $createdAt,
                $spaces[$name] ?? '',
                (int) ($autoIncrement ?? 1),
                $count,
                $time,
            );
        }

        return new DatabaseMark($tables, $views, $this->triggers(), $this->fault());
    }

    /** @return list<string> */
    private function triggers(): array
    {
        return array_map(
            static fn (array $row): string => (string) $row[0],
            $this->db->rows('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')
        );
    }

    /**
     * Counting may be switched off in the middle of a run, and the room for counters may run out:
     * a write of the test would then go unnoticed.
     */
    private function fault(): ?string
    {
        [$instrument, $timed, $consumer, $lost] = $this->db->rows(
            "SELECT (SELECT ENABLED FROM performance_schema.setup_instruments WHERE NAME = 'wait/io/table/sql/handler'), "
            . "(SELECT TIMED FROM performance_schema.setup_instruments WHERE NAME = 'wait/io/table/sql/handler'), "
            . "(SELECT ENABLED FROM performance_schema.setup_consumers WHERE NAME = 'global_instrumentation'), "
            . '(SELECT SUM(VARIABLE_VALUE) FROM performance_schema.global_status WHERE VARIABLE_NAME IN ('
            . "'Performance_schema_table_instances_lost', 'Performance_schema_table_handles_lost', "
            . "'Performance_schema_index_stat_lost', 'Performance_schema_thread_instances_lost'))"
        )[0] ?? [null, null, null, null];

        return match (true) {
            $instrument !== 'YES' => 'the performance_schema instrument wait/io/table/sql/handler is switched off',
            $timed !== 'YES' => 'the performance_schema instrument wait/io/table/sql/handler is not timed',
            $consumer !== 'YES' => 'the performance_schema consumer global_instrumentation is switched off',
            (float) $lost > 0 => 'performance_schema is losing counters (Performance_schema_*_lost is not zero); '
                . 'restarting the DBMS resets them',
            default => null,
        };
    }
}
