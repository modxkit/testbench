<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Isolation\Sample;

/**
 * Whether the write counters can be believed. The answer is the reason not to, or null.
 *
 * @internal
 */
final readonly class CounterTrust
{
    private const PROBE = 'testbench_counter_probe';

    public function __construct(private Connection $db)
    {
    }

    public function serverReason(): ?string
    {
        if (str_contains((string) $this->db->value('SELECT VERSION()'), 'MariaDB')) {
            return 'the server is MariaDB, and the counters this relies on are checked on MySQL 8 only';
        }

        if ($this->db->value('SELECT @@performance_schema') !== '1') {
            return 'performance_schema is switched off';
        }

        return (new MarkReader($this->db))->read()->fault ?? $this->probeReason();
    }

    /** A sample whose changes the counters do not see in full, or which rows alone cannot bring back. */
    public function sampleReason(DatabaseMark $sample): ?string
    {
        if ($sample->fault !== null) {
            return $sample->fault;
        }

        if ($sample->views !== [] || $sample->triggers !== []) {
            return 'the clean database has views or triggers: ' . implode(', ', [...$sample->views, ...$sample->triggers]);
        }

        foreach ($sample->tables as $name => $table) {
            if ($table->engine !== 'InnoDB' || $table->space === '' || $table->createdAt === '') {
                return "{$name} is not an ordinary InnoDB table in a file of its own";
            }
        }

        // InnoDB itself carries a cascade out, past the counter of the child table.
        $cascade = $this->db->value(
            'SELECT TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() '
            . "AND (UPDATE_RULE IN ('CASCADE', 'SET NULL') OR DELETE_RULE IN ('CASCADE', 'SET NULL')) LIMIT 1"
        );

        return $cascade === null ? null : "{$cascade} has a foreign key that cascades";
    }

    /** `setup_objects`, `setup_actors` and the thread of the connection can switch counting off too: a probe settles it. */
    private function probeReason(): ?string
    {
        $table = Connection::name(self::PROBE);
        $this->db->exec("DROP TABLE IF EXISTS {$table}");

        try {
            $this->db->exec("CREATE TABLE {$table} (id INT PRIMARY KEY) ENGINE=InnoDB");
            $this->db->exec("INSERT INTO {$table} VALUES (1), (2)");
            [$count, $time] = $this->db->rows(
                'SELECT COUNT_WRITE, SUM_TIMER_WRITE FROM performance_schema.table_io_waits_summary_by_table '
                . "WHERE OBJECT_TYPE = 'TABLE' AND OBJECT_SCHEMA = DATABASE() AND OBJECT_NAME = '" . self::PROBE . "'"
            )[0] ?? [null, null];
        } finally {
            $this->db->exec("DROP TABLE IF EXISTS {$table}");
        }

        return match (true) {
            $count !== '2' => 'performance_schema does not count the writes of this connection',
            (float) $time <= 0 => 'performance_schema does not time the writes',
            default => null,
        };
    }
}
