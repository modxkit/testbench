<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Concerns;

use ModxKit\Testbench\Isolation\IsolationStrategy;
use ModxKit\Testbench\Isolation\SampleIsolation;

/**
 * Gives a test the same clean database as {@see RefreshesDatabase}, but brings back only the tables
 * the test wrote to. The whole database is restored where that is not enough: the test changed the
 * structure of a table, or the server cannot tell which tables were written to (MariaDB, for one —
 * the reason is printed to STDERR once).
 *
 * `MODX_TESTBENCH_FULL_RESTORE=1` restores the whole database after every test.
 * `MODX_TESTBENCH_COMPARE_SAMPLE=1` compares every table with the clean sample after every restore.
 */
trait RefreshesChangedTables
{
    protected function isolationStrategy(): IsolationStrategy
    {
        return SampleIsolation::forTest($this->packageDefinition(...));
    }
}
