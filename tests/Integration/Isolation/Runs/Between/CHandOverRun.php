<?php

declare(strict_types=1);

namespace ModxKit\Testbench\Tests\Integration\Isolation\Runs\Between;

use ModxKit\Testbench\Concerns\RefreshesChangedTables;
use ModxKit\Testbench\Package\PackageDefinition;
use ModxKit\Testbench\Tests\Integration\Isolation\Runs\RunCase;

/** Leaves the tables of its package to the next class. */
final class CHandOverRun extends RunCase
{
    use RefreshesChangedTables;

    protected function packageDefinition(): PackageDefinition
    {
        return self::sampleExtra();
    }

    public function testLeavesTheTablesOfTheExtra(): void
    {
        self::assertSame([self::EXTRA_TABLE], self::tablesOfTheExtra());
    }
}
